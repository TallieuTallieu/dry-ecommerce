<?php

declare(strict_types=1);

namespace Tests\Support;

use Tnt\Ecommerce\Console\FillOrderBalancesCommand;
use Tnt\Ecommerce\Model\Order;

/**
 * The real command with its query in memory: `$orders` stands in for the
 * rows whose balance is NULL.
 */
final class FakeFillOrderBalancesCommand extends FillOrderBalancesCommand
{
    /**
     * @var list<Order>
     */
    public array $orders = [];

    /**
     * @return iterable<int, Order>
     */
    protected function ordersWithoutBalance(): iterable
    {
        return $this->orders;
    }
}
