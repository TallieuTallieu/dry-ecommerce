<?php

declare(strict_types=1);

namespace Tests\Support;

use Tnt\Ecommerce\Revisions\MakeOrderBalanceNotNull;

/**
 * The real balance NOT NULL revision, stopped just short of the database.
 */
final class CapturingMakeOrderBalanceNotNull extends MakeOrderBalanceNotNull
{
    use CapturesRevisionStatements;
}
