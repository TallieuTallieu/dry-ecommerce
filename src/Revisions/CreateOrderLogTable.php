<?php

declare(strict_types=1);

namespace Tnt\Ecommerce\Revisions;

use Oak\Contracts\Migration\RevisionInterface;
use Tnt\Dbi\TableBuilder;

/**
 * The order log: one append-only line per thing that happened to an order.
 * Created whether or not `ecommerce.order_log` is on, so a shop's own lines
 * have a table and turning the package's lines on needs no migration.
 * Hardcoded on purpose — see docs/installation.md. See docs/order-log.md.
 */
class CreateOrderLogTable extends DatabaseRevision implements RevisionInterface
{
    /**
     * @return void
     */
    public function up(): void
    {
        $this->queryBuilder
            ->table('ecommerce_order_log')
            ->create(function (TableBuilder $table) {
                $table->addColumn('id', 'int')->length(11)->primaryKey();
                $table->addColumn('created', 'int')->length(11);
                $table->addColumn('order', 'int')->length(11);

                // The package's kinds, or a shop's own.
                $table->addColumn('kind', 'varchar')->length(64);

                // Cents, like every money column in this package.
                $table->addColumn('amount', 'bigint')->length(20)->null();

                // The ledger entry a money line is about.
                $table->addColumn('entry', 'int')->length(11)->null();

                // A shop's own line, in its own words.
                $table->addColumn('text', 'text')->null();

                $table->addColumn('reason', 'text')->null();
                $table->addColumn('by', 'varchar')->length(255)->null();

                // JSON: what a line keeps beyond the columns, a balance's
                // before say.
                $table->addColumn('data', 'text')->null();

                // An order's log goes with the order.
                $table->addForeignKey(
                    'order',
                    'ecommerce_order',
                    'id',
                    'CASCADE'
                );
                $table->addForeignKey('entry', 'ecommerce_payment_entry', 'id');

                // OrderLog::of() in log order. Leads with `order`, so it
                // stands in for the foreign key's index.
                $table->addIndex(['order', 'id']);
            });

        $this->execute();
    }

    /**
     * @return void
     */
    public function down(): void
    {
        $this->queryBuilder->table('ecommerce_order_log')->drop();
        $this->execute();
    }

    public function describeUp(): string
    {
        return 'Table ecommerce_order_log created';
    }

    public function describeDown(): string
    {
        return 'Table ecommerce_order_log dropped';
    }
}
