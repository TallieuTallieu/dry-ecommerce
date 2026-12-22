<?php

declare(strict_types=1);

namespace Tests\Support;

use Tnt\Ecommerce\Model\Order;
use Tnt\Ecommerce\Order\OrderLock;

/**
 * The real {@see OrderLock} with its statements taken out: each one is kept
 * in order, and the locking read answers from the orders the test put in
 * the "table".
 */
final class RecordingOrderLock extends OrderLock
{
    /**
     * @var list<string>
     */
    public array $calls = [];

    /**
     * The rows a lock can find, by id.
     *
     * @var array<int, Order>
     */
    public array $orders = [];

    /**
     * The class each lock read its row as, in order.
     *
     * @var list<class-string<Order>>
     */
    public array $classes = [];

    /**
     * Whether the "connection" is dry 6's, whose start_transaction() takes
     * the isolation level.
     *
     * @var bool
     */
    public bool $dry6 = false;

    /**
     * Record a step taken inside the callback, among the statements.
     *
     * @param string $step
     * @return void
     */
    public function note(string $step): void
    {
        $this->calls[] = $step;
    }

    protected function lock(int $id, string $class = Order::class): ?Order
    {
        $this->calls[] = 'lock ' . $id;
        $this->classes[] = $class;

        return $this->orders[$id] ?? null;
    }

    protected function startsIsolated(): bool
    {
        return $this->dry6;
    }

    protected function beginIsolated(): void
    {
        $this->calls[] = 'start READ COMMITTED';
    }

    protected function isolate(): void
    {
        $this->calls[] = 'isolate';
    }

    protected function begin(): void
    {
        $this->calls[] = 'begin';
    }

    protected function commit(): void
    {
        $this->calls[] = 'commit';
    }

    protected function rollback(): void
    {
        $this->calls[] = 'rollback';
    }
}
