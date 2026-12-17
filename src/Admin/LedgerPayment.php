<?php

declare(strict_types=1);

namespace Tnt\Ecommerce\Admin;

use Tnt\Ecommerce\Model\Order;
use Tnt\Ecommerce\Model\PaymentEntry;
use Tnt\Ecommerce\Payment\EntryKind;
use Tnt\Ecommerce\Payment\PaymentStatus;

/**
 * One payment on the ledger's screens: the row dry lists per provider and
 * payment id, which is the payment's first entry. A page's rows read their
 * other entries and their orders from two queries for the whole page, made
 * in {@see query()}. See docs/admin.md#the-ledger.
 *
 * @internal Listed by {@see LedgerManager}.
 */
final class LedgerPayment extends PaymentEntry
{
    /**
     * dry's `where` test that keeps a payment's first entry only. Provider
     * and payment id both, so the lookup runs on their index.
     */
    public const FIRST_ENTRY =
        'NOT EXISTS (SELECT 1 FROM `' .
        self::TABLE .
        '` AS `earlier` WHERE `earlier`.`provider` = `' .
        self::TABLE .
        '`.`provider` AND `earlier`.`payment_id` = `' .
        self::TABLE .
        '`.`payment_id` AND `earlier`.`id` < `' .
        self::TABLE .
        '`.`id`)';

    /**
     * Each payment's entries, oldest first, by {@see paymentKey()}.
     *
     * @var array<string, list<PaymentEntry>>
     */
    private static array $entries = [];

    /**
     * @var array<int, Order>
     */
    private static array $orders = [];

    /**
     * dry's list query, then the entries and the orders of every payment
     * it found, a query each: no row reaches for its own.
     *
     * @param string $query
     * @param mixed ...$params
     * @return \dry\db\ResultSet<static>
     */
    public static function query($query, ...$params)
    {
        $rows = parent::query($query, ...$params);
        $payments = [];
        $orders = [];

        // dry rewinds the rows before it reads them.
        foreach ($rows as $row) {
            if (!($row instanceof self)) {
                continue;
            }

            $payments[self::paymentKey($row->provider, $row->payment_id)] = [
                $row->provider,
                $row->payment_id,
            ];

            $order = $row->orderId();

            if ($order !== null) {
                $orders[$order] = $order;
            }
        }

        if ($payments !== []) {
            self::remember(self::entriesOf(array_values($payments)));
        }

        if ($orders !== []) {
            foreach (
                Order::query(
                    'SELECT * FROM `' .
                        Order::TABLE .
                        '` WHERE `id` IN (' .
                        implode(', ', array_fill(0, count($orders), '?')) .
                        ')',
                    ...array_values($orders)
                )
                as $order
            ) {
                if ($order instanceof Order && $order->id !== null) {
                    self::$orders[$order->id] = $order;
                }
            }
        }

        return $rows;
    }

    /**
     * Keep payments' entries for their rows to read, in place of any kept
     * for the same payments before.
     *
     * @param iterable<PaymentEntry> $entries Oldest first.
     * @return void
     */
    public static function remember(iterable $entries): void
    {
        $payments = [];

        foreach ($entries as $entry) {
            $payments[
                self::paymentKey($entry->provider, $entry->payment_id)
            ][] = $entry;
        }

        self::$entries = $payments + self::$entries;
    }

    /**
     * Every entry of the payment, oldest first: the ones {@see query()} or
     * {@see remember()} kept, else read now.
     *
     * @return list<PaymentEntry>
     */
    public function entries(): array
    {
        $key = self::paymentKey($this->provider, $this->payment_id);

        if (!isset(self::$entries[$key])) {
            self::remember(
                self::entriesOf([[$this->provider, $this->payment_id]])
            );
        }

        return self::$entries[$key] ?? [];
    }

    /**
     * The status the provider reported last, or null while it reported
     * none the package knows.
     *
     * @return PaymentStatus|null
     */
    public function lastStatus(): ?PaymentStatus
    {
        $status = null;

        foreach ($this->entries() as $entry) {
            if ($entry->kind === EntryKind::StatusReported->value) {
                $status = $entry->getStatus() ?? $status;
            }
        }

        return $status;
    }

    /**
     * Whether it has an entry of the kind: a capture, of any amount, means
     * money came in on it.
     *
     * @param EntryKind $kind
     * @return bool
     */
    public function has(EntryKind $kind): bool
    {
        foreach ($this->entries() as $entry) {
            if ($entry->kind === $kind->value) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether money came in on it that was not reversed since: a capture,
     * of any amount, without a `capture_reversed` of its reference.
     *
     * @return bool
     */
    public function hasCapture(): bool
    {
        $reversed = [];

        foreach ($this->entries() as $entry) {
            if ($entry->kind === EntryKind::CaptureReversed->value) {
                $reversed[(string) $entry->reference] = true;
            }
        }

        foreach ($this->entries() as $entry) {
            if (
                $entry->kind === EntryKind::Captured->value &&
                !isset($reversed[(string) $entry->reference])
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * The money it brought in and kept: captured, less refunded and charged
     * back, plus what was reversed. A credit is no money received.
     *
     * @return int Cents.
     */
    public function received(): int
    {
        $cents = 0;

        foreach ($this->entries() as $entry) {
            $kind = EntryKind::tryFrom($entry->kind);

            if (
                $kind !== null &&
                $kind->movesMoney() &&
                $kind !== EntryKind::Credited
            ) {
                $cents += LedgerManager::signed($entry);
            }
        }

        return $cents;
    }

    /**
     * The order, from the page's orders when {@see query()} read them. dry
     * asks here for `$payment->order`.
     *
     * @return Order|null
     */
    public function get_order(): ?Order
    {
        $key = self::TABLE . '.order';
        $order = isset($this[$key]) ? $this[$key] : null;

        if ($order instanceof Order) {
            return $order;
        }

        $id = $this->orderId();

        return $id === null ? null : (self::$orders[$id] ??= Order::load($id));
    }

    /**
     * The order's row id as stored, without loading the order.
     *
     * @return int|null
     */
    private function orderId(): ?int
    {
        $key = self::TABLE . '.order';
        $order = isset($this[$key]) ? $this[$key] : null;

        if ($order instanceof Order) {
            return $order->id;
        }

        return is_numeric($order) ? (int) $order : null;
    }

    /**
     * The entries of some payments, oldest first, in one query.
     *
     * @param list<array{0: string, 1: string}> $payments Provider and payment id.
     * @return iterable<PaymentEntry>
     */
    private static function entriesOf(array $payments): iterable
    {
        $tests = [];
        $params = [];

        foreach ($payments as [$provider, $paymentId]) {
            $tests[] = '(`provider` = ? AND `payment_id` = ?)';
            $params[] = $provider;
            $params[] = $paymentId;
        }

        foreach (
            PaymentEntry::query(
                'SELECT * FROM `' .
                    self::TABLE .
                    '` WHERE ' .
                    implode(' OR ', $tests) .
                    ' ORDER BY `id` ASC',
                ...$params
            )
            as $entry
        ) {
            if ($entry instanceof PaymentEntry) {
                yield $entry;
            }
        }
    }

    /**
     * @param string $provider
     * @param string $paymentId
     * @return string
     */
    private static function paymentKey(
        string $provider,
        string $paymentId
    ): string {
        return $provider . "\0" . $paymentId;
    }
}
