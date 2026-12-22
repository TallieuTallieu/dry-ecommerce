<?php

declare(strict_types=1);

namespace Tnt\Ecommerce\Order;

use dry\db\Connection;
use ReflectionMethod;
use Throwable;
use Tnt\Ecommerce\Events\OrderEvents;
use Tnt\Ecommerce\Model\Models;
use Tnt\Ecommerce\Model\Order;
use Tnt\Ecommerce\Repository\OrderRepository;
use Tnt\Ecommerce\UnknownOrder;

/**
 * Runs a change on an order with its row locked, in a transaction of its
 * own (on dry 6, inside the caller's when one is open): two requests
 * changing the same order — a staff edit and the payment webhook, say —
 * take turns instead of overwriting each other. The order
 * events dispatched inside wait for the commit. A container singleton, since
 * the nesting count must be shared. See docs/orders.md#locking-an-order.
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

    private ?OrderEvents $events;

    /**
     * @param OrderEvents|null $events The container's sender, whose events
     *                                 wait for the commit. Without it the
     *                                 events go out as they are dispatched.
     */
    public function __construct(?OrderEvents $events = null)
    {
        $this->events = $events;
    }

    /**
     * Open a transaction at READ COMMITTED, lock the order's row, call $fn
     * with the order as read under the lock, and commit; on any throwable,
     * roll back and rethrow. Read committed so that every plain read in $fn
     * sees what other requests committed while this one waited for the
     * lock, not the snapshot from before it. The order events dispatched
     * meanwhile go out after the commit, and are dropped on a rollback; a
     * listener's throwable then leaves run() with the change committed.
     * Nested inside another run(), it locks and calls $fn within the outer
     * transaction, which commits or rolls back for both, and sends the
     * events. Inside a transaction of your own, on dry 6, its transaction
     * is a savepoint in yours: the level is your transaction's, the row stays
     * locked until you commit, and the events go out before your commit.
     * Before dry 6, never call it there: MySQL refuses to change the
     * isolation level, so it throws before starting one (else dry's START
     * TRANSACTION would commit yours). Call {@see OrderRepository::lock()}
     * there instead.
     *
     * @template T
     * @param Order|int $order The order or its id; a fresh copy is read, of
     *                         the order's own class.
     * @param callable(Order): T $fn
     * @return T What $fn returned.
     *
     * @throws UnknownOrder When there is no such order row.
     */
    public function run(Order|int $order, callable $fn): mixed
    {
        $outermost = $this->depth === 0;

        if ($outermost) {
            $this->start();
            $this->events?->open();
        }

        $this->depth++;

        try {
            $result = $fn($this->locked($order));

            if ($outermost) {
                $this->commit();
            }
        } catch (Throwable $error) {
            if ($outermost) {
                // First, so a rollback that throws still drops them.
                $this->events?->drop();
                $this->rollback();
            }

            throw $error;
        } finally {
            $this->depth--;
        }

        // Once the lock is free, so a listener can take it again.
        if ($outermost) {
            $this->events?->flush();
        }

        return $result;
    }

    /**
     * Open the transaction at READ COMMITTED: in one call on dry 6, which
     * nests it in an open transaction, else in two.
     *
     * @return void
     */
    private function start(): void
    {
        if ($this->startsIsolated()) {
            $this->beginIsolated();

            return;
        }

        $this->isolate();
        $this->begin();
    }

    /**
     * @param Order|int $order
     * @return Order
     *
     * @throws UnknownOrder
     */
    private function locked(Order|int $order): Order
    {
        if ($order instanceof Order) {
            $id = (int) $order->id;

            return $this->lock($id, $order::class) ??
                throw UnknownOrder::id($id);
        }

        return $this->lock($order, Models::order()) ??
            throw UnknownOrder::id($order);
    }

    /**
     * Read and lock the row. A test seam like
     * {@see \Tnt\Ecommerce\Payment\PaymentLedger::writeBalance()}.
     *
     * @param int $id
     * @param class-string<Order> $class What to read the row as; the
     *        package's class reads as the one `ecommerce.models` names.
     * @return Order|null
     */
    protected function lock(int $id, string $class = Order::class): ?Order
    {
        return OrderRepository::create()->lock($id, $class);
    }

    /**
     * Whether dry's start_transaction() takes the isolation level, as dry
     * 6's does. A test seam, as {@see lock()}.
     *
     * @return bool
     */
    protected function startsIsolated(): bool
    {
        return (new ReflectionMethod(
            Connection::class,
            'start_transaction'
        ))->getNumberOfParameters() > 0;
    }

    /**
     * Start a transaction at READ COMMITTED with dry 6's start_transaction(),
     * which only applies the level to the outermost one. Through
     * reflection, since dry 4 and 5's takes no argument. A test seam, as
     * {@see lock()}.
     *
     * @return void
     */
    protected function beginIsolated(): void
    {
        (new ReflectionMethod(Connection::class, 'start_transaction'))->invoke(
            Connection::get(),
            'READ COMMITTED'
        );
    }

    /**
     * Set the next transaction's isolation level, before dry 6; MySQL
     * refuses it inside one. A test seam, as {@see lock()}.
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
     * Start a transaction, before dry 6. A test seam, as {@see lock()}.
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
