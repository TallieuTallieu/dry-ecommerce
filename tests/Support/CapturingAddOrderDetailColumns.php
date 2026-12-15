<?php

declare(strict_types=1);

namespace Tests\Support;

use Tnt\Ecommerce\Revisions\AddOrderDetailColumns;

/**
 * The real revision, stopped just short of the database.
 *
 * @see CapturesRevisionStatements
 */
final class CapturingAddOrderDetailColumns extends AddOrderDetailColumns
{
    use CapturesRevisionStatements;
}
