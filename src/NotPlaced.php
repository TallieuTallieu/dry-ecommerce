<?php

declare(strict_types=1);

namespace Tnt\Ecommerce;

use LogicException;
use Tnt\Ecommerce\Model\Order;

/**
 * Canceling an order that was never placed is refused: a draft is a
 * half-filled form, owes nothing and has nothing to cancel. See
 * docs/orders.md#canceling-an-order.
 */
final class NotPlaced extends LogicException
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
        return new self(
            sprintf(
                'Order #%s cannot be canceled: it is a draft, never placed.',
                $order->id ?? '?'
            )
        );
    }
}
