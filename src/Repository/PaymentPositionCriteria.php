<?php

declare(strict_types=1);

namespace Tnt\Ecommerce\Repository;

use Tnt\Dbi\Contracts\CriteriaInterface;
use Tnt\Dbi\QueryBuilder;
use Tnt\Dbi\Raw;
use Tnt\Ecommerce\Order\OrderState;
use Tnt\Ecommerce\Payment\PaymentPosition;
use Tnt\Ecommerce\Payment\PaymentStatus;

/**
 * Orders in any of the given payment positions, as one bracketed OR group.
 * dry-dbi's groups do not nest, so a position that pairs the status with the
 * balance is one raw term, in brackets of its own:
 * `(status = 'paid' AND balance > 0)` reads the same whatever an edit puts
 * beside it. The brackets wrap the column and the value rather than the whole
 * condition, so MySQL still sees a plain comparison on the balance index.
 * Mirrors {@see PaymentPosition::of()}: a canceled order is Canceled and in
 * no other position, and a status the enum does not know (NULL, a legacy '')
 * counts as Open, as `Order::getPaymentStatus()` reads it.
 *
 * {@see terms()} gives the same terms to {@see PaymentPosition::sqlTest()},
 * and {@see sql()} and {@see caseSql()} to
 * {@see \Tnt\Ecommerce\Admin\PaymentPositionFilter}, so a stats scope, a
 * list filter and the repository never disagree.
 *
 * @internal Built by {@see OrderRepository::withPaymentPosition()}.
 */
final class PaymentPositionCriteria implements CriteriaInterface
{
    /** @var list<PaymentPosition> */
    private array $positions;

    /**
     * @param list<PaymentPosition> $positions
     */
    public function __construct(array $positions)
    {
        $this->positions = $positions;
    }

    /**
     * @param QueryBuilder $queryBuilder
     */
    public function apply(QueryBuilder $queryBuilder): void
    {
        $terms = self::terms(
            $this->positions,
            '`' . $queryBuilder->getTable() . '`.'
        );

        $queryBuilder->whereGroup(function (QueryBuilder $queryBuilder) use (
            $terms
        ): void {
            foreach ($terms as [$field, $operator, $value]) {
                $queryBuilder->where($field, $operator, $value, 'OR');
            }
        }, 'AND');
    }

    /**
     * Each position once, as a bracketed `field operator value` term, to be
     * OR'd together.
     *
     * @param list<PaymentPosition> $positions
     * @param string $table The table's qualifier, `` `ecommerce_order`. `` or ''
     * @return list<array{0: Raw, 1: string, 2: Raw}>
     */
    public static function terms(array $positions, string $table): array
    {
        $terms = [];

        foreach (array_unique($positions, SORT_REGULAR) as $position) {
            $terms[] = self::bracketed($position, $table);
        }

        return $terms;
    }

    /**
     * The positions as one bracketed OR group on the given table, the terms
     * {@see apply()} writes: what a dry list filter tests
     * ({@see \Tnt\Ecommerce\Admin\PaymentPositionFilter}).
     *
     * @param non-empty-list<PaymentPosition> $positions
     * @param string $table The unquoted table name
     * @return Raw
     */
    public static function sql(array $positions, string $table): Raw
    {
        $terms = [];
        $bindings = [];

        foreach (
            self::terms($positions, '`' . $table . '`.')
            as [$field, $operator, $value]
        ) {
            $terms[] =
                $field->getValue() . ' ' . $operator . ' ' . $value->getValue();
            array_push(
                $bindings,
                ...$field->getBindings(),
                ...$value->getBindings()
            );
        }

        return new Raw('(' . implode(' OR ', $terms) . ')', $bindings);
    }

    /**
     * A `CASE WHEN … END` that reads each row's position value, in the order
     * {@see PaymentPosition::of()} decides: Canceled first, then the status
     * and the balance. Every row lands on one; what a dry filter groups its
     * option counts by.
     *
     * @param string $table The unquoted table name
     * @return Raw
     */
    public static function caseSql(string $table): Raw
    {
        [$status, $balance, $state] = self::columns('`' . $table . '`.');
        $sql = 'CASE';
        $bindings = [];

        foreach (
            [
                PaymentPosition::Canceled,
                ...array_filter(
                    PaymentPosition::cases(),
                    static fn(PaymentPosition $position): bool => $position !==
                        PaymentPosition::Canceled
                ),
            ]
            as $position
        ) {
            [$field, $operator, $value] = self::term(
                $position,
                $status,
                $balance,
                $state
            );

            $sql .=
                ' WHEN ' .
                $field->getValue() .
                ' ' .
                $operator .
                ' ' .
                $value->getValue() .
                ' THEN ?';
            array_push(
                $bindings,
                ...$field->getBindings(),
                ...$value->getBindings()
            );
            $bindings[] = $position->value;
        }

        return new Raw($sql . ' END', $bindings);
    }

    /**
     * One position as {@see apply()} writes it: in brackets of its own, and
     * for every position but Canceled after the live-order test.
     *
     * @param PaymentPosition $position
     * @param string $table The table's qualifier, `` `ecommerce_order`. `` or ''
     * @return array{0: Raw, 1: string, 2: Raw}
     */
    private static function bracketed(
        PaymentPosition $position,
        string $table
    ): array {
        [$status, $balance, $state] = self::columns($table);
        [$field, $operator, $value] = self::term(
            $position,
            $status,
            $balance,
            $state
        );

        // Every position but Canceled reads a live order only.
        if ($position !== PaymentPosition::Canceled) {
            $field = new Raw($state . ' != ? AND ' . $field->getValue(), [
                OrderState::Canceled->value,
                ...$field->getBindings(),
            ]);
        }

        return [
            new Raw('(' . $field->getValue(), $field->getBindings()),
            $operator,
            new Raw($value->getValue() . ')', $value->getBindings()),
        ];
    }

    /**
     * The status, balance and state columns, qualified with the table.
     *
     * @param string $table The table's qualifier, `` `ecommerce_order`. `` or ''
     * @return array{0: string, 1: string, 2: string}
     */
    private static function columns(string $table): array
    {
        return [
            $table . '`payment_status`',
            $table . '`balance`',
            $table . '`state`',
        ];
    }

    /**
     * One position as a `field operator value` condition, unbracketed;
     * {@see bracketed()} adds the brackets, and the live-order test before it.
     *
     * @param PaymentPosition $position
     * @param string $status The qualified status column
     * @param string $balance The qualified balance column
     * @param string $state The qualified state column
     * @return array{0: Raw, 1: string, 2: Raw}
     */
    private static function term(
        PaymentPosition $position,
        string $status,
        string $balance,
        string $state
    ): array {
        $paid = PaymentStatus::Paid->value;

        return match ($position) {
            // Brackets of its own: the live-order test bracketed() ANDs in front
            // would otherwise bind to the IS NULL alone.
            PaymentPosition::Open => [
                new Raw('(' . $status . ' IS NULL OR ' . $status),
                'NOT IN',
                self::closed(
                    self::list(
                        array_values(
                            array_filter(
                                PaymentStatus::cases(),
                                static fn(
                                    PaymentStatus $case
                                ): bool => $case !== PaymentStatus::Pending
                            )
                        )
                    )
                ),
            ],
            PaymentPosition::Paid => [
                new Raw($status . ' = ? AND ' . $balance, [$paid]),
                '=',
                self::value(0),
            ],
            PaymentPosition::BalanceDue => [
                new Raw($status . ' = ? AND ' . $balance, [$paid]),
                '>',
                self::value(0),
            ],
            PaymentPosition::ToGiveBack => [
                new Raw($status . ' = ? AND ' . $balance, [$paid]),
                '<',
                self::value(0),
            ],
            PaymentPosition::Refunded => [
                new Raw($status),
                '=',
                self::value(PaymentStatus::Refunded->value),
            ],
            PaymentPosition::PartiallyRefunded => [
                new Raw($status),
                '=',
                self::value(PaymentStatus::PartiallyRefunded->value),
            ],
            PaymentPosition::NotPaid => [
                new Raw($status),
                'IN',
                self::list([
                    PaymentStatus::Failed,
                    PaymentStatus::Canceled,
                    PaymentStatus::Expired,
                ]),
            ],
            PaymentPosition::Canceled => [
                new Raw($state),
                '=',
                self::value(OrderState::Canceled->value),
            ],
        };
    }

    /**
     * A value with the bracket its field opened closed after it.
     *
     * @param Raw $value
     * @return Raw
     */
    private static function closed(Raw $value): Raw
    {
        return new Raw($value->getValue() . ')', $value->getBindings());
    }

    /**
     * One bound value.
     *
     * @param string|int $value
     * @return Raw
     */
    private static function value(string|int $value): Raw
    {
        return new Raw('?', [$value]);
    }

    /**
     * `(?, ?, …)` bound to the statuses' values.
     *
     * @param list<PaymentStatus> $statuses
     * @return Raw
     */
    private static function list(array $statuses): Raw
    {
        return new Raw(
            '(' . implode(', ', array_fill(0, count($statuses), '?')) . ')',
            array_map(
                static fn(PaymentStatus $status): string => $status->value,
                $statuses
            )
        );
    }
}
