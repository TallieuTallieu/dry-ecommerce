<?php

declare(strict_types=1);

namespace Tests\Support;

use Tnt\Ecommerce\Revisions\MakeOrderStateDefaultDraft;

/**
 * The real state-default revision, stopped just short of the database.
 */
final class CapturingMakeOrderStateDefaultDraft extends
    MakeOrderStateDefaultDraft
{
    use CapturesRevisionStatements;
}
