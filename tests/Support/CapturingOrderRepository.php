<?php

declare(strict_types=1);

namespace Tests\Support;

use Tnt\Ecommerce\Model\Order;
use Tnt\Ecommerce\Repository\OrderRepository;

/**
 * The real {@see OrderRepository} one step short of the connection: the
 * locking read is kept with its parameter and answered from a property.
 */
final class CapturingOrderRepository extends OrderRepository
{
    /**
     * @var list<array{string, int}>
     */
    public array $statements = [];

    /**
     * What the locking read finds.
     */
    public ?Order $row = null;

    protected function lockingRead(string $sql, int $id): ?Order
    {
        $this->statements[] = [$sql, $id];

        return $this->row;
    }
}
