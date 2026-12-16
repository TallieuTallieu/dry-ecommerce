<?php

declare(strict_types=1);

namespace Tnt\Ecommerce\Order;

/**
 * Where an order stands in its own lifecycle — draft, placed, or placed and
 * then canceled. This is not the payment's state
 * ({@see \Tnt\Ecommerce\Payment\PaymentStatus}): "fixed" is placed *and*
 * paid, as a query, never a case of its own. See docs/orders.md.
 */
enum OrderState: string
{
    /**
     * Being filled in progressively; no lines, no reference, no events yet.
     * An empty column reads as a draft too. Invisible to
     * {@see \Tnt\Ecommerce\Repository\OrderRepository::placed()}.
     */
    case Draft = 'draft';

    /**
     * Frozen from the cart: lines copied, money frozen, `Created` dispatched.
     * A word this package does not know — a project's own — reads as placed.
     */
    case Placed = 'placed';

    /**
     * Placed, then canceled by the shop
     * ({@see \Tnt\Ecommerce\Payment\PaymentLedger::cancel()}). It owes
     * nothing: its balance is only the money it kept, to give back. Still
     * returned by {@see \Tnt\Ecommerce\Repository\OrderRepository::placed()},
     * never re-placeable.
     */
    case Canceled = 'canceled';

    /**
     * Placed or canceled — every order that is not a draft — as a WHERE test,
     * `[sql, ...params]` like dry's `sql_test`: what an
     * {@see OrderStats} scope takes, or any query of the shop's own. A
     * word the package does not know reads as placed, an empty column as a
     * draft, as {@see \Tnt\Ecommerce\Model\Order::getState()} reads them.
     *
     * @param string|null $table The order table's name or alias, to qualify
     *                           the column with
     * @return array<int, string|int>
     */
    public static function placedSqlTest(?string $table = null): array
    {
        return [
            ($table === null ? '' : '`' . $table . '`.') .
            '`state` NOT IN (?, ?)',
            '',
            self::Draft->value,
        ];
    }
}
