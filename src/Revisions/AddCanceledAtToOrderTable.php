<?php

declare(strict_types=1);

namespace Tnt\Ecommerce\Revisions;

use Oak\Contracts\Migration\RevisionInterface;
use Tnt\Dbi\TableBuilder;

/**
 * `ecommerce_order.canceled_at`: when the shop canceled the order (unix
 * time), written by {@see \Tnt\Ecommerce\Payment\PaymentLedger::cancel()} in
 * the same write as the state. NULL on every existing row, canceled ones
 * included — no backfill. See docs/orders.md#canceling-an-order.
 */
class AddCanceledAtToOrderTable extends DatabaseRevision implements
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
                $table->addColumn('canceled_at', 'int')->null();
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
                $table->dropColumn('canceled_at');
            });

        $this->execute();
    }

    public function describeUp(): string
    {
        return 'Column canceled_at added to ecommerce_order';
    }

    public function describeDown(): string
    {
        return 'Column canceled_at dropped from ecommerce_order';
    }
}
