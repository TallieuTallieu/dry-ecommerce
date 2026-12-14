<?php

declare(strict_types=1);

namespace Tnt\Ecommerce\Repository;

use Tnt\Dbi\Contracts\CriteriaInterface;
use Tnt\Dbi\QueryBuilder;
use Tnt\Dbi\Raw;
use Tnt\Ecommerce\Payment\PaymentPosition;
use Tnt\Ecommerce\Payment\PaymentStatus;

/**
 * Orders in any of the given payment positions, as one bracketed OR group.
 * dry-dbi's groups do not nest, so a position that pairs the status with the
 * balance is one raw term: `status = 'paid' AND balance > 0` binds tighter
 * than the ORs around it. Mirrors {@see PaymentPosition::of()}: a paid order
 * whose balance is NULL counts as Paid, and a status the enum does not know
 * (NULL, a legacy '') counts as Open, as `Order::getPaymentStatus()` reads it.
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

        $queryBuilder->whereGroup(function (QueryBuilder $queryBuilder) use (
            $status,
            $balance
        ): void {
            foreach ($this->positions as $position) {
                [$field, $operator, $value] = self::term(
                    $position,
                    $status,
                    $balance
                );

                $queryBuilder->where($field, $operator, $value, 'OR');
            }
        }, 'AND');
    }

    /**
     * One position as a `field operator value` condition.
     *
     * @param PaymentPosition $position
     * @param string $status The qualified status column
     * @param string $balance The qualified balance column
     * @return array{0: Raw, 1: string, 2: Raw|string|int}
     */
    private static function term(
        PaymentPosition $position,
        string $status,
        string $balance
    ): array {
        $paid = PaymentStatus::Paid->value;

        return match ($position) {
            PaymentPosition::Open => [
                new Raw($status . ' IS NULL OR ' . $status),
                'NOT IN',
                self::list(
                    array_values(
                        array_filter(
                            PaymentStatus::cases(),
                            static fn(PaymentStatus $case): bool => $case !==
                                PaymentStatus::Pending
                        )
                    )
                ),
            ],
            PaymentPosition::Paid => [
                new Raw($status . ' = ? AND COALESCE(' . $balance . ', 0)', [
                    $paid,
                ]),
                '=',
                0,
            ],
            PaymentPosition::BalanceDue => [
                new Raw($status . ' = ? AND ' . $balance, [$paid]),
                '>',
                0,
            ],
            PaymentPosition::ToGiveBack => [
                new Raw($status . ' = ? AND ' . $balance, [$paid]),
                '<',
                0,
            ],
            PaymentPosition::Refunded => [
                new Raw($status),
                '=',
                PaymentStatus::Refunded->value,
            ],
            PaymentPosition::PartiallyRefunded => [
                new Raw($status),
                '=',
                PaymentStatus::PartiallyRefunded->value,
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
        };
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
