<?php

declare(strict_types=1);

namespace Tnt\Ecommerce\Payment;

use dry\db\Connection;
use Oak\Contracts\Dispatcher\DispatcherInterface;
use Psr\Clock\ClockInterface;
use Throwable;
use Tnt\Ecommerce\AlreadyCanceled;
use Tnt\Ecommerce\AlreadyPaid;
use Tnt\Ecommerce\Clock\HeldClock;
use Tnt\Ecommerce\Contracts\CancelsPaymentInterface;
use Tnt\Ecommerce\Contracts\PaymentInterface;
use Tnt\Ecommerce\Contracts\TaxableInterface;
use Tnt\Ecommerce\Events\OrderEvents;
use Tnt\Ecommerce\Events\Order\BalanceChanged;
use Tnt\Ecommerce\Events\Order\Canceled;
use Tnt\Ecommerce\Events\Order\Credited;
use Tnt\Ecommerce\Events\Order\Edited;
use Tnt\Ecommerce\Events\Order\MoneyReceived;
use Tnt\Ecommerce\Events\Order\OrderEvent;
use Tnt\Ecommerce\Events\Order\Paid;
use Tnt\Ecommerce\Events\Order\PaymentCanceled;
use Tnt\Ecommerce\Events\Order\PaymentExpired;
use Tnt\Ecommerce\Events\Order\PaymentFailed;
use Tnt\Ecommerce\Events\Order\PaymentPartiallyRefunded;
use Tnt\Ecommerce\Events\Order\PaymentRefunded;
use Tnt\Ecommerce\Model\Cart as CartModel;
use Tnt\Ecommerce\Model\Order;
use Tnt\Ecommerce\Model\OrderItem;
use Tnt\Ecommerce\Model\PaymentEntry;
use Tnt\Ecommerce\NotPlaced;
use Tnt\Ecommerce\NotRetotalable;
use Tnt\Ecommerce\Order\OrderState;
use Tnt\Ecommerce\PaymentUnderWay;

/**
 * The one writer of the payment ledger, of `payment_status` and of `balance`
 * — and so of a cancel, which rewrites the balance, and of an edited
 * order's totals, written with it ({@see retotal()}).
 * A gateway reports; this compares the report with what is written, adds only
 * what is missing, and derives the order's status and balance from the
 * entries. See docs/payment.md.
 */
class PaymentLedger
{
    /**
     * The provider money taken outside the gateway is filed under
     * ({@see receive()}).
     */
    public const PROVIDER_MANUAL = 'manual';

    private OrderEvents $events;

    private ClockInterface $clock;

    private ?PaymentInterface $payment;

    /**
     * The events of the public call under way, sent once it is done; null
     * while none is ({@see holding()}).
     *
     * @var list<OrderEvent>|null
     */
    private ?array $held = null;

    /**
     * @param DispatcherInterface $dispatcher Where the events go when no
     *                                        sender is given, unless it is
     *                                        the booted app's own: then the
     *                                        app's sender takes them.
     * @param ClockInterface|null $clock What now is for an entry's `created`
     *                                    and the order's `updated`.
     * @param PaymentInterface|null $payment The shop's gateway, asked to
     *                                       withdraw an attempt
     *                                       {@see abandon()} ends.
     * @param OrderEvents|null $events The container's sender, with the
     *                                 package's reactions and the lock's
     *                                 queue. By default the booted app's
     *                                 when $dispatcher is the app's own
     *                                 (see {@see OrderEvents::shared()}),
     *                                 else one that only dispatches, at
     *                                 once, to $dispatcher, without the
     *                                 reactions.
     */
    public function __construct(
        DispatcherInterface $dispatcher,
        ?ClockInterface $clock = null,
        ?PaymentInterface $payment = null,
        ?OrderEvents $events = null
    ) {
        $this->events = $events ?? OrderEvents::shared($dispatcher);
        $this->clock = $clock ?? new HeldClock();
        $this->payment = $payment;
    }

    /**
     * Record what pay() did for a just-placed order. The attempt becomes the
     * order's current one; a refusal leaves the order failed and re-placeable.
     *
     * @param Order $order
     * @param string $provider
     * @param PaymentOutcome $outcome
     * @return void
     */
    public function start(
        Order $order,
        string $provider,
        PaymentOutcome $outcome
    ): void {
        $this->holding(function () use ($order, $provider, $outcome): void {
            $order->forgetPaymentEntries();

            $paymentId = match (true) {
                $outcome instanceof PaymentRedirect => $outcome->paymentId,
                $outcome instanceof PaymentSettled => $outcome->report
                    ->paymentId,
                $outcome instanceof PaymentRefused => $outcome->paymentId,
                default => null,
            };

            if ($paymentId === null) {
                // Refused before the provider handed out an id: no attempt to
                // file anything under, so nothing is written to the ledger and
                // the column says failed on its own — as a refused attempt with
                // an id would read, unless the order is already paid in full.
                $this->rebalance($order);
                $this->settle(
                    $order,
                    $this->isPaidInFull($order)
                        ? PaymentStatus::Paid
                        : PaymentStatus::Failed
                );

                return;
            }

            $this->write(
                $this->entry(
                    $order,
                    $provider,
                    $paymentId,
                    EntryKind::AttemptStarted
                )
            );

            $order->payment_id = $paymentId;
            $order->saveColumns('payment_id');

            if ($outcome instanceof PaymentSettled) {
                $this->apply($order, $provider, $outcome->report);

                return;
            }

            if ($outcome instanceof PaymentRefused) {
                $this->apply(
                    $order,
                    $provider,
                    new PaymentReport($paymentId, PaymentStatus::Failed)
                );

                return;
            }

            $this->recompute($order);
        });
    }

    /**
     * Write what a report says that the ledger does not hold yet, then
     * recompute. Applying the same report twice writes nothing the second
     * time.
     *
     * @param Order $order
     * @param string $provider
     * @param PaymentReport $report
     * @return void
     */
    public function apply(
        Order $order,
        string $provider,
        PaymentReport $report
    ): void {
        $this->holding(function () use ($order, $provider, $report): void {
            $order->forgetPaymentEntries();

            /** @var array<string, true> $written provider|kind|reference */
            $written = [];

            // An attempt starts out pending, so a pending report on a fresh
            // attempt is no change.
            $lastStatus = PaymentStatus::Pending;

            foreach ($order->getPaymentEntries() as $entry) {
                if ($entry->reference !== null) {
                    $written[
                        self::key(
                            $entry->provider,
                            $entry->kind,
                            $entry->reference
                        )
                    ] = true;
                }

                if (
                    $entry->kind === EntryKind::StatusReported->value &&
                    $entry->provider === $provider &&
                    $entry->payment_id === $report->paymentId
                ) {
                    $lastStatus = $entry->getStatus() ?? PaymentStatus::Pending;
                }
            }

            // Reversals last, so one listed before the movement it undoes still
            // finds its counterpart.
            $movements = $report->movements;
            usort(
                $movements,
                static fn(
                    Movement $a,
                    Movement $b
                ): int => ($a->kind->reverses() !== null) <=>
                    ($b->kind->reverses() !== null)
            );

            foreach ($movements as $movement) {
                $key = self::key(
                    $provider,
                    $movement->kind->value,
                    $movement->reference
                );

                if (isset($written[$key])) {
                    continue;
                }

                $undoes = $movement->kind->reverses();

                if (
                    $undoes !== null &&
                    !isset(
                        $written[
                            self::key(
                                $provider,
                                $undoes->value,
                                $movement->reference
                            )
                        ]
                    )
                ) {
                    continue;
                }

                $entry = $this->entry(
                    $order,
                    $provider,
                    $report->paymentId,
                    $movement->kind
                );
                $entry->amount = $movement->amount;
                $entry->reference = $movement->reference;

                // How it was paid belongs to the money that arrived, so only a
                // capture carries it. Written once, with the capture: a later
                // report naming the method does not touch an entry already
                // written.
                if ($movement->kind === EntryKind::Captured) {
                    $entry->method = self::nonEmpty($report->method);
                    $entry->card_label = self::nonEmpty($report->cardLabel);
                }

                $this->write($entry);
                $this->announce($order, $entry);

                $written[$key] = true;
            }

            if ($report->status !== $lastStatus) {
                $entry = $this->entry(
                    $order,
                    $provider,
                    $report->paymentId,
                    EntryKind::StatusReported
                );
                $entry->status = $report->status->value;
                $this->write($entry);
            }

            $this->recompute($order);
        });
    }

    /**
     * Record money given back other than by a refund — a discount code worth
     * the difference after an order's total came down — then recompute. A
     * credit lowers the order's net and its balance but is never read as a
     * refund, so it moves the status only the way less money kept would.
     * Unique per provider and reference like any movement: crediting the
     * same reference twice writes nothing the second time.
     *
     * @param Order $order
     * @param int $amount Cents, zero or more.
     * @param string $provider Who gave it, e.g. `coupon` — not the payment
     *                         gateway's name: the entry is filed under its
     *                         own reference as payment id, and a webhook
     *                         looks payment ids up per provider.
     * @param string $reference Your own id for this credit.
     * @return void
     *
     * @throws \InvalidArgumentException For a negative amount.
     */
    public function credit(
        Order $order,
        int $amount,
        string $provider,
        string $reference
    ): void {
        $this->holding(function () use (
            $order,
            $amount,
            $provider,
            $reference
        ): void {
            $this->writeOwn(
                $order,
                $provider,
                new Movement(EntryKind::Credited, $reference, $amount)
            );
        });
    }

    /**
     * Pay a placed, unpaid order again, as re-placement would without
     * re-freezing it: its live attempt abandoned first ({@see abandon()}),
     * then a fresh attempt through $gateway, recorded as {@see start()}
     * records a placement's. The order keeps its lines, total and reference.
     * The abandoned attempt's events go out before pay() is called, the new
     * attempt's with start(). Redirects nowhere: the caller sends the visitor
     * on, or mails a redirect's address. See docs/payment.md#paying-again.
     *
     * @param Order $order
     * @param PaymentInterface $gateway
     * @return PaymentOutcome What pay() answered.
     *
     * @throws NotPlaced For a draft.
     * @throws AlreadyCanceled If the shop canceled it.
     * @throws AlreadyPaid If money arrived for it, before or while its live
     *                     attempt was abandoned.
     */
    public function restart(
        Order $order,
        PaymentInterface $gateway
    ): PaymentOutcome {
        // Abandoning sends its events before paying again: a listener that
        // throws on them stops restart() before pay().
        $this->holding(function () use ($order): void {
            $order->forgetPaymentEntries();

            if ($order->getState() === OrderState::Draft) {
                throw NotPlaced::toRestart($order);
            }

            if ($order->getState() === OrderState::Canceled) {
                throw AlreadyCanceled::toRestart($order);
            }

            if (!$order->isRePlaceable()) {
                throw AlreadyPaid::toRestart($order);
            }

            $this->abandon($order);

            // The attempt may have been paid before it was withdrawn.
            if (!$order->isRePlaceable()) {
                throw AlreadyPaid::toRestart($order);
            }

            // No current attempt until pay() starts one, as Cart::place() does:
            // a refusal then still moves the status, and dispatches.
            $order->payment_id = null;
            $order->saveColumns('payment_id');
            $this->recompute($order);
        });

        $outcome = $gateway->pay($order);
        $this->start($order, $gateway->provider(), $outcome);

        return $outcome;
    }

    /**
     * End the order's payment under way ({@see Order::hasPaymentUnderWay()}),
     * a top-up on a paid order included, so a restart or a payment outside
     * the gateway does not leave it open. A
     * gateway that can withdraw it ({@see CancelsPaymentInterface}) is asked
     * to, and what it reports is applied: paid meanwhile lands as paid,
     * ended as ended. Without a report the attempt is recorded abandoned and
     * reads canceled; money that still arrives on it lands all the same.
     * Nothing to do without a payment under way.
     *
     * @param Order $order
     * @return void
     *
     * @throws \Throwable Whatever the gateway's cancel() throws; nothing is
     *                    written then.
     */
    public function abandon(Order $order): void
    {
        $this->holding(function () use ($order): void {
            $order->forgetPaymentEntries();

            if (!$order->hasPaymentUnderWay()) {
                return;
            }

            $paymentId = (string) $order->payment_id;
            $provider = $this->providerOf($order, $paymentId);

            $report =
                $this->payment instanceof CancelsPaymentInterface &&
                $this->payment->provider() === $provider
                    ? $this->payment->cancel($paymentId)
                    : null;

            if ($report !== null) {
                $this->apply($order, $provider, $report);

                if (!$order->hasPaymentUnderWay()) {
                    return;
                }
            }

            $this->write(
                $this->entry(
                    $order,
                    $provider,
                    $paymentId,
                    EntryKind::AttemptAbandoned
                )
            );

            $this->recompute($order);
        });
    }

    /**
     * Record money taken outside the gateway — cash at the counter, a bank
     * transfer — as a capture under {@see PROVIDER_MANUAL}, then recompute:
     * it pays the order and dispatches as any capture does. Filed under its
     * reference, never the order's current attempt, like {@see credit()};
     * receiving the same reference twice writes nothing the second time.
     *
     * @param Order $order
     * @param int $amount Cents, zero or more.
     * @param string $method How it was paid (`cash`, `transfer`), kept as
     *                       given.
     * @param string|null $reference Your own id for it; one is made when
     *                               none is given.
     * @return void
     *
     * @throws \InvalidArgumentException For a negative amount.
     * @throws \Random\RandomException If a reference must be made and the
     *                                  system has no secure randomness.
     */
    public function receive(
        Order $order,
        int $amount,
        string $method,
        ?string $reference = null
    ): void {
        $reference ??= self::PROVIDER_MANUAL . '_' . bin2hex(random_bytes(8));

        $this->holding(function () use (
            $order,
            $amount,
            $method,
            $reference
        ): void {
            $this->writeOwn(
                $order,
                self::PROVIDER_MANUAL,
                new Movement(EntryKind::Captured, $reference, $amount),
                self::nonEmpty($method)
            );
        });
    }

    /**
     * Cancel a placed order: its state becomes canceled, `canceled_at` now,
     * and its balance is rewritten in the same write, since a canceled order
     * owes nothing — all the money it kept reads as to give back. Only the
     * call whose write canceled the order dispatches, {@see BalanceChanged}
     * when the balance moved, then {@see Canceled}; canceling again, here or
     * in another request, rewrites the balance alone. Moves no status and
     * writes no money. Record what goes back next: a refund through the
     * gateway, or {@see credit()} for a discount code. See
     * docs/orders.md#canceling-an-order.
     *
     * @param Order $order
     * @param string|null $reason Why, in the shop's own words; only
     *                            {@see Canceled} carries it.
     * @param string|null $by Who, as free text, e.g. "Jan (admin)"; only
     *                        {@see Canceled} carries it.
     * @return bool Whether this call canceled it
     *
     * @throws NotPlaced For a draft.
     */
    public function cancel(
        Order $order,
        ?string $reason = null,
        ?string $by = null
    ): bool {
        return $this->holding(function () use ($order, $reason, $by): bool {
            $order->forgetPaymentEntries();

            if ($order->getState() === OrderState::Draft) {
                throw NotPlaced::order($order);
            }

            $before = $order->balance;
            $canceledAt = $order->canceled_at;

            // The balance reads the state: set it first, and both land in one
            // write — never a canceled order still owing its total.
            $order->state = OrderState::Canceled->value;
            $order->canceled_at = $this->clock->now()->getTimestamp();
            $balance = $order->balanceFromEntries();
            $order->balance = $balance;

            if (!$this->writeCancel($order, $balance)) {
                // Another call canceled it, at its own time.
                $order->canceled_at = $canceledAt;
                $this->writeBalance($order, $balance);

                return false;
            }

            $this->balanceMoved($order, $before, $balance);
            $this->hold(
                new Canceled($order, $reason, $by, $order->canceled_at)
            );

            return true;
        });
    }

    /**
     * Record a webhook about a payment id no order's attempt carries.
     *
     * @param string $provider
     * @param string $paymentId
     * @return void
     */
    public function unknown(string $provider, string $paymentId): void
    {
        $this->write(
            $this->entry(null, $provider, $paymentId, EntryKind::UnknownPayment)
        );
    }

    /**
     * Write the order's balance, derive its status from its entries into
     * `payment_status`, and dispatch the matching event when it changed. See
     * the table in docs/payment.md.
     *
     * @param Order $order
     * @return void
     */
    public function recompute(Order $order): void
    {
        $this->holding(function () use ($order): void {
            $order->forgetPaymentEntries();
            $this->rebalance($order);
            $this->settle($order, $this->derive($order));
        });
    }

    /**
     * Write only the order's balance — its frozen total less the money kept,
     * or nothing less the money kept once canceled — into `balance`. Neither
     * derives nor moves the status, so call it after changing an order's
     * total: the order stays paid while the balance says what is owed or to
     * give back. Dispatches {@see BalanceChanged} when it differs from the
     * balance the order held. See docs/payment.md#the-balance.
     *
     * @param Order $order
     * @return void
     */
    public function rebalance(Order $order): void
    {
        $this->holding(function () use ($order): void {
            $order->forgetPaymentEntries();
            $before = $order->balance;
            $balance = $order->balanceFromEntries();

            $this->writeBalance($order, $balance);
            $order->balance = $balance;
            $this->balanceMoved($order, $before, $balance);
        });
    }

    /**
     * Count an edited order's money again from its lines, as placing counted
     * it: the subtotal, the reduction (the lines' frozen shares and what came
     * off delivery), the tax at each line's frozen rate and at delivery's,
     * and the total under the order's own price convention; then the
     * balance. The totals and the balance land in one write, then the
     * customer's basket is released ({@see releaseBaskets()}). Dispatches
     * {@see BalanceChanged} when the balance moved, then {@see Edited}, every
     * time. Moves no status: a paid order stays paid, and its balance says
     * what is owed or to give back. Run it inside
     * {@see \Tnt\Ecommerce\Order\OrderLock::run()}, after
     * {@see Order::addLines()} or {@see OrderItem::setQuantity()}.
     * See docs/orders.md#editing-a-placed-order.
     *
     * @param Order $order
     * @return void
     *
     * @throws NotPlaced For a draft.
     * @throws AlreadyCanceled If the shop canceled it.
     * @throws PaymentUnderWay While a payment of its total is under way.
     * @throws NotRetotalable For an order placed before its figures were
     *                        frozen whose lines took a share or whose
     *                        delivery is taxed, until
     *                        ecommerce:fill-order-line-figures ran; and for
     *                        a line placed before its rate was kept whose
     *                        product may carry tax.
     */
    public function retotal(Order $order): void
    {
        $this->holding(function () use ($order): void {
            $order->forgetPaymentEntries();
            $refusal = $order->editRefusal();

            if ($refusal !== null) {
                throw $refusal;
            }

            $convention = $order->getPriceConvention();
            $deliveryReduction = $order->getFulfillmentReduction();
            $delivery = $order->getFulfillmentCost() - $deliveryReduction;
            $deliveryRate = $order->getDeliveryVatPercentage();

            // Before its figures were frozen: exact only where they are 0.
            $linesTookAShare = $order->getReduction() !== $deliveryReduction;

            if ($deliveryRate === null && $delivery !== 0) {
                throw NotRetotalable::withoutFigures($order);
            }

            $subtotal = 0;
            $reduction = $deliveryReduction;
            $tax = $convention->taxOn($delivery, $deliveryRate ?? 0);

            /** @var OrderItem $line */
            foreach ($order->getItems() as $line) {
                $share = $line->getReduction();

                if ($share === null && $linesTookAShare) {
                    throw NotRetotalable::withoutFigures($order);
                }

                $share ??= 0;
                $rate = $line->getVatPercentage();

                if ($rate === null && self::mayBeTaxed($line, $order)) {
                    throw NotRetotalable::withoutRate($order);
                }

                $subtotal += $line->getPrice();
                $reduction += $share;

                if ($rate !== null) {
                    $tax += $convention->taxOn(
                        $line->getPrice() - $share,
                        $rate
                    );
                }
            }

            $totalBefore = $order->getTotal();
            $balanceBefore = $order->balance;
            $total =
                $subtotal +
                $order->getFulfillmentCost() -
                $reduction +
                ($convention->addsTaxToTheTotal() ? $tax : 0);

            $order->subtotal = $subtotal;
            $order->reduction = $reduction;
            $order->tax = $tax;
            $order->total = $total;
            $balance = $order->balanceFromEntries();
            $order->balance = $balance;

            $this->writeTotals($order);
            $this->releaseBaskets($order, $this->clock->now()->getTimestamp());
            $this->balanceMoved($order, $balanceBefore, $balance);
            $this->hold(new Edited($order, $totalBefore, $total));
        });
    }

    /**
     * Whether a line without a rate could have been taxed: a line placed
     * before line rates were kept reads as NULL like an untaxed one. Its
     * frozen class says whether its product carries tax; a class gone since
     * says nothing, so only an order that took no tax answers no.
     *
     * @param OrderItem $line
     * @param Order $order
     * @return bool
     */
    private static function mayBeTaxed(OrderItem $line, Order $order): bool
    {
        $class = (string) $line->item_class;

        return class_exists($class)
            ? is_a($class, TaxableInterface::class, true)
            : $order->getTax() !== 0;
    }

    /**
     * Run a public call's writes, holding the events they dispatch, then send
     * them in the order dispatched — also when a write threw, so money
     * written never goes unannounced, and a listener never stops the writes.
     * A call inside another sends with the outermost. Every event goes out
     * though a listener throws; then the write's throwable leaves the call,
     * else the first listener's. Inside a lock the sender still keeps them
     * for its commit.
     *
     * @template T
     * @param callable(): T $writes
     * @return T
     *
     * @throws Throwable What a write or a listener threw.
     */
    private function holding(callable $writes): mixed
    {
        if ($this->held !== null) {
            return $writes();
        }

        $this->held = [];

        try {
            $result = $writes();
        } catch (Throwable $thrown) {
            $this->send();

            throw $thrown;
        }

        $error = $this->send();

        if ($error !== null) {
            throw $error;
        }

        return $result;
    }

    /**
     * Keep an event for the end of the call under way.
     *
     * @param OrderEvent $event
     * @return void
     */
    private function hold(OrderEvent $event): void
    {
        if ($this->held === null) {
            $this->events->dispatch($event);

            return;
        }

        $this->held[] = $event;
    }

    /**
     * Send the held events, every one though a listener throws, and stop
     * holding.
     *
     * @return Throwable|null The first one a reaction or listener threw.
     */
    private function send(): ?Throwable
    {
        $held = $this->held ?? [];
        $this->held = null;
        $error = null;

        foreach ($held as $event) {
            try {
                $this->events->dispatch($event);
            } catch (Throwable $thrown) {
                $error ??= $thrown;
            }
        }

        return $error;
    }

    /**
     * Dispatch {@see BalanceChanged} when the balance written differs from
     * the one the order held. An order that held none, never saved, has
     * nothing to compare.
     *
     * @param Order $order
     * @param int|string|null $before As the order held it.
     * @param int $after
     * @return void
     */
    private function balanceMoved(
        Order $order,
        int|string|null $before,
        int $after
    ): void {
        if ($before === null || (int) $before === $after) {
            return;
        }

        $this->hold(new BalanceChanged($order, (int) $before, $after));
    }

    /**
     * Dispatch {@see MoneyReceived} for a capture just written, or
     * {@see Credited} for a credit; nothing for any other kind.
     *
     * @param Order $order
     * @param PaymentEntry $entry
     * @return void
     */
    private function announce(Order $order, PaymentEntry $entry): void
    {
        $event = match ($entry->kind) {
            EntryKind::Captured->value => new MoneyReceived($order, $entry),
            EntryKind::Credited->value => new Credited($order, $entry),
            default => null,
        };

        if ($event !== null) {
            $this->hold($event);
        }
    }

    /**
     * The status the entries say (D7a in docs/payment.md): paid in full
     * wins; otherwise money decides once somebody paid for the order
     * ({@see Order::isPaidFor()}), the current attempt captured, or there is
     * none; otherwise the current attempt's last report does — canceled once
     * it was abandoned.
     *
     * @param Order $order
     * @return PaymentStatus
     */
    public function derive(Order $order): PaymentStatus
    {
        if ($this->isPaidInFull($order)) {
            return PaymentStatus::Paid;
        }

        $attempt = $order->getAttemptStatus();

        // A re-placed order awaiting payment, or a fresh attempt: the old
        // attempts' money does not describe it. Once somebody paid for it, a
        // later attempt (a top-up) or report does not take it back.
        if ($attempt !== null && !$order->isPaidFor()) {
            return $attempt;
        }

        if (!$order->hasCapture()) {
            return PaymentStatus::Pending;
        }

        if (!$order->isPaidFor()) {
            return PaymentStatus::Refunded;
        }

        return $order->getReturned() > 0
            ? PaymentStatus::PartiallyRefunded
            : PaymentStatus::Paid;
    }

    /**
     * Something was captured and the money kept covers the frozen total — a
     * €0 capture on a free order included.
     *
     * @param Order $order
     * @return bool
     */
    private function isPaidInFull(Order $order): bool
    {
        return $order->hasCapture() && $order->getNet() >= $order->getTotal();
    }

    /**
     * Write a status onto the order, and dispatch its event only when it
     * differs from what the order said before. Pending dispatches nothing.
     *
     * Two requests can settle the same report at once — the provider's return
     * and its webhook arrive together — each with the order as it loaded it.
     * Only the one whose write finds the column still as it read it moves the
     * status, and only that one dispatches.
     *
     * @param Order $order
     * @param PaymentStatus $status
     * @return void
     */
    private function settle(Order $order, PaymentStatus $status): void
    {
        $before = $order->getPaymentStatus();

        // Also rewrites a legacy '' as 'pending' — same reading, no event.
        if ($order->payment_status !== $status->value) {
            $moved = $this->moveStatus(
                $order,
                $order->payment_status,
                $status->value
            );
            $order->payment_status = $status->value;

            if (!$moved) {
                return;
            }
        }

        if ($status === $before) {
            return;
        }

        $event = match ($status) {
            PaymentStatus::Pending => null,
            PaymentStatus::Paid => Paid::class,
            PaymentStatus::Failed => PaymentFailed::class,
            PaymentStatus::Canceled => PaymentCanceled::class,
            PaymentStatus::Expired => PaymentExpired::class,
            PaymentStatus::Refunded => PaymentRefunded::class,
            PaymentStatus::PartiallyRefunded
                => PaymentPartiallyRefunded::class,
        };

        // Money arriving does not make a canceled order bought: no Paid, so
        // nothing fulfils it. Its balance already says the money is to give
        // back. See docs/payment.md#a-canceled-order.
        if (
            $event === Paid::class &&
            $order->getState() === OrderState::Canceled
        ) {
            return;
        }

        if ($event !== null) {
            $this->hold(new $event($order));
        }
    }

    /**
     * Write a movement no payment attempt made — a credit, money received
     * outside the gateway — unless its reference is written already, then
     * recompute. Filed under its own reference as payment id, never the
     * order's current attempt, whose status reports derive() reads.
     *
     * @param Order $order
     * @param string $provider
     * @param Movement $movement
     * @param string|null $method Kept on a capture.
     * @return void
     */
    private function writeOwn(
        Order $order,
        string $provider,
        Movement $movement,
        ?string $method = null
    ): void {
        $order->forgetPaymentEntries();

        foreach ($order->getPaymentEntries() as $entry) {
            if (
                $entry->provider === $provider &&
                $entry->kind === $movement->kind->value &&
                $entry->reference === $movement->reference
            ) {
                $this->recompute($order);

                return;
            }
        }

        $entry = $this->entry(
            $order,
            $provider,
            $movement->reference,
            $movement->kind
        );
        $entry->amount = $movement->amount;
        $entry->reference = $movement->reference;
        $entry->method = $method;
        $this->write($entry);
        $this->announce($order, $entry);

        $this->recompute($order);
    }

    /**
     * The provider an attempt was started under, else the gateway's: an
     * order paid before the ledger has no entry to say.
     *
     * @param Order $order
     * @param string $paymentId
     * @return string
     */
    private function providerOf(Order $order, string $paymentId): string
    {
        foreach ($order->getPaymentEntries() as $entry) {
            if ($entry->payment_id === $paymentId) {
                return $entry->provider;
            }
        }

        return $this->payment?->provider() ?? '';
    }

    /**
     * A fresh entry, not yet written.
     *
     * @param Order|null $order
     * @param string $provider
     * @param string $paymentId
     * @param EntryKind $kind
     * @return PaymentEntry
     */
    private function entry(
        ?Order $order,
        string $provider,
        string $paymentId,
        EntryKind $kind
    ): PaymentEntry {
        $entry = new PaymentEntry();
        $entry->created = $this->clock->now()->getTimestamp();
        $entry->order = $order;
        $entry->provider = $provider;
        $entry->payment_id = $paymentId;
        $entry->kind = $kind->value;

        return $entry;
    }

    /**
     * Move `payment_status` from what this request read to $to, unless another
     * request moved it first, and set `updated` from the ledger's clock. The
     * ledger's other write, and a test seam like {@see write()}.
     *
     * @param Order $order
     * @param string|null $from
     * @param string $to
     * @return bool Whether this call moved it
     */
    protected function moveStatus(Order $order, ?string $from, string $to): bool
    {
        return Connection::get()->update_query(
            'UPDATE `' .
                Order::get_full_table_name() .
                '` SET payment_status = ?, updated = ? WHERE id = ?' .
                ' AND payment_status <=> ?',
            $to,
            $this->clock->now()->getTimestamp(),
            (int) $order->id,
            $from
        ) === 1;
    }

    /**
     * Write `balance`, and `updated` from the ledger's clock, rather than save()
     * the whole row: a webhook's copy of the order would otherwise put back
     * every column staff changed since it loaded. A test seam like
     * {@see write()}.
     *
     * @param Order $order
     * @param int $balance
     * @return void
     */
    protected function writeBalance(Order $order, int $balance): void
    {
        Connection::get()->update_query(
            'UPDATE `' .
                Order::get_full_table_name() .
                '` SET balance = ?, updated = ? WHERE id = ?',
            $balance,
            $this->clock->now()->getTimestamp(),
            (int) $order->id
        );
    }

    /**
     * Write the totals {@see retotal()} counted and the balance, `updated`
     * from the ledger's clock with them, in one statement, only while the
     * row is placed: a copy read before a cancel puts no total back on a
     * canceled order. Columns alone rather than save(), for the reason
     * {@see writeBalance()} gives. A test seam like {@see write()}.
     *
     * @param Order $order
     * @return void
     */
    protected function writeTotals(Order $order): void
    {
        Connection::get()->update_query(
            'UPDATE `' .
                Order::get_full_table_name() .
                '` SET subtotal = ?, reduction = ?, tax = ?, total = ?,' .
                ' balance = ?, updated = ? WHERE id = ? AND state NOT IN (?, ?, ?)',
            $order->subtotal,
            $order->reduction,
            $order->tax,
            $order->total,
            $order->balance,
            $this->clock->now()->getTimestamp(),
            (int) $order->id,
            '',
            OrderState::Draft->value,
            OrderState::Canceled->value
        );
    }

    /**
     * Release every living cart linked to the edited order: soft-delete it,
     * as {@see \Tnt\Ecommerce\Cart\CartRelease} does at Paid, and keep its
     * link as provenance. A soft-deleted cart is absent to the storage, so
     * the customer's next visit starts a fresh cart, and a checkout can no
     * longer re-place the order over the edit. In {@see retotal()}'s call, so
     * inside the lock the edit and the release commit or roll back together.
     * A test seam like {@see write()}.
     *
     * @param Order $order
     * @param int $now The unix time for `deleted`, from the ledger's clock.
     * @return void
     */
    protected function releaseBaskets(Order $order, int $now): void
    {
        Connection::get()->update_query(
            'UPDATE `' .
                CartModel::get_full_table_name() .
                '` SET `deleted` = ? WHERE `order` = ? AND `deleted` IS NULL',
            $now,
            (int) $order->id
        );
    }

    /**
     * Write the state canceled, the balance and the order's `canceled_at`
     * together, `updated` from the ledger's clock with them, only while the row
     * is placed — neither canceled nor a draft, '' being a draft too; a
     * project's own word counts as placed — the same compare-and-set as
     * {@see moveStatus()}, so of two requests canceling the same order only
     * one cancels it. Columns alone rather than save(), for the reason
     * {@see writeBalance()} gives. A test seam like {@see write()}.
     *
     * @param Order $order
     * @param int $balance
     * @return bool Whether this call canceled it
     */
    protected function writeCancel(Order $order, int $balance): bool
    {
        return Connection::get()->update_query(
            'UPDATE `' .
                Order::get_full_table_name() .
                '` SET state = ?, balance = ?, canceled_at = ?, updated = ?' .
                ' WHERE id = ? AND state NOT IN (?, ?, ?)',
            OrderState::Canceled->value,
            $balance,
            $order->canceled_at,
            $this->clock->now()->getTimestamp(),
            (int) $order->id,
            '',
            OrderState::Draft->value,
            OrderState::Canceled->value
        ) === 1;
    }

    /**
     * Append one entry. A test seam: override it to keep the ledger in
     * memory.
     *
     * @param PaymentEntry $entry
     * @return void
     */
    protected function write(PaymentEntry $entry): void
    {
        $entry->save();
    }

    /**
     * A reported word, or null for none — '' says nothing either.
     *
     * @param string|null $value
     * @return string|null
     */
    private static function nonEmpty(?string $value): ?string
    {
        $value = $value === null ? '' : trim($value);

        return $value === '' ? null : $value;
    }

    /**
     * The uniqueness key, as UNIQUE (`provider`, `kind`, `reference`).
     *
     * @param string $provider
     * @param string $kind
     * @param string $reference
     * @return string
     */
    private static function key(
        string $provider,
        string $kind,
        string $reference
    ): string {
        return $provider . "\0" . $kind . "\0" . $reference;
    }
}
