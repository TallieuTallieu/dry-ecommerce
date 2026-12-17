<?php

declare(strict_types=1);

namespace Tnt\Ecommerce\Admin;

use Closure;
use Tnt\Ecommerce\Model\Order;

/**
 * Where the shop's own admin shows an order. Empty until a project registers
 * it: the package has no Orders screen. The ledger links a payment's order
 * here. See docs/admin.md#a-link-to-the-order.
 */
final class OrderPage
{
    /**
     * @var (Closure(Order): string)|null
     */
    private static ?Closure $link = null;

    /**
     * Static only, like {@see \Tnt\Ecommerce\Payment\PaymentDashboard}.
     */
    private function __construct() {}

    /**
     * Link the ledger's orders to the shop's order page, replacing any link
     * registered before.
     *
     * @param callable(Order): string $link The URL, given an order.
     * @return void
     */
    public static function register(callable $link): void
    {
        self::$link = $link(...);
    }

    /**
     * Unlink the orders again.
     *
     * @return void
     */
    public static function forget(): void
    {
        self::$link = null;
    }

    /**
     * The order's page, or null while nobody registered one or the link
     * answered nothing.
     *
     * @param Order $order
     * @return string|null
     */
    public static function url(Order $order): ?string
    {
        if (self::$link === null) {
            return null;
        }

        $url = (self::$link)($order);

        return $url === '' ? null : $url;
    }
}
