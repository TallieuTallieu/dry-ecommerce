<?php

declare(strict_types=1);

namespace Tests\Support;

use Tnt\Ecommerce\Revisions\AddReductionAndTitleToOrderItemTable;

/**
 * The real revision, stopped just short of the database.
 *
 * @see CapturesRevisionStatements
 */
final class CapturingAddReductionAndTitleToOrderItemTable extends
    AddReductionAndTitleToOrderItemTable
{
    use CapturesRevisionStatements;
}
