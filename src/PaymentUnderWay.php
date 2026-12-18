<?php

declare(strict_types=1);

namespace Tnt\Ecommerce;

use LogicException;
use Tnt\Ecommerce\Model\Order;

/**
 * Editing an order is refused while a payment of its total is under way
 * ({@see Order::hasPaymentUnderWay()}), a supplement on a paid order too: the
 * customer could still pay the old total. Abandon the attempt first. See
 * docs/orders.md#when-an-edit-is-refused.
 */
final class PaymentUnderWay extends LogicException
{
    private function __construct(string $message)
    {
        parent::__construct($message);
    }

    /**
     * @param Order $order The order an edit refused
     *                     ({@see Order::editRefusal()}).
     * @return self
     */
    public static function toEdit(Order $order): self
    {
        $reference = (string) $order->order_id;

        return new self(
            sprintf(
                'Order %s cannot be edited: a payment of its total is under ' .
                    'way. Wait for it, or abandon it first.',
                $reference !== '' ? $reference : '#' . ($order->id ?? '?')
            )
        );
    }
}
