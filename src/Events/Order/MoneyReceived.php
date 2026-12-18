<?php

namespace Tnt\Ecommerce\Events\Order;

use Tnt\Ecommerce\Contracts\OrderInterface;
use Tnt\Ecommerce\Model\PaymentEntry;

/**
 * The ledger wrote a capture: money arrived for the order, through the
 * gateway or outside it ({@see \Tnt\Ecommerce\Payment\PaymentLedger::receive()}).
 * Also on a paid order (a supplement) and on a canceled one; a replayed report
 * writes nothing and sends nothing. See docs/events.md.
 */
class MoneyReceived extends OrderEvent
{
    private PaymentEntry $entry;

    /**
     * @param OrderInterface $order
     * @param PaymentEntry $entry The capture written.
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
