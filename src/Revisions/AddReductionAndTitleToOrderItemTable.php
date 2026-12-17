<?php

declare(strict_types=1);

namespace Tnt\Ecommerce\Revisions;

use Oak\Contracts\Migration\RevisionInterface;
use Tnt\Dbi\TableBuilder;

/**
 * `ecommerce_order_item.reduction` and `.title`, frozen at placement: the
 * line's share of the order's reduction, in cents, and the buyable's title.
 * The shares of an order's lines add up to its `reduction` less its
 * `fulfillment_reduction`. NULL on every line placed before this revision
 * until `ecommerce:fill-order-line-figures` runs. See
 * docs/orders.md#order-lines.
 */
class AddReductionAndTitleToOrderItemTable extends DatabaseRevision implements
    RevisionInterface
{
    /**
     * @return void
     */
    public function up(): void
    {
        $this->queryBuilder
            ->table('ecommerce_order_item')
            ->alter(function (TableBuilder $table) {
                $table->addColumn('reduction', 'bigint')->length(20)->null();
                $table->addColumn('title', 'varchar')->length(255)->null();
            });

        $this->execute();
    }

    /**
     * @return void
     */
    public function down(): void
    {
        $this->queryBuilder
            ->table('ecommerce_order_item')
            ->alter(function (TableBuilder $table) {
                $table->dropColumn('reduction');
                $table->dropColumn('title');
            });

        $this->execute();
    }

    public function describeUp(): string
    {
        return 'Columns reduction and title added to ecommerce_order_item';
    }

    public function describeDown(): string
    {
        return 'Columns reduction and title dropped from ecommerce_order_item';
    }
}
