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
 * existing row — no backfill. See docs/orders.md.
 */
class AddOrderDetailColumns extends DatabaseRevision implements
    RevisionInterface
{
    /**
     * @return void
     */
    public function up(): void
    {
        $this->queryBuilder
            ->table('ecommerce_order')
            ->alter(function (TableBuilder $table) {
                $table->addColumn('remark', 'text')->null();
                $table->addColumn('telephone', 'varchar')->length(255)->null();
                $table->addColumn('channel', 'varchar')->length(64)->null();
                $table->addColumn('fulfilled_at', 'int')->null();
            });

        $this->execute();
    }

    /**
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
