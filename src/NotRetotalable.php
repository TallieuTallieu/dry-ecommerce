<?php

declare(strict_types=1);

namespace Tnt\Ecommerce;

use LogicException;
use Tnt\Ecommerce\Model\Order;

/**
 * Counting an edited order's money again is refused where it would not be
 * exact: the order was placed before its figures were frozen and they are
 * needed ({@see withoutFigures()}), or a line was placed before its rate was
 * kept and may have been taxed ({@see withoutRate()}). See
 * docs/orders.md#when-an-edit-is-refused.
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
     * @param Order $order The order that was refused.
     * @return self
     */
    public static function withoutRate(Order $order): self
    {
        return new self(
            sprintf(
                'Order %s cannot be retotaled: a line whose product may ' .
                    'carry tax was placed before line VAT rates were kept, ' .
                    'so its tax cannot be counted again.',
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
