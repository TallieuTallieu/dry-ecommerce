<?php

declare(strict_types=1);

namespace Tnt\Ecommerce;

use LogicException;
use Tnt\Ecommerce\Contracts\PaymentInterface;
use Tnt\Ecommerce\Contracts\SupplementsPaymentInterface;

/**
 * Starting a supplement through a gateway that cannot start one is refused
 * ({@see \Tnt\Ecommerce\Payment\PaymentLedger::startSupplement()}), before
 * anything is written: only a {@see SupplementsPaymentInterface} charges a
 * part of the order. pay() would charge what the order owes against its
 * whole total, so the ledger never falls back to it. See
 * docs/payment.md#paying-the-balance-due.
 */
final class NotSupplementable extends LogicException
{
    private function __construct(string $message)
    {
        parent::__construct($message);
    }

    /**
     * @param PaymentInterface $gateway The gateway that was refused.
     * @return self
     */
    public static function gateway(PaymentInterface $gateway): self
    {
        return new self(
            sprintf(
                "The gateway '%s' (%s) cannot start a supplement: it does " .
                    'not implement %s.',
                $gateway->provider(),
                $gateway::class,
                SupplementsPaymentInterface::class
            )
        );
    }
}
