<?php

declare(strict_types=1);

namespace Tests\Support;

use dry\orm\special\Boolean;
use Tnt\Ecommerce\Model\Customer;

/**
 * A project's customer that redeclares `$special_fields` with only a key of
 * its own.
 */
final class ProjectCustomer extends Customer
{
    /**
     * @var array<string, string>
     */
    public static $special_fields = [
        'vip' => Boolean::class,
    ];
}
