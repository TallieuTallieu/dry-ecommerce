<?php

declare(strict_types=1);

namespace Tnt\Ecommerce\Cart;

use Psr\Clock\ClockInterface;
use Tnt\Ecommerce\Clock\HeldClock;
use Tnt\Ecommerce\Model\Cart as CartModel;
use Tnt\Ecommerce\Model\Order;
use Tnt\Ecommerce\Repository\CartRepository;

/**
 * Soft-deletes the cart behind a paid order. The Paid reaction of
 * {@see \Tnt\Ecommerce\Events\OrderEvents} calls this: the money arrived,
 * so the basket has become the order and must stop being anybody's cart —
 * but the row keeps its order link forever, which is the provenance it
 * survives for. See docs/payment.md.
 */
class CartRelease
{
    private ClockInterface $clock;

    /**
     * @param ClockInterface|null $clock What now is for `deleted`.
     */
    public function __construct(?ClockInterface $clock = null)
    {
        $this->clock = $clock ?? new HeldClock();
    }

    /**
     * @param Order $order
     * @return void
     */
    public function release(Order $order): void
    {
        if ($order->id === null) {
            return;
        }

        $cart = $this->cartOf($order);

        if ($cart === null) {
            return;
        }

        $cart->deleted = $this->clock->now()->getTimestamp();
        $cart->save();
    }

    /**
     * The living cart pointing at this order, or null. A test seam, same
     * shape as {@see Cart::newOrder()} — the query is the only line that
     * needs a database.
     *
     * @param Order $order
     * @return CartModel|null
     */
    protected function cartOf(Order $order): ?CartModel
    {
        return CartRepository::create()
            ->byOrder((int) $order->id)
            ->notDeleted()
            ->firstOrNull();
    }
}
