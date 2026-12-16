<?php

declare(strict_types=1);

namespace Tests\Support;

use Tnt\Ecommerce\Model\Order;

/**
 * An order that keeps the UPDATEs `saveColumns()` builds instead of running
 * them, and counts its inserts.
 */
final class ColumnWritingOrder extends Order
{
    /**
     * Each UPDATE as `[sql, params]`, in order.
     *
     * @var list<array{0: string, 1: list<mixed>}>
     */
    public array $writes = [];

    /**
     * How many times `save()` was called.
     */
    public int $inserts = 0;

    /**
     * @return void
     */
    public function save()
    {
        $this->inserts++;
        $this->id = 9;
    }

    /**
     * @param string $sql
     * @param list<mixed> $params
     * @return void
     */
    protected function writeColumns(string $sql, array $params): void
    {
        $this->writes[] = [$sql, $params];
    }
}
