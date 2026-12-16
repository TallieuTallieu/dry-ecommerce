<?php

namespace Tnt\Ecommerce\Facade;

use Oak\Facade;
use Tnt\Ecommerce\Payment\PaymentLedger;

/**
 * Static access to the payment ledger; {@see Shop::ledger()} hands it out.
 *
 * @extends Facade<PaymentLedger>
 */
class Ledger extends Facade
{
    /**
     * The container's ledger itself — oak keeps a facade's container to
     * itself, so this is the way out to the instance.
     *
     * @return PaymentLedger
     */
    public static function instance(): PaymentLedger
    {
        return static::getInstance();
    }

    /**
     * @return class-string<PaymentLedger>
     */
    protected static function getContract(): string
    {
        return PaymentLedger::class;
    }
}
