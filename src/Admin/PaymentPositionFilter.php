<?php

declare(strict_types=1);

namespace Tnt\Ecommerce\Admin;

use dry\db\Connection;
use dry\orm\filter\EnumFilter;
use dry\orm\Manager;
use Tnt\Ecommerce\Payment\PaymentPosition;
use Tnt\Ecommerce\Repository\PaymentPositionCriteria;

/**
 * An orders list's **Payment** filter: the order's payment position, as
 * {@see \Tnt\Ecommerce\Repository\OrderRepository::withPaymentPosition()}
 * reads it — the SQL is the same. The package has no Orders screen, so a shop
 * adds it to its own. See docs/admin.md#the-payment-position-filter.
 *
 * ```php
 * $this->index->add_filter(new PaymentPositionFilter([
 *     'default_checked' => [PaymentPosition::BalanceDue->value],
 * ]));
 * ```
 */
class PaymentPositionFilter extends EnumFilter
{
    /** @var list<PaymentPosition> */
    private array $positions;

    /**
     * @param array{title?: string, multiple?: bool, default_checked?: list<string>, positions?: list<PaymentPosition>} $kwargs
     *        `default_checked` holds position values; `positions` narrows
     *        the options, every position by default.
     */
    public function __construct(array $kwargs = [])
    {
        $this->positions = $kwargs['positions'] ?? PaymentPosition::cases();

        parent::__construct(
            'payment_position',
            array_values(
                array_filter(
                    PaymentPosition::options(),
                    fn(array $option): bool => in_array(
                        PaymentPosition::from($option[0]),
                        $this->positions,
                        true
                    )
                )
            ),
            [
                'title' => $kwargs['title'] ?? 'Payment',
                'multiple' => $kwargs['multiple'] ?? true,
                'default_checked' => $kwargs['default_checked'] ?? [],
            ]
        );
    }

    /**
     * The selected positions as one bracketed OR group; `TRUE` for none.
     *
     * @param Manager $manager
     * @param mixed $values Selected position values: a list, or one value
     * @return array<int, mixed> SQL condition followed by bound parameter values.
     */
    public function get_sql_test(Manager $manager, $values)
    {
        $selected = (array) $values;
        $positions = array_values(
            array_filter(
                $this->positions,
                static fn(PaymentPosition $position): bool => in_array(
                    $position->value,
                    $selected,
                    true
                )
            )
        );

        if ($positions === []) {
            return ['TRUE'];
        }

        $sql = PaymentPositionCriteria::sql($positions, self::table($manager));

        return [$sql->getValue(), ...$sql->getBindings()];
    }

    /**
     * How many orders each position lists, one `GROUP BY` over the position
     * each row reads as. The parent groups by the field, and there is no
     * `payment_position` column.
     *
     * @param Manager $manager
     * @param string $from
     * @param array<int, string> $where
     * @param array<int, mixed> $parameters
     * @return array<array-key, int>
     */
    public function get_option_counts(
        Manager $manager,
        string $from,
        array $where,
        array $parameters
    ): array {
        $case = PaymentPositionCriteria::caseSql(self::table($manager));

        $sql =
            'SELECT ' .
            $case->getValue() .
            ' AS `value`, COUNT(*) AS `rows` ' .
            $from;

        if ($where) {
            $sql .= ' WHERE (' . implode(') AND (', $where) . ')';
        }

        $sql .= ' GROUP BY `value`';

        $counts = [];

        foreach (
            $this->select($manager, $sql, [
                ...$case->getBindings(),
                ...$parameters,
            ])
            as $row
        ) {
            [$value, $rows] = self::read_count_row($row);
            $counts[is_string($value) ? $value : ''] = $rows;
        }

        return $counts;
    }

    /**
     * Run a count query on the manager's connection. A test seam like
     * {@see \Tnt\Ecommerce\Payment\PaymentLedger::writeBalance()}.
     *
     * @param Manager $manager
     * @param string $sql
     * @param array<int, mixed> $parameters
     * @return iterable<array<array-key, mixed>>
     */
    protected function select(
        Manager $manager,
        string $sql,
        array $parameters
    ): iterable {
        /** @var iterable<array<array-key, mixed>> $rows dry types its rows as models */
        $rows = Connection::get(
            self::model($manager)::CONNECTION
        )->select_query($sql, ...$parameters);

        return $rows;
    }

    /**
     * The manager's table, as dry qualifies its fields.
     *
     * @param Manager $manager
     * @return string
     */
    private static function table(Manager $manager): string
    {
        return self::model($manager)::get_table();
    }

    /**
     * @param Manager $manager
     * @return class-string<\dry\orm\Model>
     */
    private static function model(Manager $manager): string
    {
        $model = $manager->model;
        assert($model !== null);

        return $model;
    }
}
