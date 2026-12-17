<?php

declare(strict_types=1);

namespace Tests\Support;

use Tnt\Ecommerce\Revisions\AddCouponToPaymentEntry;

/**
 * The real revision, stopped just short of the database.
 *
 * @see CapturesRevisionStatements
 */
final class CapturingAddCouponToPaymentEntry extends AddCouponToPaymentEntry
{
    use CapturesRevisionStatements;
}
