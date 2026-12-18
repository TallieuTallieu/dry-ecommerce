<?php

namespace Tnt\Ecommerce\Events\Order;

use Tnt\Ecommerce\Contracts\OrderInterface;
use Tnt\Ecommerce\Model\PaymentEntry;

/**
 * {@see \Tnt\Ecommerce\Payment\PaymentLedger::credit()},
 * {@see \Tnt\Ecommerce\Payment\PaymentLedger::creditAsCoupon()} or
 * {@see \Tnt\Ecommerce\Payment\PaymentLedger::creditVoucher()} wrote a
 * credit: money given back other than by a refund. Crediting the same
 * reference again writes nothing and sends nothing. See docs/events.md.
 */
class Credited extends OrderEvent
{
    private PaymentEntry $entry;

    /**
     * @param OrderInterface $order
     * @param PaymentEntry $entry The credit written.
     */
    public function __construct(OrderInterface $order, PaymentEntry $entry)
    {
        parent::__construct($order);
        $this->entry = $entry;
    }

    /**
     * @return PaymentEntry
     */
    public function getEntry(): PaymentEntry
    {
        return $this->entry;
    }
}
