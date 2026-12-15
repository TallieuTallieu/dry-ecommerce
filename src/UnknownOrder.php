<?php

declare(strict_types=1);

namespace Tnt\Ecommerce;

use RuntimeException;

/**
 * {@see \Tnt\Ecommerce\Order\OrderLock::run()} found no order row to lock:
 * an id that was never saved, or an order deleted since it was read. See
 * docs/orders.md#locking-an-order.
 */
final class UnknownOrder extends RuntimeException
{
    private function __construct(string $message)
    {
        parent::__construct($message);
    }

    /**
     * @param int $id The id that was looked up.
     * @return self
     */
    public static function id(int $id): self
    {
        return new self(sprintf('No order #%d to lock.', $id));
    }
}
