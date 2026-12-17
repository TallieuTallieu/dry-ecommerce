<?php

namespace Tnt\Ecommerce\Events\Order;

use Tnt\Ecommerce\Contracts\OrderInterface;

/**
 * The ledger wrote a different balance for the order: money moved, the
 * total was edited ({@see \Tnt\Ecommerce\Payment\PaymentLedger::rebalance()})
 * or the shop canceled it. Not at placing or re-placing: {@see Created}
 * stands for the new balance there. See docs/events.md.
 */
class BalanceChanged extends OrderEvent
{
    private int $before;

    private int $after;

    /**
     * @param OrderInterface $order
     * @param int $before The balance the order held, in cents.
     * @param int $after The balance written, in cents.
     */
    public function __construct(OrderInterface $order, int $before, int $after)
    {
        parent::__construct($order);
        $this->before = $before;
        $this->after = $after;
    }

    /**
     * @return int Cents.
     */
    public function getBefore(): int
    {
        return $this->before;
    }

    /**
     * @return int Cents.
     */
    public function getAfter(): int
    {
        return $this->after;
    }
}
