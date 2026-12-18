<?php

declare(strict_types=1);

namespace Tnt\Ecommerce\Revisions;

use Oak\Contracts\Migration\RevisionInterface;
use Tnt\Dbi\TableBuilder;

/**
 * `ecommerce_payment_entry.coupon`: the voucher a `voucher` entry took from
 * or gave back to. NULL on every other entry. See docs/payment.md#vouchers.
 */
class AddCouponToPaymentEntry extends DatabaseRevision implements
    RevisionInterface
{
    /**
     * @return void
     */
    public function up(): void
    {
        $this->queryBuilder
            ->table('ecommerce_payment_entry')
            ->alter(function (TableBuilder $table) {
                $table->addColumn('coupon', 'int')->length(11)->null();
                $table->addForeignKey('coupon', 'ecommerce_coupon', 'id');

                // A voucher's entries in ledger order. Leads with `coupon`,
                // so it stands in for the foreign key's index.
                $table->addIndex(['coupon', 'id']);
            });

        $this->execute();
    }

    /**
     * Raw, as the builder's dropForeignKey() also drops an index named after
     * the key, and the index here has its own name.
     *
     * @return void
     */
    public function down(): void
    {
        $this->run(
            'ALTER TABLE `ecommerce_payment_entry`' .
                ' DROP FOREIGN KEY `fk_ecommerce_payment_entry_coupon_ecommerce_coupon_id`,' .
                ' DROP INDEX `idx_coupon_id`,' .
                ' DROP COLUMN `coupon`'
        );
    }

    public function describeUp(): string
    {
        return 'Column coupon added to ecommerce_payment_entry';
    }

    public function describeDown(): string
    {
        return 'Column coupon dropped from ecommerce_payment_entry';
    }
}
