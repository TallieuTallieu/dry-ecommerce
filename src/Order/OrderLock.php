<?php

declare(strict_types=1);

namespace Tnt\Ecommerce\Order;

use dry\db\Connection;
use Throwable;
use Tnt\Ecommerce\Model\Order;
use Tnt\Ecommerce\Repository\OrderRepository;
use Tnt\Ecommerce\UnknownOrder;

/**
 * Runs a change on an order with its row locked, in a transaction of its
 * own: two requests changing the same order — a staff edit and another staff
 * edit, say — take turns instead of overwriting each other. The payment
 * webhook does not take this lock yet. A container singleton, since the
 * nesting count must be shared. See docs/orders.md#locking-an-order.
 */
class OrderLock
{
    /**
     * How many run() calls are on the stack; only the outermost opens and
     * closes the transaction.
     *
     * @var int
     */
    private int $depth = 0;

    /**
     * Open a transaction at READ COMMITTED, lock the order's row, call $fn
     * with the order as read under the lock, and commit; on any throwable,
     * roll back and rethrow. Read committed so that every plain read in $fn
     * sees what other requests committed while this one waited for the
     * lock, not the snapshot from before it. Nested inside another run(), it
     * locks and calls $fn within the outer transaction, which commits or
     * rolls back for both. Never call it inside a transaction of your own:
     * MySQL refuses to change the isolation level there, so it throws before
     * starting one (else dry's START TRANSACTION would commit yours). Call
     * {@see OrderRepository::lock()} there instead.
     *
     * @template T
     * @param Order|int $order The order or its id; a fresh copy is read.
     * @param callable(Order): T $fn
     * @return T What $fn returned.
     *
     * @throws UnknownOrder When there is no such order row.
     */
    public function run(Order|int $order, callable $fn): mixed
    {
        $outermost = $this->depth === 0;

        if ($outermost) {
            $this->isolate();
            $this->begin();
        }

        $this->depth++;

        try {
            $result = $fn($this->locked($order));

            if ($outermost) {
                $this->commit();
            }

            return $result;
        } catch (Throwable $error) {
            if ($outermost) {
                $this->rollback();
            }

            throw $error;
        } finally {
            $this->depth--;
        }
    }

    /**
     * @param Order|int $order
     * @return Order
     *
     * @throws UnknownOrder
     */
    private function locked(Order|int $order): Order
    {
        $id = $order instanceof Order ? (int) $order->id : $order;

        return $this->lock($id) ?? throw UnknownOrder::id($id);
    }

    /**
     * Read and lock the row. A test seam like
     * {@see \Tnt\Ecommerce\Payment\PaymentLedger::writeBalance()}.
     *
     * @param int $id
     * @return Order|null
     */
    protected function lock(int $id): ?Order
    {
        return OrderRepository::create()->lock($id);
    }

    /**
     * Set the next transaction's isolation level; MySQL refuses it inside
     * one. A test seam, as {@see lock()}.
     *
     * @return void
     */
    protected function isolate(): void
    {
        Connection::get()->db_query(
            'SET TRANSACTION ISOLATION LEVEL READ COMMITTED'
        );
    }

    /**
     * A test seam, as {@see lock()}.
     *
     * @return void
     */
    protected function begin(): void
    {
        Connection::get()->start_transaction();
    }

    /**
     * A test seam, as {@see lock()}.
     *
     * @return void
     */
    protected function commit(): void
    {
        Connection::get()->commit();
    }

    /**
     * A test seam, as {@see lock()}.
     *
     * @return void
     */
    protected function rollback(): void
    {
        Connection::get()->rollback();
    }
}
