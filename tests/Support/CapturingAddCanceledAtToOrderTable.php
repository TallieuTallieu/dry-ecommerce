<?php

declare(strict_types=1);

namespace Tests\Support;

use Tnt\Ecommerce\Revisions\AddCanceledAtToOrderTable;

/**
 * The real revision, stopped just short of the database.
 *
 * @see CapturesRevisionStatements
 */
final class CapturingAddCanceledAtToOrderTable extends AddCanceledAtToOrderTable
{
    use CapturesRevisionStatements;
}
