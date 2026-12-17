<?php

declare(strict_types=1);

namespace Tnt\Ecommerce\Revisions;

use Oak\Contracts\Migration\RevisionInterface;
use Tnt\Dbi\TableBuilder;

/**
 * `ecommerce_cart.voucher`: the voucher's code row, a slot of its own beside
 * `discount` — a voucher pays, it takes nothing off. See
 * docs/discounts.md#vouchers.
 */
class AddVoucherToCartTable extends DatabaseRevision implements
    RevisionInterface
{
    /**
     * @return void
     */
    public function up(): void
    {
        $this->queryBuilder
            ->table('ecommerce_cart')
            ->alter(function (TableBuilder $table) {
                $table->addColumn('voucher', 'int')->length(11)->null();

                // SET NULL: deleting a code empties the slot, never the cart.
                $table->addForeignKey(
                    'voucher',
                    'ecommerce_discount_code',
                    'id',
                    'SET NULL'
                );
            });

        $this->execute();
    }

    /**
     * @return void
     */
    public function down(): void
    {
        $this->queryBuilder
            ->table('ecommerce_cart')
            ->alter(function (TableBuilder $table) {
                $table->dropForeignKey('voucher', 'ecommerce_discount_code');
                $table->dropColumn('voucher');
            });

        $this->execute();
    }

    public function describeUp(): string
    {
        return 'Column voucher added to ecommerce_cart';
    }

    public function describeDown(): string
    {
        return 'Column voucher dropped from ecommerce_cart';
    }
}
