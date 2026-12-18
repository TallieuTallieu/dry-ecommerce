<?php

declare(strict_types=1);

namespace Tnt\Ecommerce;

use LogicException;
use Tnt\Ecommerce\Model\Order;

/**
 * An order that was never placed refuses five things: canceling
 * ({@see order()}), paying again ({@see toRestart()}), editing
 * ({@see toEdit()}), a supplement ({@see toSupplement()}) and a credit as a
 * voucher ({@see toCredit()}). A draft is a half-filled form: it owes
 * nothing and has nothing to cancel, pay again, edit or give back. See
 * docs/orders.md#canceling-an-order.
 */
final class NotPlaced extends LogicException
{
    private function __construct(string $message)
    {
        parent::__construct($message);
    }

    /**
     * The cancel's refusal. Named before the others existed.
     *
     * @param Order $order The draft {@see
     *                     \Tnt\Ecommerce\Payment\PaymentLedger::cancel()}
     *                     refused.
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

    /**
     * @param Order $order The order {@see
     *                     \Tnt\Ecommerce\Payment\PaymentLedger::restart()}
     *                     refused.
     * @return self
     */
    public static function toRestart(Order $order): self
    {
        return new self(
            sprintf(
                'Order #%s cannot be paid again: it is a draft, never ' .
                    'placed. Place it to pay it.',
                $order->id ?? '?'
            )
        );
    }

    /**
     * @param Order $order The draft an edit refused
     *                     ({@see Order::editRefusal()}).
     * @return self
     */
    public static function toEdit(Order $order): self
    {
        return new self(
            sprintf(
                'Order #%s cannot be edited: it is a draft, never placed. ' .
                    'Its lines come from the cart when it is placed.',
                $order->id ?? '?'
            )
        );
    }

    /**
     * @param Order $order The draft {@see
     *                     \Tnt\Ecommerce\Payment\PaymentLedger::startSupplement()}
     *                     refused.
     * @return self
     */
    public static function toSupplement(Order $order): self
    {
        return new self(
            sprintf(
                'Order #%s cannot take a supplement: it is a draft, never ' .
                    'placed. Place it to pay it.',
                $order->id ?? '?'
            )
        );
    }

    /**
     * @param Order $order The draft {@see
     *                     \Tnt\Ecommerce\Payment\PaymentLedger::creditAsCoupon()}
     *                     refused.
     * @return self
     */
    public static function toCredit(Order $order): self
    {
        return new self(
            sprintf(
                'Order #%s cannot be credited: it is a draft, never placed, ' .
                    'so it has nothing to give back.',
                $order->id ?? '?'
            )
        );
    }
}
