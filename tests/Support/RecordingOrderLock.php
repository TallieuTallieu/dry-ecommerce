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
     * Record a step taken inside the callback, among the statements.
     *
     * @param string $step
     * @return void
     */
    public function note(string $step): void
    {
        $this->calls[] = $step;
    }

    protected function lock(int $id): ?Order
    {
        $this->calls[] = 'lock ' . $id;

        return $this->orders[$id] ?? null;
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
