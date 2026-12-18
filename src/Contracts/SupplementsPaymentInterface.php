<?php

declare(strict_types=1);

namespace Tnt\Ecommerce\Contracts;

use Tnt\Ecommerce\Payment\PaymentOutcome;

/**
 * A {@see PaymentInterface} that can start a supplement: a payment for the
 * balance due, beside the order's first payment. Optional; {@see
 * \Tnt\Ecommerce\Payment\PaymentLedger::startSupplement()} refuses a gateway
 * without it and never falls back to pay(), which charges what the order
 * still owes against its total. See docs/payment.md#paying-the-balance-due.
 */
interface SupplementsPaymentInterface
{
    /**
     * Start a payment of $cents for the order, and answer what happened, as
     * {@see PaymentInterface::pay()} does: a redirect, settled on the spot,
     * or refused. A new payment at the provider, under an id of its own,
     * that the webhook can look up as any other. Never writes the order and
     * never redirects.
     *
     * @param OrderInterface $order
     * @param int $cents The balance due, above 0.
     * @return PaymentOutcome
     */
    public function supplement(
        OrderInterface $order,
        int $cents
    ): PaymentOutcome;
}
