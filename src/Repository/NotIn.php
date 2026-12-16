<?php

declare(strict_types=1);

namespace Tnt\Ecommerce\Repository;

use Tnt\Dbi\Contracts\CriteriaInterface;
use Tnt\Dbi\QueryBuilder;
use Tnt\Dbi\Raw;

/**
 * A column holding none of the given values: dry-dbi's `In`, negated. A NULL
 * column matches none of them either, as SQL reads `NOT IN`.
 *
 * @internal
 */
final class NotIn implements CriteriaInterface
{
    /**
     * @param string $column
     * @param non-empty-list<string|int> $values
     */
    public function __construct(
        private string $column,
        private array $values
    ) {}

    /**
     * @param QueryBuilder $queryBuilder
     */
    public function apply(QueryBuilder $queryBuilder): void
    {
        $queryBuilder->where(
            $this->column,
            'NOT IN',
            new Raw(
                '(' .
                    implode(', ', array_fill(0, count($this->values), '?')) .
                    ')',
                $this->values
            )
        );
    }
}
