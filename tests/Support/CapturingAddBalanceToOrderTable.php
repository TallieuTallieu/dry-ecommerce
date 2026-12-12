<?php

declare(strict_types=1);

namespace Tests\Support;

use Tnt\Ecommerce\Revisions\AddBalanceToOrderTable;

/**
 * The real balance revision, stopped just short of the database: the ALTER
 * through `execute()` and the fill UPDATE through `run()`, both kept in the
 * order they would run.
 */
final class CapturingAddBalanceToOrderTable extends AddBalanceToOrderTable
{
    use CapturesRevisionStatements;
}
