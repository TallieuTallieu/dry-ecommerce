<?php

declare(strict_types=1);

namespace Tests\Support;

use dry\orm\special\Boolean;
use Tnt\Ecommerce\Model\Customer;
use Tnt\Ecommerce\Model\Order;

/**
 * A project's order with a column of its own. It redeclares
 * `$special_fields` the way a project would: its own key, a relation copied
 * from the package naming the package's customer, and none of the package's
 * later relations.
 */
final class ProjectOrder extends Order
{
    /**
     * @var array<string, string>
     */
    public static $special_fields = [
        'is_test' => Boolean::class,
        'customer' => Customer::class,
    ];
}
