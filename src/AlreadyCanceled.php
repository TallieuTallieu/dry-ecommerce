<?php

declare(strict_types=1);

namespace Tnt\Ecommerce;

use LogicException;
use Tnt\Ecommerce\Model\Order;

/**
 * Placing an order the shop canceled is refused, paid or not: the shop ended
 * it, and a new basket is a new order. Not {@see AlreadyPaid}: a caller that
 * catches that one to show a paid order's confirmation must not show it for
 * a canceled one. Paying it again is refused too ({@see toRestart()}),
 * editing it ({@see toEdit()}), and a supplement ({@see toSupplement()}).
 * See
 * docs/orders.md#canceling-an-order.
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

    /**
     * @param Order $order The order {@see
     *                     \Tnt\Ecommerce\Payment\PaymentLedger::restart()}
     *                     refused.
     * @return self
     */
    public static function toRestart(Order $order): self
    {
        $reference = (string) $order->order_id;

        return new self(
            sprintf(
                'Order %s cannot be paid again: the shop canceled it, so it ' .
                    'owes nothing.',
                $reference !== '' ? $reference : '#' . ($order->id ?? '?')
            )
        );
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
                'Order %s cannot be edited: the shop canceled it. It keeps ' .
                    'its lines and total as a statement of what was ordered.',
                $reference !== '' ? $reference : '#' . ($order->id ?? '?')
            )
        );
    }

    /**
     * @param Order $order The order {@see
     *                     \Tnt\Ecommerce\Payment\PaymentLedger::startSupplement()}
     *                     refused.
     * @return self
     */
    public static function toSupplement(Order $order): self
    {
        $reference = (string) $order->order_id;

        return new self(
            sprintf(
                'Order %s cannot take a supplement: the shop canceled it, ' .
                    'so it owes nothing.',
                $reference !== '' ? $reference : '#' . ($order->id ?? '?')
            )
        );
    }
}
