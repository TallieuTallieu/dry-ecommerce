<?php

declare(strict_types=1);

namespace Tnt\Ecommerce\Payment;

use dry\db\Connection;
use Oak\Contracts\Dispatcher\DispatcherInterface;
use Tnt\Ecommerce\Events\Order\Canceled;
use Tnt\Ecommerce\Events\Order\Paid;
use Tnt\Ecommerce\Events\Order\PaymentCanceled;
use Tnt\Ecommerce\Events\Order\PaymentExpired;
use Tnt\Ecommerce\Events\Order\PaymentFailed;
use Tnt\Ecommerce\Events\Order\PaymentPartiallyRefunded;
use Tnt\Ecommerce\Events\Order\PaymentRefunded;
use Tnt\Ecommerce\Model\Order;
use Tnt\Ecommerce\Model\PaymentEntry;
use Tnt\Ecommerce\NotPlaced;
use Tnt\Ecommerce\Order\OrderState;

/**
 * The one writer of the payment ledger, of `payment_status` and of `balance`
 * — and so of a cancel, which rewrites the balance.
 * A gateway reports; this compares the report with what is written, adds only
 * what is missing, and derives the order's status and balance from the
 * entries. See docs/payment.md.
 */
class PaymentLedger
{
    /**
     * @var DispatcherInterface
     */
    private DispatcherInterface $dispatcher;

    /**
     * @param DispatcherInterface $dispatcher
     */
    public function __construct(DispatcherInterface $dispatcher)
    {
        $this->dispatcher = $dispatcher;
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
        $order->forgetPaymentEntries();

        $paymentId = match (true) {
            $outcome instanceof PaymentRedirect => $outcome->paymentId,
            $outcome instanceof PaymentSettled => $outcome->report->paymentId,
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

        $this->append(
            $order,
            $this->entry(
                $order,
                $provider,
                $paymentId,
                EntryKind::AttemptStarted
            )
        );

        $order->payment_id = $paymentId;
        $order->save();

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
        $order->forgetPaymentEntries();

        /** @var array<string, true> $written provider|kind|reference */
        $written = [];

        // An attempt starts out pending, so a pending report on a fresh
        // attempt is no change.
        $lastStatus = PaymentStatus::Pending;

        foreach ($order->getPaymentEntries() as $entry) {
            if ($entry->reference !== null) {
                $written[
                    self::key($entry->provider, $entry->kind, $entry->reference)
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

            $this->append($order, $entry);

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
            $this->append($order, $entry);
        }

        $this->recompute($order);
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
        $order->forgetPaymentEntries();

        $movement = new Movement(EntryKind::Credited, $reference, $amount);

        foreach ($order->getPaymentEntries() as $entry) {
            if (
                $entry->provider === $provider &&
                $entry->kind === EntryKind::Credited->value &&
                $entry->reference === $reference
            ) {
                $this->recompute($order);

                return;
            }
        }

        // No payment attempt gave this money back, so the credit is filed
        // under its own reference — never the order's current attempt, whose
        // status reports derive() reads.
        $entry = $this->entry(
            $order,
            $provider,
            $reference,
            EntryKind::Credited
        );
        $entry->amount = $movement->amount;
        $entry->reference = $movement->reference;
        $this->append($order, $entry);

        $this->recompute($order);
    }

    /**
     * Cancel a placed order: its state becomes canceled and its balance is
     * rewritten in the same write, since a canceled order owes nothing — all
     * the money it kept reads as to give back. Dispatches {@see Canceled}
     * once, from the call whose write canceled the order; canceling again,
     * here or in another request, rewrites the balance alone. Moves no status
     * and writes no money. Record what goes back next: a refund through the
     * gateway, or {@see credit()} for a discount code. See
     * docs/orders.md#canceling-an-order.
     *
     * @param Order $order
     * @return void
     *
     * @throws NotPlaced For a draft.
     */
    public function cancel(Order $order): void
    {
        $order->forgetPaymentEntries();

        if ($order->getState() === OrderState::Draft) {
            throw NotPlaced::order($order);
        }

        // The balance reads the state: set it first, and both land in one
        // write — never a canceled order still owing its total.
        $order->state = OrderState::Canceled->value;
        $balance = $order->balanceFromEntries();
        $order->balance = $balance;

        if (!$this->writeCancel($order, $balance)) {
            $this->writeBalance($order, $balance);

            return;
        }

        $this->dispatcher->dispatch(Canceled::class, new Canceled($order));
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
        $order->forgetPaymentEntries();
        $this->rebalance($order);
        $this->settle($order, $this->derive($order));
    }

    /**
     * Write only the order's balance — its frozen total less the money kept,
     * or nothing less the money kept once canceled — into `balance`. Neither
     * derives nor moves the status, so call it after changing an order's
     * total: the order stays paid while the balance says what is owed or to
     * give back. See docs/payment.md#the-balance.
     *
     * @param Order $order
     * @return void
     */
    public function rebalance(Order $order): void
    {
        $order->forgetPaymentEntries();
        $balance = $order->balanceFromEntries();

        $this->writeBalance($order, $balance);
        $order->balance = $balance;
    }

    /**
     * The status the entries say (D7a in docs/payment.md): paid in full
     * wins; otherwise money decides only when the current attempt captured
     * or there is none; otherwise the current attempt's last report does.
     *
     * @param Order $order
     * @return PaymentStatus
     */
    public function derive(Order $order): PaymentStatus
    {
        if ($this->isPaidInFull($order)) {
            return PaymentStatus::Paid;
        }

        $current = (string) $order->payment_id;
        $currentCaptured = false;
        $status = PaymentStatus::Pending;

        foreach ($order->getPaymentEntries() as $entry) {
            if ($current === '' || $entry->payment_id !== $current) {
                continue;
            }

            if ($entry->kind === EntryKind::Captured->value) {
                $currentCaptured = true;
            }

            if ($entry->kind === EntryKind::StatusReported->value) {
                $status = $entry->getStatus() ?? PaymentStatus::Pending;
            }
        }

        // A re-placed order awaiting payment, or a fresh attempt: the old
        // attempts' money does not describe it.
        if ($current !== '' && !$currentCaptured) {
            return $status;
        }

        if (!$order->hasCapture()) {
            return PaymentStatus::Pending;
        }

        $paid = $order->getPaid();
        $returned = $order->getReturned();

        if ($paid > 0 && $paid - $returned <= 0) {
            return PaymentStatus::Refunded;
        }

        return $returned > 0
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
            $this->dispatcher->dispatch($event, new $event($order));
        }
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
        $entry->created = time();
        $entry->order = $order;
        $entry->provider = $provider;
        $entry->payment_id = $paymentId;
        $entry->kind = $kind->value;

        return $entry;
    }

    /**
     * Move `payment_status` from what this request read to $to, unless another
     * request moved it first. The ledger's other write, and a test seam like
     * {@see write()}.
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
                '` SET payment_status = ? WHERE id = ? AND payment_status <=> ?',
            $to,
            (int) $order->id,
            $from
        ) === 1;
    }

    /**
     * Write `balance` alone rather than save() the whole row: a webhook's copy
     * of the order would otherwise put back every column staff changed since
     * it loaded. A test seam like {@see write()}.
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
                '` SET balance = ? WHERE id = ?',
            $balance,
            (int) $order->id
        );
    }

    /**
     * Write the state canceled and the balance together, only while the row
     * is neither canceled nor a draft — the same compare-and-set as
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
                '` SET state = ?, balance = ? WHERE id = ?' .
                " AND COALESCE(state, '') NOT IN (?, ?)",
            OrderState::Canceled->value,
            $balance,
            (int) $order->id,
            OrderState::Canceled->value,
            OrderState::Draft->value
        ) === 1;
    }

    /**
     * Write an entry of the order this ledger holds, and add it to that
     * order's remembered entries — never through `$entry->order`, which
     * would load a fresh copy.
     *
     * @param Order $order
     * @param PaymentEntry $entry
     * @return void
     */
    private function append(Order $order, PaymentEntry $entry): void
    {
        $this->write($entry);
        $order->rememberPaymentEntry($entry);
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
