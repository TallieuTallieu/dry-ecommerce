<?php

declare(strict_types=1);

namespace Tnt\Ecommerce;

use LogicException;
use Tnt\Ecommerce\Model\Order;

/**
 * Putting a voucher's take back on its voucher is refused
 * ({@see \Tnt\Ecommerce\Payment\PaymentLedger::creditVoucher()}): only a
 * canceled order's, only a take that stands whole, and only while the order
 * kept at least as much. A part of it, or a new code, is a credit. Giving
 * money back as a new voucher is refused too
 * ({@see \Tnt\Ecommerce\Payment\PaymentLedger::creditAsCoupon()}): only
 * above 0 cents, and never more than the order has to give back. See
 * docs/payment.md#credits.
 */
final class NotCreditable extends LogicException
{
    private function __construct(string $message)
    {
        parent::__construct($message);
    }

    /**
     * @param Order $order The order that is not canceled.
     * @return self
     */
    public static function notCanceled(Order $order): self
    {
        return new self(
            sprintf(
                "Order %s's voucher cannot be credited back: the order is " .
                    'not canceled. Cancel it first.',
                self::name($order)
            )
        );
    }

    /**
     * @param Order $order
     * @param string $reference The reference no take stands under.
     * @return self
     */
    public static function noTake(Order $order, string $reference): self
    {
        return new self(
            sprintf(
                "Order %s has no voucher's take '%s' to credit back: none was " .
                    'taken under it, or it was given back.',
                self::name($order),
                $reference
            )
        );
    }

    /**
     * @param Order $order
     * @param int $amount The take, in cents.
     * @return self
     */
    public static function notKept(Order $order, int $amount): self
    {
        return new self(
            sprintf(
                'Order %s kept %d cents, less than the %d cents its ' .
                    "voucher's take would credit back. Credit what it kept " .
                    'as a code instead.',
                self::name($order),
                $order->getNet(),
                $amount
            )
        );
    }

    /**
     * @param Order $order
     * @param int $cents What was asked for: 0 or less.
     * @return self
     */
    public static function notAnAmount(Order $order, int $cents): self
    {
        return new self(
            sprintf(
                'Order %s cannot be credited %d cents as a voucher: a ' .
                    'voucher is worth above 0 cents.',
                self::name($order),
                $cents
            )
        );
    }

    /**
     * @param Order $order An order with no money to give back.
     * @return self
     */
    public static function nothingToGiveBack(Order $order): self
    {
        return new self(
            sprintf(
                'Order %s cannot be credited as a voucher: it has nothing ' .
                    'to give back.',
                self::name($order)
            )
        );
    }

    /**
     * @param Order $order
     * @param int $cents What was asked for.
     * @param int $toGiveBack What the order has to give back, above 0.
     * @return self
     */
    public static function moreThanToGiveBack(
        Order $order,
        int $cents,
        int $toGiveBack
    ): self {
        return new self(
            sprintf(
                'Order %s cannot be credited %d cents as a voucher: only %d ' .
                    'cents are to give back.',
                self::name($order),
                $cents,
                $toGiveBack
            )
        );
    }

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
