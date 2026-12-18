<?php

declare(strict_types=1);

namespace Tnt\Ecommerce;

use Tnt\Ecommerce\Model\Order;

/**
 * How a refusal names the order it refused: its reference, the `order_id` a
 * customer quotes, else `#` and its row id. An order that was never saved
 * reads `#?`. One place, so every message names an order the same way.
 *
 * @internal
 */
trait NamesOrder
{
    /**
     * @param Order $order
     * @return string Its reference, else `#` and its row id.
     */
    private static function name(Order $order): string
    {
        $reference = (string) $order->order_id;

        return $reference !== '' ? $reference : '#' . ($order->id ?? '?');
    }
}
