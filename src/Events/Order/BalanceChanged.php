<?php

namespace Tnt\Ecommerce\Events\Order;

use Tnt\Ecommerce\Contracts\OrderInterface;

/**
 * The ledger wrote a different balance for the order: money moved, the
 * order was edited ({@see \Tnt\Ecommerce\Payment\PaymentLedger::retotal()},
 * which sends {@see Edited} after it) or the shop canceled it. Not at placing or re-placing: {@see Created}
 * stands for the new balance there. Its before is the balance on the copy of
 * the order the ledger was handed, so it is exact only inside
 * {@see \Tnt\Ecommerce\Order\OrderLock::run()}, on the locked copy; outside
 * the lock a stale copy can report a wrong before, or a move another request
 * already reported. See docs/events.md.
 */
class BalanceChanged extends OrderEvent
{
    private int $before;

    private int $after;

    /**
     * @param OrderInterface $order
     * @param int $before The balance the order held, in cents: the copy
     *                    handed to the ledger, not the row read again.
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
