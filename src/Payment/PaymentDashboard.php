<?php

declare(strict_types=1);

namespace Tnt\Ecommerce\Payment;

use Closure;

/**
 * Where a provider's own dashboard shows a payment. Empty until a project or a
 * gateway package registers its provider: the package knows no provider by
 * name. The admin's ledger links a payment's first entry here. See
 * docs/admin.md#a-link-to-the-providers-dashboard.
 */
final class PaymentDashboard
{
    /**
     * @var array<string, Closure(string): string>
     */
    private static array $links = [];

    /**
     * Static only, like {@see \Tnt\Ecommerce\Money}.
     */
    private function __construct() {}

    /**
     * Link a provider's payments to its dashboard, replacing any link it had.
     *
     * @param string $provider As {@see \Tnt\Ecommerce\Contracts\PaymentInterface::provider()} names it.
     * @param callable(string): string $link The URL, given a payment id.
     * @return void
     */
    public static function register(string $provider, callable $link): void
    {
        self::$links[$provider] = $link(...);
    }

    /**
     * Unlink a provider again.
     *
     * @param string $provider
     * @return void
     */
    public static function forget(string $provider): void
    {
        unset(self::$links[$provider]);
    }

    /**
     * The dashboard URL of a payment, or null for a provider nobody
     * registered, an empty payment id, or a link that answered nothing.
     *
     * @param string $provider
     * @param string $paymentId
     * @return string|null
     */
    public static function url(string $provider, string $paymentId): ?string
    {
        $link = self::$links[$provider] ?? null;

        if ($link === null || $paymentId === '') {
            return null;
        }

        $url = $link($paymentId);

        return $url === '' ? null : $url;
    }
}
