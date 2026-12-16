<?php

declare(strict_types=1);

namespace Tnt\Ecommerce\Revisions;

use Oak\Contracts\Migration\RevisionInterface;
use Tnt\Dbi\TableBuilder;

/**
 * A new order row is a draft unless it says otherwise: `state` defaults to
 * `draft`, as an empty state reads ({@see \Tnt\Ecommerce\Model\Order::getState()}).
 * The schema only: a row that holds '' keeps it, and reads as a draft. Sits
 * at the end of the migrator list on purpose: revisions are appended, never
 * inserted. See docs/orders.md.
 */
class MakeOrderStateDefaultDraft extends DatabaseRevision implements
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
                    ->changeColumn('state')
                    ->type('varchar')
                    ->length(255)
                    ->default('draft');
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
                    ->changeColumn('state')
                    ->type('varchar')
                    ->length(255)
                    ->default('');
            });

        $this->execute();
    }

    public function describeUp(): string
    {
        return 'Column state on ecommerce_order defaults to draft';
    }

    public function describeDown(): string
    {
        return "Column state on ecommerce_order defaults to '' again";
    }
}
