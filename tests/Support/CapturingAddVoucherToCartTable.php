<?php

declare(strict_types=1);

namespace Tests\Support;

use Tnt\Ecommerce\Revisions\AddVoucherToCartTable;

/**
 * The real revision, stopped just short of the database.
 *
 * @see CapturesRevisionStatements
 */
final class CapturingAddVoucherToCartTable extends AddVoucherToCartTable
{
    use CapturesRevisionStatements;
}
