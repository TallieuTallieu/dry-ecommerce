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
 * no other position, a paid order whose balance is NULL counts as Paid, and a
 * status the enum does not know (NULL, a legacy '') counts as Open, as
 * `Order::getPaymentStatus()` reads it.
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
        $this->positions = array_values(array_unique($positions, SORT_REGULAR));
    }

    /**
     * @param QueryBuilder $queryBuilder
     */
    public function apply(QueryBuilder $queryBuilder): void
    {
        $table = '`' . $queryBuilder->getTable() . '`.';
        $status = $table . '`payment_status`';
        $balance = $table . '`balance`';
        $state = $table . '`state`';

        $queryBuilder->whereGroup(function (QueryBuilder $queryBuilder) use (
            $status,
            $balance,
            $state
        ): void {
            foreach ($this->positions as $position) {
                [$field, $operator, $value] = self::term(
                    $position,
                    $status,
                    $balance,
                    $state
                );

                // Every position but Canceled reads a live order only.
                if ($position !== PaymentPosition::Canceled) {
                    $field = new Raw(
                        $state . ' != ? AND ' . $field->getValue(),
                        [OrderState::Canceled->value, ...$field->getBindings()]
                    );
                }

                $queryBuilder->where(
                    new Raw('(' . $field->getValue(), $field->getBindings()),
                    $operator,
                    new Raw($value->getValue() . ')', $value->getBindings()),
                    'OR'
                );
            }
        }, 'AND');
    }

    /**
     * One position as a `field operator value` condition, unbracketed;
     * {@see apply()} adds the brackets, and the live-order test before it.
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
            // Brackets of its own: the live-order test apply() ANDs in front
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
                new Raw($status . ' = ? AND COALESCE(' . $balance . ', 0)', [
                    $paid,
                ]),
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
