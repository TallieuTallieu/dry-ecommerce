<?php

declare(strict_types=1);

namespace Tests\Support;

use dry\db\FetchException;
use Tnt\Ecommerce\Model\Customer;

/**
 * A project's customer that keeps the package's {@see Customer::findByUser()},
 * read one step short of the connection: {@see CustomerRepository} reads a row
 * through its model's static `query_row()`, answered here from a property. A
 * read that reaches it was made as this class; one made as any other class
 * goes to the connection the suite has not got.
 */
final class QueriedCustomer extends Customer
{
    /**
     * What the read finds, or null for no row.
     */
    public static ?Customer $row = null;

    /**
     * Each read's statement and parameters, in order.
     *
     * @var list<array<int|string, mixed>>
     */
    public static array $queries = [];

    /**
     * How many times save() ran.
     */
    public static int $saveCalls = 0;

    /**
     * @return void
     */
    public static function reset(): void
    {
        static::$row = null;
        static::$queries = [];
        static::$saveCalls = 0;
    }

    /**
     * @param string $query
     * @param mixed ...$params
     * @return static
     */
    public static function query_row($query, ...$params)
    {
        static::$queries[] = [$query, ...$params];

        if (static::$row === null) {
            throw new FetchException('No row');
        }

        /** @var static */
        return static::$row;
    }

    /**
     * @return void
     */
    public function save()
    {
        static::$saveCalls++;
    }
}
