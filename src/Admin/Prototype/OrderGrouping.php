<?php

declare(strict_types=1);

namespace Tnt\Ecommerce\Admin\Prototype;

use dry\orm\group\ColumnGrouping;
use dry\orm\Manager;
use dry\orm\Model;
use Tnt\Ecommerce\Model\Order;
use Tnt\Ecommerce\Model\PaymentEntry;
use Tnt\Ecommerce\Money;

/** PROTOTYPE — C's order headings: total, position, balance. */
final class OrderGrouping extends ColumnGrouping
{
    public function __construct()
    {
        parent::__construct('order');
    }

    public function group_order_by(Manager $manager): string
    {
        $order = PaymentEntry::sqlify_field('order');

        return '(SELECT MAX(`g`.`id`) FROM `ecommerce_payment_entry` AS `g` WHERE `g`.`order` = ' . $order . ') DESC, ' . $order . ' DESC';
    }

    public function group_key(Model $row): string
    {
        return (string) ($row[$row::get_table() . '.order'] ?? '');
    }

    public function groups(Manager $manager, string $from, array $where, array $parameters, array $keys): array
    {
        $groups = [];
        foreach (array_unique($keys) as $key) {
            $order = $key === '' ? null : Order::load((int) $key);
            if (!$order instanceof Order) {
                $groups[$key] = ['label' => 'No order', 'badge' => null, 'summary' => ''];
                continue;
            }
            $attempts = [];
            foreach ($order->getPaymentEntries() as $e) {
                $attempts[$e->payment_id] = true;
            }
            $groups[$key] = [
                'label' => ($order->order_id ?: $order->id) . '  ·  total ' . Money::format($order->getTotal()),
                'badge' => $order->getPaymentPosition()->label(),
                'summary' => 'balance ' . Money::format($order->getBalance()) . ' · ' . count($attempts) . ' attempt' . (count($attempts) === 1 ? '' : 's'),
            ];
        }

        return $groups;
    }

    public function group_note(): string
    {
        return 'Grouped by order';
    }
}
