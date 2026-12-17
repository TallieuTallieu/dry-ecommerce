<?php

declare(strict_types=1);

namespace Tnt\Ecommerce;

use LogicException;
use Tnt\Ecommerce\Model\Order;

/**
 * Editing a placed order is refused while its money cannot be counted again:
 * a payment of the old total is under way ({@see paymentUnderWay()}), or the
 * order was placed before its figures were frozen and they are needed
 * ({@see withoutFigures()}). See docs/orders.md#editing-a-placed-order.
 */
final class NotRetotalable extends LogicException
{
    private function __construct(string $message)
    {
        parent::__construct($message);
    }

    /**
     * @param Order $order The order that was refused.
     * @return self
     */
    public static function paymentUnderWay(Order $order): self
    {
        return new self(
            sprintf(
                'Order %s cannot be edited: a payment of its total is under ' .
                    'way. Wait for it, or abandon it first.',
                self::reference($order)
            )
        );
    }

    /**
     * @param Order $order The order that was refused.
     * @return self
     */
    public static function withoutFigures(Order $order): self
    {
        return new self(
            sprintf(
                'Order %s cannot be retotaled: it was placed before its ' .
                    "lines' shares of the reduction and its delivery rate " .
                    'were frozen. Run `php oak ' .
                    'ecommerce:fill-order-line-figures` first.',
                self::reference($order)
            )
        );
    }

    /**
     * @param Order $order
     * @return string
     */
    private static function reference(Order $order): string
    {
        $reference = (string) $order->order_id;

        return $reference !== '' ? $reference : '#' . ($order->id ?? '?');
    }
}
