<?php

declare(strict_types=1);

namespace Tests\Support;

use Tnt\Ecommerce\Model\PaymentEntry;

/**
 * An order's payment history kept on the instance instead of read from
 * `ecommerce_payment_entry` — what {@see InMemoryPaymentLedger} writes into.
 * `$entries` stands in for the table: the order still remembers what it read
 * ({@see \Tnt\Ecommerce\Model\Order::forgetPaymentEntries()}).
 */
trait KeepsPaymentEntries
{
    /**
     * @var list<PaymentEntry>
     */
    public array $entries = [];

    /**
     * How many times the order read `$entries` — what a query would cost.
     */
    public int $fetches = 0;

    /**
     * @return list<PaymentEntry>
     */
    protected function fetchPaymentEntries(): array
    {
        $this->fetches++;

        return $this->entries;
    }

    /**
     * @param PaymentEntry $entry
     * @return void
     */
    public function keepPaymentEntry(PaymentEntry $entry): void
    {
        $this->entries[] = $entry;
    }
}
