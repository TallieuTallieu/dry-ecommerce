<?php

namespace Tnt\Ecommerce\Events\Order;

use Tnt\Ecommerce\Contracts\OrderInterface;

/**
 * The shop edited a placed order's lines and the ledger counted its money
 * again ({@see \Tnt\Ecommerce\Payment\PaymentLedger::retotal()}). On every
 * retotal it does not refuse, after {@see BalanceChanged} when the balance
 * moved; also when the total stayed. By then the order has let go of its
 * customer's basket. See docs/events.md.
 */
class Edited extends OrderEvent
{
    private int $before;

    private int $after;

    /**
     * @param OrderInterface $order
     * @param int $before The total the order held, in cents.
     * @param int $after The total written, in cents.
     */
    public function __construct(OrderInterface $order, int $before, int $after)
    {
        parent::__construct($order);
        $this->before = $before;
        $this->after = $after;
    }

    /**
     * The total before the edit.
     *
     * @return int Cents.
     */
    public function getBefore(): int
    {
        return $this->before;
    }

    /**
     * The total after the edit.
     *
     * @return int Cents.
     */
    public function getAfter(): int
    {
        return $this->after;
    }
}
