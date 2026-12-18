<?php

declare(strict_types=1);

namespace Tests\Support;

use Tnt\Ecommerce\Revisions\CreateOrderLogTable;

/**
 * The real `ecommerce_order_log` revision, stopped just short of the
 * database.
 */
final class CapturingCreateOrderLogTable extends CreateOrderLogTable
{
    use CapturesRevisionStatements;
}
