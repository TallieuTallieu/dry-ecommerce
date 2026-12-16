<?php

namespace Tnt\Ecommerce\Revisions;

use dry\db\Connection;
use Tnt\Dbi\QueryBuilder;

/**
 * Class DatabaseRevision
 * @package Tnt\Ecommerce
 */
abstract class DatabaseRevision
{
    /**
     * @var QueryBuilder $queryBuilder
     */
    protected $queryBuilder;

    /**
     * DatabaseRevision constructor.
     * @param QueryBuilder $queryBuilder
     */
    public function __construct(QueryBuilder $queryBuilder)
    {
        $this->queryBuilder = $queryBuilder;
    }

    /**
     * @return void
     */
    protected function execute(): void
    {
        $this->queryBuilder->build();
        Connection::get()->query($this->queryBuilder->getQuery());
    }

    /**
     * One raw statement — the builder speaks DDL and SELECT, not UPDATE. A
     * seam like {@see execute()}, for the same reason: a test double keeps
     * the statement instead of running it.
     *
     * @param string $sql
     * @return void
     */
    protected function run(string $sql): void
    {
        Connection::get()->query($sql);
    }

    /**
     * Whether the table already has the column — for a revision adding a
     * column a shop may have made itself. A seam like {@see execute()}.
     *
     * @param string $table
     * @param string $column
     * @return bool
     */
    protected function hasColumn(string $table, string $column): bool
    {
        $count = Connection::get()->query_field(
            'SELECT COUNT(*) FROM information_schema.COLUMNS' .
                ' WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
            $table,
            $column
        );

        return is_numeric($count) && (int) $count > 0;
    }
}
