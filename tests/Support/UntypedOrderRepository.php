<?php

declare(strict_types=1);

namespace Tests\Support;

use Tnt\Ecommerce\Model\Order;
use Tnt\Ecommerce\Repository\OrderRepository;

/**
 * A project's order repository written before the template: no `@extends`.
 * Run by nothing: PHPStan reads it, to hold that the default keeps it clean.
 */
final class UntypedOrderRepository extends OrderRepository
{
    /**
     * @return Order|null
     */
    public function testOrder(): ?Order
    {
        return $this->byOrderId('TEST')->firstOrNull();
    }
}
