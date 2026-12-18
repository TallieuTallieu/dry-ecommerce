<?php

declare(strict_types=1);

namespace Tnt\Ecommerce\Payment;

use dry\db\Connection;
use dry\db\DuplicateEntryException;
use Oak\Contracts\Dispatcher\DispatcherInterface;
use Psr\Clock\ClockInterface;
use Throwable;
use Tnt\Ecommerce\AlreadyCanceled;
use Tnt\Ecommerce\AlreadyPaid;
use Tnt\Ecommerce\Clock\HeldClock;
use Tnt\Ecommerce\Discount\CouponType;
use Tnt\Ecommerce\Contracts\CancelsPaymentInterface;
use Tnt\Ecommerce\Contracts\PaymentInterface;
use Tnt\Ecommerce\Contracts\SupplementsPaymentInterface;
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
use Tnt\Ecommerce\Model\Coupon;
use Tnt\Ecommerce\Model\Order;
use Tnt\Ecommerce\Model\OrderItem;
use Tnt\Ecommerce\Model\PaymentEntry;
use Tnt\Ecommerce\NoBalanceDue;
use Tnt\Ecommerce\NotCreditable;
use Tnt\Ecommerce\NotPlaced;
use Tnt\Ecommerce\NotRetotalable;
use Tnt\Ecommerce\NotSupplementable;
use Tnt\Ecommerce\Order\OrderState;
use Tnt\Ecommerce\PaymentUnderWay;
use Tnt\Ecommerce\Repository\DiscountCodeRepository;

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

    /**
     * The provider a voucher's take is filed under ({@see takeVoucher()}).
     */
    public const PROVIDER_VOUCHER = PaymentEntry::PROVIDER_VOUCHER;

    /**
     * The method a voucher's take is captured with ({@see takeVoucher()}):
     * its own word, so a take never reads as Mollie's `voucher` method.
     */
    public const METHOD_STORE_VOUCHER = PaymentEntry::METHOD_STORE_VOUCHER;

    /**
     * The provider money given back as a new voucher is filed under
     * ({@see creditAsCoupon()}), the voucher's code its reference.
     */
    public const PROVIDER_COUPON = 'coupon';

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
     * Record what pay() did for a just-placed order, or supplement() for a
     * paid one. The attempt becomes the order's current one; a refusal
     * leaves an order nobody paid for failed and re-placeable, and gives
     * back what a voucher paid toward it. A paid order stays paid.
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
                // an id would read. Once somebody paid for the order, or it is
                // paid in full, money decides, as derive() reads it: a refused
                // supplement leaves a paid order paid.
                // Nobody paid for it: what a voucher paid toward it goes back.
                $paidFor = self::somebodyPaidFor($order);

                if (!$paidFor) {
                    $this->giveBack($order, $this->takesFor($order, null));
                }

                $this->rebalance($order);
                $this->settle(
                    $order,
                    $paidFor || $this->isPaidInFull($order)
                        ? $this->derive($order)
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
     * time. When the current attempt came to nothing on an order nobody paid
     * for, what a voucher paid toward it goes back first.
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

            $this->settleAttempt($order);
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
     *                         looks payment ids up per provider. To give
     *                         it as a new voucher, {@see creditAsCoupon()}.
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
     * attempt's with start(). A voucher's take toward the abandoned attempt
     * goes back with it and is not taken again, so pay() charges the whole
     * outstanding: only re-placing takes from the basket's voucher anew.
     * Redirects nowhere: the caller sends the visitor on, or mails a
     * redirect's address. See docs/payment.md#paying-again.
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
     * Start a supplement: a payment for the balance due of a paid order
     * whose total rose, beside its first payment, through $gateway's
     * supplement(). Whatever payment is under way is abandoned first
     * ({@see abandon()}), so one is live at a time; as there, the gateway
     * bound to the ledger is asked to withdraw it, not $gateway. Money that
     * lands meanwhile counts: the balance due is read after, and charged
     * whole. The new attempt is recorded as {@see start()} records a
     * placement's, and becomes the order's current one: the order keeps
     * reading paid, and a refusal leaves it so. An earlier supplement stays
     * findable by its entries; money on it still lands, as a capture, and an
     * over-payment reads as to give back. Redirects nowhere: the caller
     * sends the visitor on, or mails a redirect's address. Run it inside
     * {@see \Tnt\Ecommerce\Order\OrderLock::run()}. See
     * docs/payment.md#paying-the-balance-due.
     *
     * @param Order $order
     * @param PaymentInterface $gateway
     * @return PaymentOutcome What supplement() answered.
     *
     * @throws NotSupplementable When $gateway is no
     *                           {@see SupplementsPaymentInterface}; nothing
     *                           is written then.
     * @throws NotPlaced For a draft.
     * @throws AlreadyCanceled If the shop canceled it.
     * @throws NoBalanceDue Unless the order's payment position is balance
     *                      due, before or after its payment under way was
     *                      abandoned.
     */
    public function startSupplement(
        Order $order,
        PaymentInterface $gateway
    ): PaymentOutcome {
        if (!($gateway instanceof SupplementsPaymentInterface)) {
            throw NotSupplementable::gateway($gateway);
        }

        // Abandoning sends its events before the supplement is started: a
        // listener that throws on them stops it before supplement().
        $due = $this->holding(function () use ($order): int {
            $order->forgetPaymentEntries();

            if ($order->getState() === OrderState::Draft) {
                throw NotPlaced::toSupplement($order);
            }

            if ($order->getState() === OrderState::Canceled) {
                throw AlreadyCanceled::toSupplement($order);
            }

            // Refused before anything is abandoned: an order nobody paid
            // for keeps its checkout.
            $this->refuseUnlessDue($order);

            $this->abandon($order);
            $this->recompute($order);

            // The payment under way may have been paid before it was
            // withdrawn.
            $this->refuseUnlessDue($order);

            return $order->balanceFromEntries();
        });

        $outcome = $gateway->supplement($order, $due);
        $this->start($order, $gateway->provider(), $outcome);

        return $outcome;
    }

    /**
     * Refuse a supplement unless the entries put the order at balance due.
     *
     * @param Order $order
     * @return void
     *
     * @throws NoBalanceDue
     */
    private function refuseUnlessDue(Order $order): void
    {
        $order->forgetPaymentEntries();

        $position = PaymentPosition::of(
            $this->derive($order),
            $order->balanceFromEntries(),
            $order->getState()
        );

        match ($position) {
            PaymentPosition::BalanceDue => null,
            PaymentPosition::PartiallyRefunded
                => throw NoBalanceDue::partiallyRefunded($order),
            PaymentPosition::Paid,
            PaymentPosition::ToGiveBack,
            PaymentPosition::Canceled
                => throw NoBalanceDue::nothingDue($order),
            PaymentPosition::Open,
            PaymentPosition::NotPaid,
            PaymentPosition::Refunded
                => throw NoBalanceDue::notPaidFor($order),
        };
    }

    /**
     * End the order's payment under way ({@see Order::hasPaymentUnderWay()}),
     * a supplement on a paid order included, so a restart or a payment outside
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
                // Ended without money, apply() gives the voucher back; paid
                // meanwhile, the voucher's take stands.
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

            $this->settleAttempt($order);
        });
    }

    /**
     * Pay what a voucher can of a placed order, as {@see
     * \Tnt\Ecommerce\Cart\Cart::place()} does after Created and before
     * pay(): take up to the order's balance — never more than its total —
     * off the voucher's balance in one statement, so two orders paying with
     * one voucher at once never spend more than it holds, and book what it
     * took as a capture under {@see PROVIDER_VOUCHER}, method `store_voucher`, the
     * coupon on the entry. A take that covers the order also reports it
     * paid, a `status_reported` under its reference, so the order stays paid
     * once its total is raised ({@see Order::isPaidByVoucher()}). Then
     * recompute: a take that covers the order pays it, and dispatches Paid;
     * a partial one reports nothing and leaves it pending for the gateway to
     * charge the rest ({@see Order::getOutstanding()}). See
     * docs/payment.md#vouchers.
     *
     * @param Order $order
     * @param Coupon $voucher
     * @return PaymentReport|null What the voucher paid, as a settled report
     *                            under its own reference; null when it paid
     *                            nothing (not a voucher, empty, nothing due).
     *
     * @throws \Random\RandomException If the system has no secure randomness.
     */
    public function takeVoucher(Order $order, Coupon $voucher): ?PaymentReport
    {
        return $this->holding(function () use (
            $order,
            $voucher
        ): ?PaymentReport {
            $order->forgetPaymentEntries();

            $balance = $order->balanceFromEntries();
            $due = min($order->getTotal(), $balance);

            if (!$voucher->isVoucher() || $voucher->id === null || $due <= 0) {
                return null;
            }

            $coupon = (int) $voucher->id;
            $taken = $this->takeCouponBalance($coupon, $due);

            if ($taken <= 0) {
                return null;
            }

            $reference =
                self::PROVIDER_VOUCHER . '_' . bin2hex(random_bytes(8));

            $entry = $this->entry(
                $order,
                self::PROVIDER_VOUCHER,
                $reference,
                EntryKind::Captured
            );
            $entry->amount = $taken;
            $entry->reference = $reference;
            $entry->method = self::METHOD_STORE_VOUCHER;
            $entry->coupon = $coupon;

            try {
                $this->write($entry);
            } catch (Throwable $thrown) {
                // Not booked, so not taken.
                $this->restoreCouponBalance($coupon, $taken);

                throw $thrown;
            }

            $this->announce($order, $entry);

            // Paid whole, the take reports it, so a raised total later
            // leaves the order paid (Order::isPaidByVoucher()).
            if ($taken >= $balance) {
                $paid = $this->entry(
                    $order,
                    self::PROVIDER_VOUCHER,
                    $reference,
                    EntryKind::StatusReported
                );
                $paid->status = PaymentStatus::Paid->value;
                $paid->coupon = $coupon;
                $this->write($paid);
            }

            $this->recompute($order);

            return new PaymentReport(
                $reference,
                PaymentStatus::Paid,
                [new Movement(EntryKind::Captured, $reference, $taken)],
                self::PROVIDER_VOUCHER
            );
        });
    }

    /**
     * Give back what a voucher paid toward an attempt that will not be paid:
     * every take of the order paired with it — booked after the attempt
     * before it started, up to its own start — not given back yet. With no
     * $paymentId, the takes after the order's last attempt started: a
     * placement whose pay() threw. Each give-back writes a `capture_reversed`
     * under the take's reference first, and only the call whose entry was
     * written puts the money back on the voucher, so a take goes back once.
     * Then recompute. See docs/payment.md#vouchers.
     *
     * @param Order $order
     * @param string|null $paymentId The attempt the voucher paid toward.
     * @return void
     */
    public function giveBackVouchers(
        Order $order,
        ?string $paymentId = null
    ): void {
        $this->holding(function () use ($order, $paymentId): void {
            $order->forgetPaymentEntries();
            $this->giveBack($order, $this->takesFor($order, $paymentId));
            $this->recompute($order);
        });
    }

    /**
     * Put a voucher's take on a canceled order back on the same voucher, as
     * a credit: a `credited` under {@see PROVIDER_VOUCHER}, the take's
     * reference and coupon, filed under a payment id of its own so the
     * Ledger shows it as a Credited row. For an order somebody paid for;
     * {@see cancel()} gives a take on an order nobody paid for back itself.
     * The whole take or nothing: a part, or a new code, is a {@see credit()}.
     * The entry is written first, and only the call that wrote it puts the
     * money back on the voucher, so a take is credited once. Then recompute.
     * See docs/payment.md#vouchers.
     *
     * @param Order $order
     * @param string $reference The take's reference.
     * @return bool Whether this call credited it; false when it was already.
     *
     * @throws NotCreditable When the order is not canceled, no take of it
     *                       stands under $reference, or it kept less than
     *                       the take.
     * @throws \Random\RandomException If the system has no secure randomness.
     */
    public function creditVoucher(Order $order, string $reference): bool
    {
        return $this->holding(function () use ($order, $reference): bool {
            $order->forgetPaymentEntries();

            if ($order->getState() !== OrderState::Canceled) {
                throw NotCreditable::notCanceled($order);
            }

            $take = null;

            foreach ($order->getCaptures() as $capture) {
                if (
                    $capture->isVoucherTake() &&
                    $capture->reference === $reference
                ) {
                    $take = $capture;
                }
            }

            if ($take === null) {
                throw NotCreditable::noTake($order, $reference);
            }

            if (isset(self::creditedTakes($order)[$reference])) {
                return false;
            }

            if ($order->getNet() < $take->getAmount()) {
                throw NotCreditable::notKept($order, $take->getAmount());
            }

            $entry = $this->putBackOnVoucher(
                $order,
                $take,
                EntryKind::Credited,
                self::PROVIDER_VOUCHER . '_' . bin2hex(random_bytes(8))
            );

            if ($entry === null) {
                // Another request credited it first.
                $this->recompute($order);

                return false;
            }

            $this->announce($order, $entry);
            $this->recompute($order);

            return true;
        });
    }

    /**
     * Give money back as a new voucher: issue a voucher of $cents with
     * $note ({@see issueVoucher()}), its code generated, then book it as a
     * `credited` under {@see PROVIDER_COUPON}, its reference the voucher's
     * code — filed under that code as payment id, like {@see credit()}. The
     * entry carries no coupon: it moves the order's money, not the voucher's
     * balance, so the voucher's History stays empty until it is spent. The
     * voucher is saved first; when the entry cannot be written it is
     * withdrawn again ({@see withdrawVoucher()}). Announces {@see Credited},
     * then recomputes: {@see BalanceChanged}. For a placed or canceled
     * order, and never more than it has to give back: the balance below 0.
     * Run it inside {@see \Tnt\Ecommerce\Order\OrderLock::run()}. See
     * docs/payment.md#credits.
     *
     * @param Order $order
     * @param int $cents Above 0, at most what is to give back.
     * @param string $note The voucher's note, for staff.
     * @return Coupon The voucher, saved, with its code.
     *
     * @throws NotPlaced For a draft.
     * @throws NotCreditable For 0 cents or less, an order with nothing to
     *                       give back, or more than it has.
     * @throws \Throwable What saving the voucher or writing the entry threw.
     */
    public function creditAsCoupon(
        Order $order,
        int $cents,
        string $note
    ): Coupon {
        return $this->holding(function () use ($order, $cents, $note): Coupon {
            $order->forgetPaymentEntries();

            if ($order->getState() === OrderState::Draft) {
                throw NotPlaced::toCredit($order);
            }

            if ($cents <= 0) {
                throw NotCreditable::notAnAmount($order, $cents);
            }

            $toGiveBack = -$order->balanceFromEntries();

            if ($toGiveBack <= 0) {
                throw NotCreditable::nothingToGiveBack($order);
            }

            if ($cents > $toGiveBack) {
                throw NotCreditable::moreThanToGiveBack(
                    $order,
                    $cents,
                    $toGiveBack
                );
            }

            $voucher = $this->issueVoucher($cents, $note);
            $code = $voucher->get_code();

            $entry = $this->entry(
                $order,
                self::PROVIDER_COUPON,
                $code,
                EntryKind::Credited
            );
            $entry->amount = $cents;
            $entry->reference = $code;

            try {
                $this->write($entry);
            } catch (Throwable $thrown) {
                // Not booked, so not given.
                $this->withdrawVoucher($voucher);

                throw $thrown;
            }

            $this->announce($order, $entry);
            $this->recompute($order);

            return $voucher;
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
     * writes no money, but for one thing: on an order nobody paid for, the
     * call that canceled it gives a voucher's takes back. Record what goes
     * back next: a refund through the gateway, {@see creditAsCoupon()} for
     * a new voucher, {@see credit()} for a discount code, or
     * {@see creditVoucher()} for a voucher's take. See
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

            // Nobody paid for it: what a voucher paid goes back, now that
            // this call canceled it.
            $takes = self::somebodyPaidFor($order)
                ? []
                : array_values(
                    array_filter(
                        $order->getCaptures(),
                        static fn(
                            PaymentEntry $capture
                        ): bool => $capture->isVoucherTake()
                    )
                );

            if ($takes !== []) {
                $this->giveBack($order, $takes);
                $order->forgetPaymentEntries();
                $balance = $order->balanceFromEntries();
                $this->writeBalance($order, $balance);
                $order->balance = $balance;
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

        $paidFor = self::somebodyPaidFor($order);

        // A re-placed order awaiting payment, or a fresh attempt: the old
        // attempts' money does not describe it. Once somebody paid for it, a
        // later attempt (a supplement) or report does not take it back.
        if ($attempt !== null && !$paidFor) {
            return $attempt;
        }

        if (!$paidFor) {
            // Money captured and every cent of it returned; else nothing
            // captured, or a voucher's take alone.
            return $order->hasCapture() && $order->getReturned() > 0
                ? PaymentStatus::Refunded
                : PaymentStatus::Pending;
        }

        return $order->getReturned() > 0
            ? PaymentStatus::PartiallyRefunded
            : PaymentStatus::Paid;
    }

    /**
     * Whether somebody paid for the order, as the status reads it: a
     * voucher's take short of the total is no payment — the gateway charges
     * the rest, before or after its attempt starts. One that paid the order
     * whole is.
     *
     * @param Order $order
     * @return bool
     */
    private static function somebodyPaidFor(Order $order): bool
    {
        return $order->isPaidByVoucher() || $order->isPaidForBesidesVouchers();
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
     * Recompute after the current attempt's report, giving back first what
     * a voucher paid toward that attempt once it came to nothing — failed,
     * expired, canceled or abandoned — on an order nobody paid for, so the
     * recompute sees the give-back.
     *
     * @param Order $order
     * @return void
     */
    private function settleAttempt(Order $order): void
    {
        $order->forgetPaymentEntries();

        // Only with a current attempt does derive() read one's status.
        if ($this->derive($order)->cameToNothing()) {
            $this->giveBack(
                $order,
                $this->takesFor($order, (string) $order->payment_id)
            );
        }

        $this->recompute($order);
    }

    /**
     * Give $takes back: per take a `capture_reversed` under its reference,
     * written first, and only when this call wrote it the money back on the
     * voucher, so a take goes back once however many requests try. A take
     * already credited back onto its voucher ({@see creditVoucher()}) is
     * skipped: the voucher has its money. Recomputes nothing.
     *
     * @param Order $order
     * @param list<PaymentEntry> $takes
     * @return void
     */
    private function giveBack(Order $order, array $takes): void
    {
        $credited = self::creditedTakes($order);

        foreach ($takes as $take) {
            if (isset($credited[(string) $take->reference])) {
                continue;
            }

            // Null when another request gave it back first.
            $this->putBackOnVoucher(
                $order,
                $take,
                EntryKind::CaptureReversed,
                $take->payment_id
            );
        }
    }

    /**
     * Put a take's money back on its voucher, once: write the entry of
     * $kind under the take's reference first, and only the call whose
     * entry was written restores the coupon balance — UNIQUE (provider,
     * kind, reference) refuses every other. Answers the written entry, or
     * null when another request wrote it first.
     *
     * @param Order $order
     * @param PaymentEntry $take
     * @param EntryKind $kind `capture_reversed` or `credited`.
     * @param string $paymentId
     * @return PaymentEntry|null
     */
    private function putBackOnVoucher(
        Order $order,
        PaymentEntry $take,
        EntryKind $kind,
        string $paymentId
    ): ?PaymentEntry {
        $entry = $this->entry(
            $order,
            self::PROVIDER_VOUCHER,
            $paymentId,
            $kind
        );
        $entry->amount = $take->getAmount();
        $entry->reference = $take->reference;
        $entry->coupon = $take->getCouponId();

        try {
            $this->write($entry);
        } catch (DuplicateEntryException) {
            return null;
        }

        if ($entry->coupon !== null) {
            $this->restoreCouponBalance($entry->coupon, $take->getAmount());
        }

        return $entry;
    }

    /**
     * The references of the takes credited back onto their voucher.
     *
     * @param Order $order
     * @return array<string, true>
     */
    private static function creditedTakes(Order $order): array
    {
        $credited = [];

        foreach ($order->getPaymentEntries() as $entry) {
            if (
                $entry->provider === self::PROVIDER_VOUCHER &&
                $entry->kind === EntryKind::Credited->value
            ) {
                $credited[(string) $entry->reference] = true;
            }
        }

        return $credited;
    }

    /**
     * A voucher's takes on the order paired with an attempt, not given back:
     * those booked after the attempt before it started, up to its own start;
     * with no attempt named, those after the last one started. A take that
     * paid the order whole belongs to no attempt: a supplement started after it
     * comes to nothing without giving it back.
     *
     * @param Order $order
     * @param string|null $paymentId
     * @return list<PaymentEntry>
     */
    private function takesFor(Order $order, ?string $paymentId): array
    {
        $takes = [];

        foreach ($order->getPaymentEntries() as $entry) {
            if ($entry->kind === EntryKind::AttemptStarted->value) {
                if ($paymentId !== null && $entry->payment_id === $paymentId) {
                    break;
                }

                $takes = [];

                continue;
            }

            if ($entry->isVoucherTake()) {
                $takes[] = $entry;
            }
        }

        $captures = $order->getCaptures();
        $paidWhole = [];

        foreach ($order->getPaymentEntries() as $entry) {
            if (
                $entry->provider === PaymentEntry::PROVIDER_VOUCHER &&
                $entry->kind === EntryKind::StatusReported->value
            ) {
                $paidWhole[(string) $entry->payment_id] = true;
            }
        }

        return array_values(
            array_filter(
                $takes,
                static fn(PaymentEntry $take): bool => !isset(
                    $paidWhole[(string) $take->payment_id]
                ) && in_array($take, $captures, true)
            )
        );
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
     * Take up to $amount off a voucher's balance in one statement, never
     * below 0, and answer what it took: LEAST() against the balance as the
     * row holds it, so two takes at once never spend more than it has, and
     * LAST_INSERT_ID(expr) hands the figure back to this connection alone. A
     * test seam like {@see write()}.
     *
     * @param int $coupon
     * @param int $amount Cents, above 0.
     * @return int Cents taken; 0 when the row is gone, empty or no voucher.
     */
    protected function takeCouponBalance(int $coupon, int $amount): int
    {
        $connection = Connection::get();
        $statement = $connection->prepare(
            'UPDATE `ecommerce_coupon`' .
                ' SET `balance` = `balance` - LAST_INSERT_ID(LEAST(`balance`, ?))' .
                ' WHERE `id` = ? AND `type` = ? AND `balance` > 0'
        );
        $type = CouponType::Voucher->value;
        $statement->bind_param('iis', $amount, $coupon, $type);

        if (!$statement->execute()) {
            throw new \RuntimeException($statement->error);
        }

        // Checked first: an UPDATE that matched nothing leaves an earlier
        // insert's id behind.
        if ($statement->affected_rows !== 1) {
            return 0;
        }

        $taken = $connection->query_field('SELECT LAST_INSERT_ID()');

        return is_numeric($taken) ? (int) $taken : 0;
    }

    /**
     * Put cents back on a voucher's balance. A test seam like {@see write()}.
     *
     * @param int $coupon
     * @param int $amount
     * @return void
     */
    protected function restoreCouponBalance(int $coupon, int $amount): void
    {
        Connection::get()->update_query(
            'UPDATE `ecommerce_coupon` SET `balance` = `balance` + ? WHERE `id` = ?',
            $amount,
            $coupon
        );
    }

    /**
     * Issue the voucher {@see creditAsCoupon()} gives: a voucher of $cents
     * with $note, saved, its code generated. A test seam like
     * {@see write()}.
     *
     * @param int $cents
     * @param string $note
     * @return Coupon
     */
    protected function issueVoucher(int $cents, string $note): Coupon
    {
        $voucher = Coupon::voucher($cents);
        $voucher->note = $note;
        $voucher->save();

        return $voucher;
    }

    /**
     * Delete a voucher {@see issueVoucher()} just issued, and its code, when
     * its credit could not be written. A test seam like {@see write()}.
     *
     * @param Coupon $voucher
     * @return void
     */
    protected function withdrawVoucher(Coupon $voucher): void
    {
        DiscountCodeRepository::create()
            ->forCoupon(Coupon::class, (int) $voucher->id)
            ->firstOrNull()
            ?->delete();
        $voucher->delete();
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
