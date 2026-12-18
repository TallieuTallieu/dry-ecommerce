<?php

declare(strict_types=1);

namespace Tnt\Ecommerce;

use LogicException;
use Tnt\Ecommerce\Model\Order;

/**
 * Starting a supplement is refused unless the order is paid and its total
 * rose since, its payment position balance due
 * ({@see \Tnt\Ecommerce\Payment\PaymentLedger::startSupplement()}): an order
 * nobody paid for is paid again ({@see notPaidFor()}), a partially refunded
 * one's balance does not say what is due ({@see partiallyRefunded()}), and
 * one paid in full owes nothing ({@see nothingDue()}). See
 * docs/payment.md#paying-the-balance-due.
 */
final class NoBalanceDue extends LogicException
{
    private function __construct(string $message)
    {
        parent::__construct($message);
    }

    /**
     * @param Order $order An order nobody paid for.
     * @return self
     */
    public static function notPaidFor(Order $order): self
    {
        return new self(
            sprintf(
                'Order %s cannot take a supplement: nobody paid for it yet. ' .
                    'Pay it again with restart() instead.',
                self::name($order)
            )
        );
    }

    /**
     * @param Order $order
     * @return self
     */
    public static function partiallyRefunded(Order $order): self
    {
        return new self(
            sprintf(
                'Order %s cannot take a supplement: it was partially ' .
                    'refunded, so its balance does not say what is due.',
                self::name($order)
            )
        );
    }

    /**
     * @param Order $order
     * @return self
     */
    public static function nothingDue(Order $order): self
    {
        return new self(
            sprintf(
                'Order %s cannot take a supplement: nothing is due on it.',
                self::name($order)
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
