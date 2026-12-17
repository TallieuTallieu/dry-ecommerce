<?php

declare(strict_types=1);

namespace Tnt\Ecommerce\Admin;

use dry\orm\search\LikeSearcher;
use Tnt\Ecommerce\Model\PaymentEntry;

/**
 * The ledger's search box: the payment id, the order's row id and public
 * reference, and a reference on any of the payment's entries — the row is
 * the payment's first entry, which seldom carries one.
 *
 * @internal Built by {@see LedgerManager}.
 */
final class PaymentSearcher extends LikeSearcher
{
    public function __construct()
    {
        parent::__construct(['payment_id', 'order', ['order', 'order_id']]);
    }

    /**
     * @param \dry\orm\Manager $manager
     * @param string $query
     * @return array<int, mixed> SQL condition followed by bound parameter values.
     */
    public function get_sql_test($manager, $query): array
    {
        $params = parent::get_sql_test($manager, $query);
        $test = array_shift($params);
        assert(is_string($test));

        $table = PaymentEntry::TABLE;

        return [
            $test .
            ' OR EXISTS (SELECT 1 FROM `' .
            $table .
            '` AS `entry` WHERE `entry`.`provider` = `' .
            $table .
            '`.`provider` AND `entry`.`payment_id` = `' .
            $table .
            '`.`payment_id` AND `entry`.`reference` LIKE ?)',
            ...$params,
            '%' . $query . '%',
        ];
    }
}
