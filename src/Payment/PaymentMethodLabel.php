<?php

declare(strict_types=1);

namespace Tnt\Ecommerce\Payment;

use Closure;

/**
 * How a provider's payment method reads to a person. Without a registration
 * it reads as stored — the provider's own code, and a card's brand after
 * ` · `; a project or a gateway package registers its own words per
 * provider. See docs/payment.md#how-it-was-paid.
 */
final class PaymentMethodLabel
{
    /**
     * @var array<string, Closure(string, ?string): string>
     */
    private static array $labels = [];

    /**
     * Static only, like {@see PaymentDashboard}.
     */
    private function __construct() {}

    /**
     * Put a provider's methods into words, replacing any it had.
     *
     * @param string $provider As {@see \Tnt\Ecommerce\Contracts\PaymentInterface::provider()} names it.
     * @param callable(string, ?string): string $label The whole text, card brand included, given the method and the card's brand.
     * @return void
     */
    public static function register(string $provider, callable $label): void
    {
        self::$labels[$provider] = $label(...);
    }

    /**
     * Back to the stored words for a provider.
     *
     * @param string $provider
     * @return void
     */
    public static function forget(string $provider): void
    {
        unset(self::$labels[$provider]);
    }

    /**
     * The method in words: the provider's registration, else the code as
     * stored, `pointofsale · Mastercard`.
     *
     * @param string $provider
     * @param string $method
     * @param string|null $card
     * @return string
     */
    public static function for(
        string $provider,
        string $method,
        ?string $card
    ): string {
        $label = self::$labels[$provider] ?? null;

        if ($label !== null) {
            return $label($method, $card);
        }

        return $card === null || $card === ''
            ? $method
            : $method . ' · ' . $card;
    }
}
