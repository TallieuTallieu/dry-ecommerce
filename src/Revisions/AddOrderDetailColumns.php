<?php

declare(strict_types=1);

namespace Tnt\Ecommerce\Revisions;

use Oak\Contracts\Migration\RevisionInterface;
use Tnt\Dbi\TableBuilder;

/**
 * Four columns most shops keep on an order: the customer's `remark` and
 * `telephone`, the `channel` it came in through (free text) and
 * `fulfilled_at`, when it went out (unix time,
 * {@see \Tnt\Ecommerce\Model\Order::markFulfilled()}). NULL on every
 * existing row — no backfill. A column the table already has stays as it
 * is, data and all: a shop that made its own `remark`, or renamed its own
 * column to one of these names first, keeps it. See docs/orders.md.
 */
class AddOrderDetailColumns extends DatabaseRevision implements
    RevisionInterface
{
    /**
     * @return void
     */
    public function up(): void
    {
        $missing = array_filter(
            ['remark', 'telephone', 'channel', 'fulfilled_at'],
            fn(string $column): bool => !$this->hasColumn(
                'ecommerce_order',
                $column
            )
        );

        if ($missing === []) {
            return;
        }

        $this->queryBuilder
            ->table('ecommerce_order')
            ->alter(function (TableBuilder $table) use ($missing) {
                if (in_array('remark', $missing, true)) {
                    $table->addColumn('remark', 'text')->null();
                }
                if (in_array('telephone', $missing, true)) {
                    $table
                        ->addColumn('telephone', 'varchar')
                        ->length(255)
                        ->null();
                }
                if (in_array('channel', $missing, true)) {
                    $table->addColumn('channel', 'varchar')->length(64)->null();
                }
                if (in_array('fulfilled_at', $missing, true)) {
                    $table->addColumn('fulfilled_at', 'int')->null();
                }
            });

        $this->execute();
    }

    /**
     * Drops all four, also one the shop had before: down is for a
     * development database.
     *
     * @return void
     */
    public function down(): void
    {
        $this->queryBuilder
            ->table('ecommerce_order')
            ->alter(function (TableBuilder $table) {
                $table->dropColumn('remark');
                $table->dropColumn('telephone');
                $table->dropColumn('channel');
                $table->dropColumn('fulfilled_at');
            });

        $this->execute();
    }

    public function describeUp(): string
    {
        return 'Columns remark, telephone, channel and fulfilled_at added to ecommerce_order';
    }

    public function describeDown(): string
    {
        return 'Columns remark, telephone, channel and fulfilled_at dropped from ecommerce_order';
    }
}
