<?php

declare(strict_types=1);

namespace Tests\Support;

use Tnt\Ecommerce\Console\FillOrderLineFiguresCommand;
use Tnt\Ecommerce\Contracts\BuyableInterface;
use Tnt\Ecommerce\Contracts\CouponInterface;
use Tnt\Ecommerce\Model\Order;
use Tnt\Ecommerce\Model\OrderItem;

/**
 * The real command with its queries in memory: `$orders` are the rows, by
 * id, and a line whose `reduction` is NULL is one still to freeze.
 */
final class FakeFillOrderLineFiguresCommand extends FillOrderLineFiguresCommand
{
    /**
     * @var array<int, Order>
     */
    public array $orders = [];

    /**
     * Each order's lines, by order id, in the order they were written.
     *
     * @var array<int, list<OrderItem>>
     */
    public array $lines = [];

    /**
     * The coupon behind each order's code, by order id.
     *
     * @var array<int, CouponInterface>
     */
    public array $coupons = [];

    /**
     * Each line's product as it is today, by line id; a missing one is gone.
     *
     * @var array<int, BuyableInterface>
     */
    public array $buyables = [];

    /**
     * Ids of orders whose row is gone, their lines left behind.
     *
     * @var list<int>
     */
    public array $gone = [];

    /**
     * The batches asked for, as [after, limit].
     *
     * @var list<array{int, int}>
     */
    public array $pages = [];

    protected function fillDeliveryRates(int|float $rate): int
    {
        $filled = 0;

        foreach ($this->orders as $order) {
            if (
                $order->delivery_vat_percentage === null &&
                !in_array((string) $order->state, ['', 'draft'], true)
            ) {
                $order->delivery_vat_percentage = $rate;
                $filled++;
            }
        }

        return $filled;
    }

    protected function orderIdsWithUnfrozenLines(int $after, int $limit): array
    {
        $this->pages[] = [$after, $limit];
        $ids = [];

        foreach ($this->lines as $id => $lines) {
            // As the join does: lines without an order, and a draft's, are
            // left. One in $gone was listed, then deleted before it was read.
            if ($id <= $after) {
                continue;
            }

            if (in_array($id, $this->gone, true)) {
                $ids[] = $id;
                continue;
            }

            $state = (string) ($this->orders[$id]->state ?? '');

            if (in_array($state, ['', 'draft'], true)) {
                continue;
            }

            foreach ($lines as $line) {
                if ($id > $after && $line->reduction === null) {
                    $ids[] = $id;
                    break;
                }
            }
        }

        sort($ids);

        return array_slice($ids, 0, $limit);
    }

    protected function order(int $id): ?Order
    {
        return in_array($id, $this->gone, true)
            ? null
            : $this->orders[$id] ?? null;
    }

    protected function linesOf(Order $order): array
    {
        return $this->lines[(int) $order->id] ?? [];
    }

    protected function couponOf(Order $order): ?CouponInterface
    {
        return $this->coupons[(int) $order->id] ?? null;
    }

    protected function buyableOf(OrderItem $line): ?BuyableInterface
    {
        return $this->buyables[(int) $line->id] ?? null;
    }

    protected function freezeLine(
        OrderItem $line,
        int $reduction,
        ?string $title
    ): int {
        if ($line->reduction !== null) {
            return 0;
        }

        $line->reduction = $reduction;
        $line->title ??= $title;

        return 1;
    }
}
