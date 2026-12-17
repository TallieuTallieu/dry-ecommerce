<?php

namespace Tnt\Ecommerce\Events\Order;

use Tnt\Ecommerce\Contracts\OrderInterface;

/**
 * The order was placed; again when it is re-placed, which
 * {@see isReplacement()} tells. See docs/orders.md#re-placement.
 */
class Created extends OrderEvent
{
    private bool $replacement;

    /**
     * @param OrderInterface $order
     * @param bool $replacement Whether the order was placed already.
     */
    public function __construct(
        OrderInterface $order,
        bool $replacement = false
    ) {
        parent::__construct($order);
        $this->replacement = $replacement;
    }

    /**
     * Whether this placing re-placed an order that was placed already.
     *
     * @return bool
     */
    public function isReplacement(): bool
    {
        return $this->replacement;
    }
}
