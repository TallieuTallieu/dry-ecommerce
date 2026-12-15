<?php

declare(strict_types=1);

/*
 * sc-12708: a shop's orders list filters on the payment position with the
 * repository's own SQL, so a filter and withPaymentPosition() never
 * disagree. Its option counts group by a CASE that reads each row's
 * position, in PaymentPosition::of()'s order: the inherited counts group by
 * a `payment_position` column no table has.
 */

use dry\orm\Manager;
use Tnt\Dbi\QueryBuilder;
use Tnt\Ecommerce\Admin\PaymentPositionFilter;
use Tnt\Ecommerce\Model\Order;
use Tnt\Ecommerce\Payment\PaymentPosition;
use Tnt\Ecommerce\Repository\OrderRepository;

/**
 * The SQL and bindings a placed() order query builds with the given
 * positions, through withPaymentPosition().
 *
 * @return array{0: string, 1: array<int, mixed>}
 */
function repositoryPositionQuery(PaymentPosition ...$positions): array
{
    $repository = OrderRepository::create()->placed();
    $repository->withPaymentPosition(...$positions);

    $builder = (new ReflectionMethod(
        Tnt\Dbi\Repository::class,
        'createQueryBuilder'
    ))->invoke($repository);
    assert($builder instanceof QueryBuilder);

    $builder->selectAll();
    $builder->build();

    return [$builder->getQuery(), $builder->getParameters()];
}

it('is an enum filter of every position, titled Payment', function (): void {
    $filter = new PaymentPositionFilter();

    expect($filter->id)->toBe('payment_position');
    expect($filter->title)->toBe('Payment');
    expect($filter->multiple)->toBeTrue();
    expect($filter->default_checked)->toBe([]);
    expect($filter->values)->toBe(PaymentPosition::options());
});

it('takes a title, a single choice, defaults and a subset', function (): void {
    $filter = new PaymentPositionFilter([
        'title' => 'Money',
        'multiple' => false,
        'default_checked' => ['balance_due'],
        'positions' => [PaymentPosition::Open, PaymentPosition::BalanceDue],
    ]);

    expect($filter->title)->toBe('Money');
    expect($filter->multiple)->toBeFalse();
    expect($filter->default_checked)->toBe(['balance_due']);
    expect(array_column($filter->values, 0))->toBe(['open', 'balance_due']);

    // A position left out of the subset filters nothing.
    expect(
        $filter->get_sql_test(new Manager(Order::class), ['refunded'])
    )->toBe(['TRUE']);
});

it('filters nothing when nothing is selected', function (mixed $values): void {
    expect(
        (new PaymentPositionFilter())->get_sql_test(
            new Manager(Order::class),
            $values
        )
    )->toBe(['TRUE']);
})->with([
    'null' => [null],
    'empty' => [[]],
    'unknown' => [['owing']],
]);

it('tests one position as a bracketed term', function (): void {
    expect(
        (new PaymentPositionFilter())->get_sql_test(new Manager(Order::class), [
            'balance_due',
        ])
    )->toBe([
        '((`ecommerce_order`.`state` != ?' .
        ' AND `ecommerce_order`.`payment_status` = ?' .
        ' AND `ecommerce_order`.`balance` > ?))',
        'canceled',
        'paid',
        0,
    ]);
});

it('takes a single choice as a bare value', function (): void {
    expect(
        (new PaymentPositionFilter(['multiple' => false]))->get_sql_test(
            new Manager(Order::class),
            'canceled'
        )
    )->toBe(['((`ecommerce_order`.`state` = ?))', 'canceled']);
});

it('tests what withPaymentPosition() lists, position by position', function (
    PaymentPosition ...$positions
): void {
    $test = (new PaymentPositionFilter())->get_sql_test(
        new Manager(Order::class),
        array_map(
            static fn(PaymentPosition $position): string => $position->value,
            $positions
        )
    );
    $sql = array_shift($test);
    assert(is_string($sql));

    [$query, $parameters] = repositoryPositionQuery(...$positions);

    // dry-dbi spaces its group's brackets; the terms inside are the same.
    expect($query)->toContain(' ( ' . substr($sql, 1, -1) . ' ) ');
    expect($parameters)->toBe(['draft', ...$test]);
})->with([
    ...array_map(
        static fn(PaymentPosition $position): array => [$position],
        array_combine(
            array_map(
                static fn(
                    PaymentPosition $position
                ): string => $position->value,
                PaymentPosition::cases()
            ),
            PaymentPosition::cases()
        )
    ),
    'still to pay' => [PaymentPosition::Open, PaymentPosition::BalanceDue],
    'every one' => PaymentPosition::cases(),
]);

it('counts the options by the position each row reads as', function (): void {
    // Every position once, Canceled first as PaymentPosition::of() decides;
    // the live ones exclude each other, so their order after it is free.
    $filter = new class extends PaymentPositionFilter {
        public string $sql = '';

        /** @var array<int, mixed> */
        public array $parameters = [];

        protected function select(
            Manager $manager,
            string $sql,
            array $parameters
        ): iterable {
            $this->sql = $sql;
            $this->parameters = $parameters;

            return [
                ['value' => 'paid', 'rows' => '3'],
                ['value' => 'canceled', 'rows' => '1'],
            ];
        }
    };

    $counts = $filter->get_option_counts(
        new Manager(Order::class),
        'FROM `ecommerce_order`',
        ['`ecommerce_order`.`state` != ?'],
        ['draft']
    );

    expect($counts)->toBe(['paid' => 3, 'canceled' => 1]);

    $t = '`ecommerce_order`.';
    expect($filter->sql)->toBe(
        'SELECT CASE' .
            " WHEN {$t}`state` = ? THEN ?" .
            " WHEN ({$t}`payment_status` IS NULL OR {$t}`payment_status`" .
            ' NOT IN (?, ?, ?, ?, ?, ?)) THEN ?' .
            " WHEN {$t}`payment_status` = ? AND COALESCE({$t}`balance`, 0) = ? THEN ?" .
            " WHEN {$t}`payment_status` = ? AND {$t}`balance` > ? THEN ?" .
            " WHEN {$t}`payment_status` = ? AND {$t}`balance` < ? THEN ?" .
            " WHEN {$t}`payment_status` = ? THEN ?" .
            " WHEN {$t}`payment_status` = ? THEN ?" .
            " WHEN {$t}`payment_status` IN (?, ?, ?) THEN ?" .
            ' END AS `value`, COUNT(*) AS `rows`' .
            ' FROM `ecommerce_order`' .
            " WHERE ({$t}`state` != ?)" .
            ' GROUP BY `value`'
    );
    expect($filter->parameters)->toBe([
        'canceled',
        'canceled',
        ...['paid', 'failed', 'canceled', 'expired', 'refunded'],
        ...['partially_refunded', 'open'],
        ...['paid', 0, 'paid'],
        ...['paid', 0, 'balance_due'],
        ...['paid', 0, 'to_give_back'],
        ...['refunded', 'refunded'],
        ...['partially_refunded', 'partially_refunded'],
        ...['failed', 'canceled', 'expired', 'not_paid'],
        'draft',
    ]);
});
