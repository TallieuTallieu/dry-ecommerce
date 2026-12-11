<?php

declare(strict_types=1);

namespace Tnt\Ecommerce\Revisions;

use Oak\Contracts\Migration\RevisionInterface;
use Tnt\Dbi\TableBuilder;

/**
 * `ecommerce_order.balance`: the frozen total less the money kept, in signed
 * cents — above zero still owed, below zero to give back. Written by
 * {@see \Tnt\Ecommerce\Payment\PaymentLedger} so a list of orders still owing
 * is an indexed filter instead of a ledger sum per row. Existing rows are
 * filled from their entries. See docs/payment.md#the-balance.
 */
class AddBalanceToOrderTable extends DatabaseRevision implements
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
                $table->addColumn('balance', 'bigint')->length(20)->null();

                // OrderRepository::owing()/toGiveBack(). Leads with
                // `balance`: almost every order holds 0, so the range is
                // what selects; `state` behind it lets placed() filter
                // inside the index.
                $table->addIndex(['balance', 'state']);
            });

        $this->execute();

        // The signs spelled out here rather than read from EntryKind or
        // Order: a revision is pinned history, and must fill the column the
        // same way however the code reads the entries later. A NULL total
        // (a draft) counts as 0, like Order::getTotal().
        $this->run(
            'UPDATE `ecommerce_order` o' .
                ' LEFT JOIN (' .
                'SELECT `order`, SUM(CASE `kind`' .
                " WHEN 'captured' THEN `amount`" .
                " WHEN 'refunded' THEN -`amount`" .
                " WHEN 'refund_reversed' THEN `amount`" .
                " WHEN 'chargeback' THEN -`amount`" .
                " WHEN 'chargeback_reversed' THEN `amount`" .
                " WHEN 'credited' THEN -`amount`" .
                ' ELSE 0 END) AS `net`' .
                ' FROM `ecommerce_payment_entry`' .
                ' WHERE `order` IS NOT NULL' .
                ' GROUP BY `order`' .
                ') e ON e.`order` = o.`id`' .
                ' SET o.`balance` = COALESCE(o.`total`, 0) - COALESCE(e.`net`, 0)'
        );
    }

    /**
     * @return void
     */
    public function down(): void
    {
        $this->queryBuilder
            ->table('ecommerce_order')
            ->alter(function (TableBuilder $table) {
                $table->dropIndex(['balance', 'state']);
                $table->dropColumn('balance');
            });

        $this->execute();
    }

    public function describeUp(): string
    {
        return 'Column balance added to ecommerce_order, indexed, filled from the ledger';
    }

    public function describeDown(): string
    {
        return 'Column balance dropped from ecommerce_order';
    }
}
