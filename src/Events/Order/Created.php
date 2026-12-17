<?php

namespace Tnt\Ecommerce\Events\Order;

use Tnt\Ecommerce\Contracts\OrderInterface;

/**
 * The order was placed; again when it is re-placed, which
 * {@see isRePlaced()} tells. See docs/orders.md#re-placement.
 */
class Created extends OrderEvent
{
    private bool $rePlaced;

    /**
     * @param OrderInterface $order
     * @param bool $rePlaced Whether the order was placed already.
     */
    public function __construct(OrderInterface $order, bool $rePlaced = false)
    {
        parent::__construct($order);
        $this->rePlaced = $rePlaced;
    }

    /**
     * Whether this placing re-placed an order that was placed already.
     *
     * @return bool
     */
    public function isRePlaced(): bool
    {
        return $this->rePlaced;
    }
}
