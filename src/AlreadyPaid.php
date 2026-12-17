<?php

declare(strict_types=1);

namespace Tnt\Ecommerce;

use LogicException;
use Tnt\Ecommerce\Model\Order;

/**
 * Placing an order whose money already arrived is refused: re-placement
 * re-freezes the same row from the cart, and that would rewrite what was
 * paid for; a paid order is edited instead. Paying it again is refused too
 * ({@see toRestart()}). See docs/orders.md.
 */
final class AlreadyPaid extends LogicException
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
                'Order %s cannot be placed again: its payment status is ' .
                    "'%s'. Re-placement re-freezes the order from the cart, " .
                    'and money has already arrived for what it froze last ' .
                    'time. A paid order is edited, not re-placed: see ' .
                    'docs/orders.md#editing-a-placed-order.',
                $reference !== '' ? $reference : '#' . ($order->id ?? '?'),
                $order->getPaymentStatus()->value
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
                "Order %s cannot be paid again: its payment status is '%s'. " .
                    'Money has already arrived for it.',
                $reference !== '' ? $reference : '#' . ($order->id ?? '?'),
                $order->getPaymentStatus()->value
            )
        );
    }
}
