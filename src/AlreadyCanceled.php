<?php

declare(strict_types=1);

namespace Tnt\Ecommerce;

use LogicException;
use Tnt\Ecommerce\Model\Order;

/**
 * Placing an order the shop canceled is refused, paid or not: the shop ended
 * it, and a new basket is a new order. Not {@see AlreadyPaid}: a caller that
 * catches that one to show a paid order's confirmation must not show it for
 * a canceled one. See docs/orders.md#canceling-an-order.
 */
final class AlreadyCanceled extends LogicException
{
    private function __construct(string $message)
    {
        parent::__construct($message);
    }

    /**
     * @param Order $order The order that was refused.
     * @return self
     */
    public static function order(Order $order): self
    {
        $reference = (string) $order->order_id;

        return new self(
            sprintf(
                'Order %s cannot be placed again: the shop canceled it. ' .
                    'A canceled order is never re-placed; a new basket is a ' .
                    'new order.',
                $reference !== '' ? $reference : '#' . ($order->id ?? '?')
            )
        );
    }
}
