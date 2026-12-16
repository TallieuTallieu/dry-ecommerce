<?php

declare(strict_types=1);

namespace Tnt\Ecommerce\Order;

use Tnt\Ecommerce\Model\Order;
use Tnt\Ecommerce\Payment\PaymentOutcome;
use Tnt\Ecommerce\Payment\PaymentRedirect;

/**
 * What placing an order came to: the order, what pay() answered, and where
 * the visitor goes next — what {@see \Tnt\Ecommerce\Cart\Cart::place()}
 * redirects to, handed back by
 * {@see \Tnt\Ecommerce\Cart\Cart::placeWithoutRedirect()} instead. See
 * docs/orders.md#placing-without-a-redirect.
 */
final class Placement
{
    /**
     * @param Order $order
     * @param PaymentOutcome $outcome
     */
    public function __construct(
        public readonly Order $order,
        public readonly PaymentOutcome $outcome
    ) {}

    /**
     * The provider's checkout, or null when the payment settled or was
     * refused and the project sends the visitor on.
     *
     * @return string|null
     */
    public function redirectUrl(): ?string
    {
        return $this->outcome instanceof PaymentRedirect
            ? $this->outcome->checkoutUrl
            : null;
    }
}
