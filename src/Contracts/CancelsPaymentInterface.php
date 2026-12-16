<?php

declare(strict_types=1);

namespace Tnt\Ecommerce\Contracts;

use Tnt\Ecommerce\Payment\PaymentReport;

/**
 * A {@see PaymentInterface} that can withdraw a payment at its provider, so
 * it takes no money after. Optional; {@see
 * \Tnt\Ecommerce\Payment\PaymentLedger::abandon()} asks the bound gateway.
 * See docs/payment.md#abandoning-an-attempt.
 */
interface CancelsPaymentInterface
{
    /**
     * Withdraw the payment, and say what the provider reports of it after,
     * as {@see PaymentGatewayInterface::reportOf()} would: canceled, or paid
     * or ended when it got there first. Null when the provider says nothing
     * of it; the ledger then records the attempt ended on its own.
     *
     * @param string $paymentId
     * @return PaymentReport|null
     */
    public function cancel(string $paymentId): ?PaymentReport;
}
