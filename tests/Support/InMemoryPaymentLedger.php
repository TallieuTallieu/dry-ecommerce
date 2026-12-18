<?php

declare(strict_types=1);

namespace Tests\Support;

use dry\db\DuplicateEntryException;
use Tnt\Ecommerce\Model\Coupon;
use Tnt\Ecommerce\Model\Order;
use Tnt\Ecommerce\Model\PaymentEntry;
use Tnt\Ecommerce\Order\OrderState;
use Tnt\Ecommerce\Payment\PaymentLedger;

/**
 * The production ledger over its writes: entries land in memory, and on
 * the order when it keeps its own ({@see KeepsPaymentEntries}); a voucher's
 * balance in {@see $voucherBalances}; a voucher creditAsCoupon() issues in
 * {@see $coupons}. Holds the
 * table's UNIQUE (`provider`, `kind`, `reference`) too, so a duplicate write
 * fails here the way it would in MySQL. `payment_status`, `balance` and `state` are
 * kept per order row, so two orders with one id are two requests on the same
 * row.
 */
final class InMemoryPaymentLedger extends PaymentLedger
{
    /**
     * Every entry written, in order — `unknown_payment` ones included.
     *
     * @var list<PaymentEntry>
     */
    public array $written = [];

    /**
     * `payment_status` as the table holds it, per order row. A row this
     * ledger has not moved yet holds what its first mover read.
     *
     * @var array<int|string, string|null>
     */
    public array $statuses = [];

    /**
     * `balance` as the table holds it, per order row.
     *
     * @var array<int|string, int>
     */
    public array $balances = [];

    /**
     * `state` as the ledger wrote it, per order row: what a cancel's
     * compare-and-set tests.
     *
     * @var array<int|string, string>
     */
    public array $states = [];

    /**
     * A voucher's `balance` as `ecommerce_coupon` holds it, per coupon id.
     *
     * @var array<int, int>
     */
    public array $voucherBalances = [];

    /**
     * @param PaymentEntry $entry
     * @return void
     */
    protected function write(PaymentEntry $entry): void
    {
        if ($entry->reference !== null) {
            foreach ($this->written as $existing) {
                if (
                    $existing->provider === $entry->provider &&
                    $existing->kind === $entry->kind &&
                    $existing->reference === $entry->reference
                ) {
                    throw new DuplicateEntryException(
                        'provider_kind_reference'
                    );
                }
            }
        }

        $entry->id = count($this->written) + 1;
        $this->written[] = $entry;

        $order = $entry->order;

        if ($order !== null && method_exists($order, 'keepPaymentEntry')) {
            $order->keepPaymentEntry($entry);
        }
    }

    /**
     * @param Order $order
     * @param string|null $from
     * @param string $to
     * @return bool
     */
    protected function moveStatus(Order $order, ?string $from, string $to): bool
    {
        $row = $order->id ?? 'object ' . spl_object_id($order);

        if (
            array_key_exists($row, $this->statuses) &&
            $this->statuses[$row] !== $from
        ) {
            return false;
        }

        $this->statuses[$row] = $to;

        return true;
    }

    /**
     * @param Order $order
     * @param int $balance
     * @return void
     */
    protected function writeBalance(Order $order, int $balance): void
    {
        $this->balances[
            $order->id ?? 'object ' . spl_object_id($order)
        ] = $balance;
    }

    /**
     * What each `writeTotals()` statement wrote, in order: one per retotal.
     *
     * @var list<array{subtotal: mixed, reduction: mixed, tax: mixed, total: mixed, balance: mixed}>
     */
    public array $totalWrites = [];

    /**
     * @param Order $order
     * @return void
     */
    protected function writeTotals(Order $order): void
    {
        $this->totalWrites[] = [
            'subtotal' => $order->subtotal,
            'reduction' => $order->reduction,
            'tax' => $order->tax,
            'total' => $order->total,
            'balance' => $order->balance,
        ];
        $this->balances[$order->id ?? 'object ' . spl_object_id($order)] =
            (int) $order->balance;
    }

    /**
     * `ecommerce_cart`, the rows `releaseBaskets()` reaches; null for none.
     */
    public ?CartTable $carts = null;

    /**
     * The order each `releaseBaskets()` statement was for, in order.
     *
     * @var list<int|null>
     */
    public array $released = [];

    /**
     * The UPDATE: soft-delete every living row linked to the order, keeping
     * the link.
     *
     * @param Order $order
     * @param int $now
     * @return void
     */
    protected function releaseBaskets(Order $order, int $now): void
    {
        $this->released[] = $order->id;

        foreach ($this->carts->rows ?? [] as $row) {
            if ($row->order === $order->id && $row->deleted === null) {
                $row->deleted = $now;
            }
        }
    }

    /**
     * The compare-and-set: a row this ledger has not canceled yet reads as
     * placed — cancel() already refused a draft by its own copy.
     *
     * @param Order $order
     * @param int $balance
     * @return bool
     */
    protected function writeCancel(Order $order, int $balance): bool
    {
        $row = $order->id ?? 'object ' . spl_object_id($order);

        if (
            in_array(
                $this->states[$row] ?? null,
                [OrderState::Canceled->value, OrderState::Draft->value],
                true
            )
        ) {
            return false;
        }

        $this->states[$row] = OrderState::Canceled->value;
        $this->balances[$row] = $balance;

        return true;
    }

    /**
     * As the UPDATE: LEAST() of the balance and the amount, never below 0.
     *
     * @param int $coupon
     * @param int $amount
     * @return int
     */
    protected function takeCouponBalance(int $coupon, int $amount): int
    {
        $taken = max(0, min($this->voucherBalances[$coupon] ?? 0, $amount));

        if ($taken > 0) {
            $this->voucherBalances[$coupon] -= $taken;
        }

        return $taken;
    }

    /**
     * @param int $coupon
     * @param int $amount
     * @return void
     */
    protected function restoreCouponBalance(int $coupon, int $amount): void
    {
        $this->voucherBalances[$coupon] =
            ($this->voucherBalances[$coupon] ?? 0) + $amount;
    }

    /**
     * Where the vouchers creditAsCoupon() issues are kept: their rows and
     * codes; made at the first issue when the test gave none.
     */
    public ?CouponStore $coupons = null;

    /**
     * Codes the issued vouchers get, in order, before random ones.
     *
     * @var list<string>
     */
    public array $voucherCodes = [];

    /**
     * The real issue — a voucher of $cents with its note, saved, its code
     * generated — kept in {@see $coupons}.
     *
     * @param int $cents
     * @param string $note
     * @return Coupon
     */
    protected function issueVoucher(int $cents, string $note): Coupon
    {
        $this->coupons ??= new CouponStore();

        $voucher = InMemoryCoupon::voucher($cents)->savingTo($this->coupons);
        $code = array_shift($this->voucherCodes);

        if ($code !== null) {
            $voucher->generated = [$code];
        }

        $voucher->note = $note;
        $voucher->save();

        return $voucher;
    }

    /**
     * Delete the voucher's row and its code from {@see $coupons}.
     *
     * @param Coupon $voucher
     * @return void
     */
    protected function withdrawVoucher(Coupon $voucher): void
    {
        if ($this->coupons !== null) {
            unset(
                $this->coupons->coupons[(int) $voucher->id],
                $this->coupons->codes[(int) $voucher->id]
            );
        }
    }

    /**
     * The kinds written so far, in order — the shape most tests assert.
     *
     * @return list<string>
     */
    public function kinds(): array
    {
        return array_map(
            static fn(PaymentEntry $entry): string => $entry->kind,
            $this->written
        );
    }
}
