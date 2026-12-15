<?php

declare(strict_types=1);

namespace Tnt\Ecommerce\Revisions;

use Oak\Contracts\Migration\RevisionInterface;
use Tnt\Dbi\TableBuilder;

/**
 * `balance` is always a number: NOT NULL, 0 for a row that has not been
 * placed. {@see \Tnt\Ecommerce\Model\Order::getBalance()} reads the column
 * alone, and placement writes it. The schema only: a row still holding NULL
 * must be filled before this runs — MySQL refuses it in strict mode. Sits at
 * the end of the migrator list on purpose: revisions are appended, never
 * inserted. See docs/payment.md#the-balance.
 */
class MakeOrderBalanceNotNull extends DatabaseRevision implements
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
                $table
                    ->changeColumn('balance')
                    ->type('bigint')
                    ->length(20)
                    ->default(0);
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
                $table
                    ->changeColumn('balance')
                    ->type('bigint')
                    ->length(20)
                    ->null();
            });

        $this->execute();
    }

    public function describeUp(): string
    {
        return 'Column balance on ecommerce_order made NOT NULL DEFAULT 0';
    }

    public function describeDown(): string
    {
        return 'Column balance on ecommerce_order made nullable again';
    }
}
