<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * {@see \Tnt\Ecommerce\Cart\DatabaseCartStorage::claimOrderId()}'s two SQL
 * seams over a {@see CartTable}: the compare-and-set the UPDATE does, and the
 * read back. Used by a storage holding its table in `$table`.
 */
trait ClaimsInCartTable
{
    /**
     * @param int $cartId
     * @param int $orderId
     * @param int|null $expected
     * @return void
     */
    protected function claimRow(int $cartId, int $orderId, ?int $expected): void
    {
        $row = $this->table->rows[$cartId] ?? null;

        if ($row === null || $row->deleted !== null) {
            return;
        }

        if ($row->order === $expected) {
            $row->order = $orderId;
            $row->updated = $this->now();
        }
    }

    /**
     * @param int $cartId
     * @return int|null
     */
    protected function orderOfRow(int $cartId): ?int
    {
        $row = $this->table->rows[$cartId] ?? null;

        return $row === null || $row->deleted !== null ? null : $row->order;
    }
}
