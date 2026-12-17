<?php

declare(strict_types=1);

namespace Tests\Support;

use Throwable;
use Tnt\Ecommerce\Model\Order;
use Tnt\Ecommerce\Model\OrderLogEntry;
use Tnt\Ecommerce\Order\OrderLog;

/**
 * The production order log over its one write: lines land in memory. Set
 * {@see $failure} to make the write throw, as a missing table would.
 */
final class InMemoryOrderLog extends OrderLog
{
    /**
     * Every line written, in order.
     *
     * @var list<OrderLogEntry>
     */
    public array $written = [];

    /**
     * What the next writes throw, or null to write.
     */
    public ?Throwable $failure = null;

    /**
     * Called with each line as it is written: a test notes it among the
     * lock's statements.
     *
     * @var (\Closure(OrderLogEntry): void)|null
     */
    public ?\Closure $onWrite = null;

    /**
     * @param Order $order
     * @return list<OrderLogEntry>
     */
    public function of(Order $order): array
    {
        return array_values(
            array_filter(
                $this->written,
                static fn(OrderLogEntry $line): bool => $line->order?->id ===
                    $order->id
            )
        );
    }

    /**
     * @param OrderLogEntry $line
     * @return void
     */
    protected function save(OrderLogEntry $line): void
    {
        if ($this->failure !== null) {
            throw $this->failure;
        }

        $line->id = count($this->written) + 1;
        $this->written[] = $line;

        if ($this->onWrite !== null) {
            ($this->onWrite)($line);
        }
    }
}
