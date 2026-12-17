<?php

declare(strict_types=1);

namespace Tnt\Ecommerce\Revisions;

use Oak\Contracts\Migration\RevisionInterface;
use Tnt\Dbi\TableBuilder;

/**
 * `ecommerce_order.delivery_vat_percentage` and `.discount_percentage`,
 * frozen at placement: the rate delivery was taxed at, and the percentage
 * the shipped percentage coupon took off — NULL for a fixed coupon, a shop's
 * own, or none. Both NULL on every order placed before this revision; the
 * delivery rate until `ecommerce:fill-order-line-figures` runs. See
 * docs/orders.md#what-placing-writes.
 */
class AddDeliveryVatAndDiscountPercentageToOrderTable
    extends DatabaseRevision
    implements RevisionInterface
{
    /**
     * DECIMAL(7,4) for the delivery rate, as the line's `vat_percentage`;
     * DECIMAL(5,2) for the coupon's, which holds hundredths of a percent up
     * to 100.
     *
     * @return void
     */
    public function up(): void
    {
        $this->queryBuilder
            ->table('ecommerce_order')
            ->alter(function (TableBuilder $table) {
                $table
                    ->addColumn('delivery_vat_percentage', 'decimal')
                    ->length('7,4')
                    ->null();
                $table
                    ->addColumn('discount_percentage', 'decimal')
                    ->length('5,2')
                    ->null();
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
                $table->dropColumn('delivery_vat_percentage');
                $table->dropColumn('discount_percentage');
            });

        $this->execute();
    }

    public function describeUp(): string
    {
        return 'Columns delivery_vat_percentage and discount_percentage added to ecommerce_order';
    }

    public function describeDown(): string
    {
        return 'Columns delivery_vat_percentage and discount_percentage dropped from ecommerce_order';
    }
}
