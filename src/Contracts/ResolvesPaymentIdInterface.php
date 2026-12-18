<?php

declare(strict_types=1);

namespace Tnt\Ecommerce\Contracts;

/**
 * A {@see PaymentGatewayInterface} whose provider can post the webhook an id
 * that no attempt is filed under, such as the payment a payment link made,
 * where the attempt carries the link's id. Optional; {@see
 * \Tnt\Ecommerce\Payment\PaymentWebhook} asks the bound gateway only when
 * the ledger knows nothing of the posted id. See
 * docs/payment.md#attemptof-translate-a-posted-id-optionally.
 */
interface ResolvesPaymentIdInterface
{
    /**
     * The id the order's attempt is filed under for a payment id the
     * provider posted. The posted id unchanged when it is no alias, and when
     * the provider says it does not know it: the webhook then records it as
     * an unknown payment. Throw when the provider cannot be asked, so the
     * webhook fails and the provider retries.
     *
     * @param string $paymentId The id the provider posted.
     * @return string
     */
    public function resolvePaymentId(string $paymentId): string;
}
