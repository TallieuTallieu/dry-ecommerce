<?php

declare(strict_types=1);

namespace Tnt\Ecommerce\Admin\Prototype;

use dry\db\Connection;
use dry\orm\group\ColumnGrouping;
use dry\orm\Manager;
use dry\orm\Model;
use Tnt\Ecommerce\Model\PaymentEntry;
use Tnt\Ecommerce\Money;

/** PROTOTYPE — B's day headings, each with the day's money per method. */
final class DayGrouping extends ColumnGrouping
{
    public function __construct()
    {
        parent::__construct('created');
    }

    private static function day(): string
    {
        return "FROM_UNIXTIME(" . PaymentEntry::sqlify_field('created') . ", '%Y-%m-%d')";
    }

    public function group_order_by(Manager $manager): string
    {
        return self::day() . ' DESC';
    }

    public function group_key(Model $row): string
    {
        return $row instanceof PaymentEntry ? date('Y-m-d', $row->created) : '';
    }

    public function groups(Manager $manager, string $from, array $where, array $parameters, array $keys): array
    {
        $keys = array_values(array_unique(array_filter($keys)));
        if ($keys === []) {
            return [];
        }
        $kind = PaymentEntry::sqlify_field('kind');
        $amount = PaymentEntry::sqlify_field('amount');
        $method = "COALESCE(NULLIF(" . PaymentEntry::sqlify_field('method') . ", ''), " . PaymentEntry::sqlify_field('provider') . ")";
        $where[] = self::day() . ' IN (' . implode(', ', array_fill(0, count($keys), '?')) . ')';

        $sums = [];
        foreach (
            Connection::get()->select_query(
                'SELECT ' . self::day() . ', ' . $method . ", SUM(CASE WHEN $kind IN ('refunded','chargeback') THEN -$amount ELSE $amount END), COUNT(*) " .
                    $from . ' WHERE (' . implode(') AND (', $where) . ') GROUP BY 1, 2 ORDER BY 3 DESC',
                ...$parameters,
                ...$keys,
            )
            as $row
        ) {
            $row = array_values($row);
            $sums[(string) $row[0]][(string) $row[1]] = [(int) $row[2], (int) $row[3]];
        }

        $groups = [];
        foreach ($keys as $key) {
            $methods = $sums[$key] ?? [];
            $total = array_sum(array_column($methods, 0));
            $count = array_sum(array_column($methods, 1));
            $parts = [];
            foreach ($methods as $name => [$sum, $n]) {
                $parts[] = $name . ' ' . Money::format($sum) . " ($n)";
            }
            $groups[$key] = [
                'label' => date('l j F Y', (int) strtotime($key)),
                'badge' => $key === date('Y-m-d') ? 'Today' : null,
                'summary' => 'In ' . Money::format($total) . ' · ' . $count . ' movements   —   ' . implode(' · ', $parts),
            ];
        }

        return $groups;
    }

    public function group_note(): string
    {
        return 'Grouped by day · money movements only';
    }
}
