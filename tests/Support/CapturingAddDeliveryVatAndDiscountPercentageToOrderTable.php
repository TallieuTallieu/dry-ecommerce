<?php

declare(strict_types=1);

namespace Tests\Support;

use Tnt\Ecommerce\Revisions\AddDeliveryVatAndDiscountPercentageToOrderTable;

/**
 * The real revision, stopped just short of the database.
 *
 * @see CapturesRevisionStatements
 */
final class CapturingAddDeliveryVatAndDiscountPercentageToOrderTable extends
    AddDeliveryVatAndDiscountPercentageToOrderTable
{
    use CapturesRevisionStatements;
}
