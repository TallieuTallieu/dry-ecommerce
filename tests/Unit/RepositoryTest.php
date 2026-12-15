<?php

declare(strict_types=1);

/*
 * Repositories, as far as they can be checked without a connection.
 *
 * Running a query needs a database and belongs in tests/Feature; what can be
 * pinned down here is that every repository is buildable off a booted Dry
 * application, points at the model it claims to, and composes its criteria
 * fluently — which is what the callers in src/ depend on.
 */

use Tnt\Dbi\BaseRepository;
use Tnt\Ecommerce\Model\Address;
use Tnt\Ecommerce\Model\Cart;
use Tnt\Ecommerce\Model\CartItem;
use Tnt\Ecommerce\Model\Coupon;
use Tnt\Ecommerce\Model\CouponRedemption;
use Tnt\Ecommerce\Model\Customer;
use Tnt\Ecommerce\Model\DiscountCode;
use Tnt\Ecommerce\Model\Order;
use Tnt\Ecommerce\Model\OrderItem;
use Tnt\Ecommerce\Model\PaymentEntry;
use Tnt\Ecommerce\Model\Stock;
use Tnt\Ecommerce\Model\StockItem;
use Tnt\Ecommerce\Order\OrderState;
use Tnt\Ecommerce\Payment\PaymentPosition;
use Tnt\Ecommerce\Repository\AddressRepository;
use Tnt\Ecommerce\Repository\CartItemRepository;
use Tnt\Ecommerce\Repository\CartRepository;
use Tnt\Ecommerce\Repository\CouponRedemptionRepository;
use Tnt\Ecommerce\Repository\CouponRepository;
use Tnt\Ecommerce\Repository\CustomerRepository;
use Tnt\Ecommerce\Repository\DiscountCodeRepository;
use Tnt\Ecommerce\Repository\OrderItemRepository;
use Tnt\Ecommerce\Repository\OrderRepository;
use Tnt\Ecommerce\Repository\PaymentEntryRepository;
use Tnt\Ecommerce\Repository\Repository;
use Tnt\Ecommerce\Repository\StockItemRepository;
use Tnt\Ecommerce\Repository\StockRepository;

it('builds every repository without a criteria collection', function (
    string $repository
): void {
    $instance = $repository::create();
    assert($instance instanceof Repository);

    expect($instance)->toBeInstanceOf(BaseRepository::class);
})->with([
    AddressRepository::class,
    CartRepository::class,
    CartItemRepository::class,
    CouponRepository::class,
    CouponRedemptionRepository::class,
    CustomerRepository::class,
    DiscountCodeRepository::class,
    OrderRepository::class,
    OrderItemRepository::class,
    PaymentEntryRepository::class,
    StockRepository::class,
    StockItemRepository::class,
]);

it('covers every model the cart and order paths read', function (
    string $repository,
    string $model
): void {
    $instance = $repository::create();
    assert($instance instanceof Repository);

    $value = (new ReflectionProperty($instance, 'model'))->getValue($instance);
    assert(is_string($value));

    expect($value)->toBe($model);
})->with([
    [AddressRepository::class, Address::class],
    [CartRepository::class, Cart::class],
    [CartItemRepository::class, CartItem::class],
    [CouponRepository::class, Coupon::class],
    [CouponRedemptionRepository::class, CouponRedemption::class],
    [CustomerRepository::class, Customer::class],
    [DiscountCodeRepository::class, DiscountCode::class],
    [OrderRepository::class, Order::class],
    [OrderItemRepository::class, OrderItem::class],
    [PaymentEntryRepository::class, PaymentEntry::class],
    [StockRepository::class, Stock::class],
    [StockItemRepository::class, StockItem::class],
]);

it('composes filters fluently', function (): void {
    $repository = OrderRepository::create();

    expect(
        $repository
            ->byOrderId('12-ABCDE_FGH')
            ->withPaymentStatus('paid')
            ->orderBy('created', 'DESC')
            ->amount(10)
    )->toBe($repository);
});

it('reads an account\'s order history in one query', function (): void {
    // sc-11258: forUser() joins through the account's single customer row —
    // UNIQUE on `user`, so the join cannot fan out — instead of the N-query
    // merge every project used to hand-roll. The SQL is read off the builder
    // the repository would run, one step short of the connection.
    $repository = OrderRepository::create()->forUser(7)->placed();

    $method = new ReflectionMethod(
        Tnt\Dbi\Repository::class,
        'createQueryBuilder'
    );
    $builder = $method->invoke($repository);
    assert($builder instanceof Tnt\Dbi\QueryBuilder);

    $builder->selectAll();
    $builder->build();

    expect($builder->getQuery())->toBe(
        'SELECT `ecommerce_order`.* FROM `ecommerce_order`' .
            ' INNER JOIN `ecommerce_customer`' .
            ' ON `ecommerce_customer`.`id` = `ecommerce_order`.`customer`' .
            ' WHERE `ecommerce_customer`.`user` = ?' .
            ' AND `ecommerce_order`.`state` NOT IN (?, ?)' .
            ' ORDER BY `ecommerce_order`.`created` DESC'
    );
    expect($builder->getParameters())->toBe([7, '', 'draft']);
});

it('filters orders on their balance', function (
    string $scope,
    string $operator
): void {
    // sc-12652: still owing and to give back are one indexed comparison on
    // the stored balance; whether only paid orders count is the caller's.
    // sc-12664: the balance alone, canceled orders too — a canceled order
    // never owes, and one still holding money is to give back.
    $repository = OrderRepository::create()->placed();
    $repository->{$scope}();

    $method = new ReflectionMethod(
        Tnt\Dbi\Repository::class,
        'createQueryBuilder'
    );
    $builder = $method->invoke($repository);
    assert($builder instanceof Tnt\Dbi\QueryBuilder);

    $builder->selectAll();
    $builder->build();

    expect($builder->getQuery())->toBe(
        'SELECT `ecommerce_order`.* FROM `ecommerce_order`' .
            ' WHERE `ecommerce_order`.`state` NOT IN (?, ?)' .
            ' AND `ecommerce_order`.`balance` ' .
            $operator .
            ' ?' .
            ' ORDER BY `ecommerce_order`.`created` DESC'
    );
    expect($builder->getParameters())->toBe(['', 'draft', 0]);
})->with([
    'still owing' => ['owing', '>'],
    'to give back' => ['toGiveBack', '<'],
]);

it(
    'lists canceled orders still holding money through to give back',
    function (): void {
        // sc-12664: canceledToGiveBack() is gone; the position narrows.
        $repository = OrderRepository::create()->placed()->toGiveBack();
        $repository->withPaymentPosition(PaymentPosition::Canceled);

        $method = new ReflectionMethod(
            Tnt\Dbi\Repository::class,
            'createQueryBuilder'
        );
        $builder = $method->invoke($repository);
        assert($builder instanceof Tnt\Dbi\QueryBuilder);

        $builder->selectAll();
        $builder->build();

        expect($builder->getQuery())->toContain(
            '`ecommerce_order`.`balance` < ?'
        );
        expect($builder->getQuery())->toContain(
            '`ecommerce_order`.`state` = ?'
        );
        expect($builder->getParameters())->toContain('canceled');
    }
);

/**
 * The SQL and bindings a placed() order query builds with the given
 * positions.
 *
 * @return array{0: string, 1: array<int, mixed>}
 */
function positionQuery(PaymentPosition ...$positions): array
{
    $repository = OrderRepository::create()->placed();
    $repository->withPaymentPosition(...$positions);

    $method = new ReflectionMethod(
        Tnt\Dbi\Repository::class,
        'createQueryBuilder'
    );
    $builder = $method->invoke($repository);
    assert($builder instanceof Tnt\Dbi\QueryBuilder);

    $builder->selectAll();
    $builder->build();

    return [$builder->getQuery(), $builder->getParameters()];
}

it('filters orders on one payment position', function (): void {
    // sc-12662: a paid order whose total rose since — the status and the
    // balance in a term of its own brackets, so no OR beside it can split
    // them; the balance stays a plain comparison for its index.
    [$query, $parameters] = positionQuery(PaymentPosition::BalanceDue);

    expect($query)->toBe(
        'SELECT `ecommerce_order`.* FROM `ecommerce_order`' .
            ' WHERE `ecommerce_order`.`state` NOT IN (?, ?)' .
            ' AND  ( (`ecommerce_order`.`state` != ?' .
            ' AND `ecommerce_order`.`payment_status` = ?' .
            ' AND `ecommerce_order`.`balance` > ?) ) ' .
            ' ORDER BY `ecommerce_order`.`created` DESC'
    );
    expect($parameters)->toBe(['', 'draft', 'canceled', 'paid', 0]);
});

it(
    'filters orders on several payment positions at once, as one OR group',
    function (): void {
        // "Still to pay" at a desk: nothing paid yet, or a paid order owing.
        [$query, $parameters] = positionQuery(
            PaymentPosition::Open,
            PaymentPosition::BalanceDue
        );

        expect($query)->toBe(
            'SELECT `ecommerce_order`.* FROM `ecommerce_order`' .
                ' WHERE `ecommerce_order`.`state` NOT IN (?, ?)' .
                ' AND  ( (`ecommerce_order`.`state` != ?' .
                ' AND (`ecommerce_order`.`payment_status` IS NULL' .
                ' OR `ecommerce_order`.`payment_status`' .
                ' NOT IN (?, ?, ?, ?, ?, ?)))' .
                ' OR (`ecommerce_order`.`state` != ?' .
                ' AND `ecommerce_order`.`payment_status` = ?' .
                ' AND `ecommerce_order`.`balance` > ?) ) ' .
                ' ORDER BY `ecommerce_order`.`created` DESC'
        );
        expect($parameters)->toBe([
            '',
            'draft',
            'canceled',
            'paid',
            'failed',
            'canceled',
            'expired',
            'refunded',
            'partially_refunded',
            'canceled',
            'paid',
            0,
        ]);
    }
);

it('builds a term for every payment position', function (
    PaymentPosition $position,
    string $condition,
    array $bindings
): void {
    // sc-12664: a canceled order is in the
    // Canceled position and in no other, whatever its status and balance.
    [$query, $parameters] = positionQuery($position);

    expect($query)->toContain(' ( ' . $condition . ' ) ');
    expect($parameters)->toBe(['', 'draft', ...$bindings]);
})->with([
    'paid' => [
        PaymentPosition::Paid,
        '(`ecommerce_order`.`state` != ?' .
        ' AND `ecommerce_order`.`payment_status` = ?' .
        ' AND `ecommerce_order`.`balance` = ?)',
        ['canceled', 'paid', 0],
    ],
    'to give back' => [
        PaymentPosition::ToGiveBack,
        '(`ecommerce_order`.`state` != ?' .
        ' AND `ecommerce_order`.`payment_status` = ?' .
        ' AND `ecommerce_order`.`balance` < ?)',
        ['canceled', 'paid', 0],
    ],
    'refunded' => [
        PaymentPosition::Refunded,
        '(`ecommerce_order`.`state` != ?' .
        ' AND `ecommerce_order`.`payment_status` = ?)',
        ['canceled', 'refunded'],
    ],
    'partially refunded' => [
        PaymentPosition::PartiallyRefunded,
        '(`ecommerce_order`.`state` != ?' .
        ' AND `ecommerce_order`.`payment_status` = ?)',
        ['canceled', 'partially_refunded'],
    ],
    'not paid' => [
        PaymentPosition::NotPaid,
        '(`ecommerce_order`.`state` != ?' .
        ' AND `ecommerce_order`.`payment_status` IN (?, ?, ?))',
        ['canceled', 'failed', 'canceled', 'expired'],
    ],
    'canceled' => [
        PaymentPosition::Canceled,
        '(`ecommerce_order`.`state` = ?)',
        ['canceled'],
    ],
]);

it('names a position once however often it is asked for', function (): void {
    expect(
        positionQuery(PaymentPosition::Refunded, PaymentPosition::Refunded)
    )->toBe(positionQuery(PaymentPosition::Refunded));
});

it('answers the same positions as a WHERE test of its own', function (
    array $positions
): void {
    // PaymentPosition::sqlTest() is the filter's terms, for a query the
    // shop writes itself (an OrderStats scope): the rule is written once.
    [$query, $parameters] = positionQuery(...$positions);
    $test = PaymentPosition::sqlTest(
        array_values($positions),
        'ecommerce_order'
    );
    $sql = (string) array_shift($test);

    expect(str_replace(' ', '', $query))->toContain(str_replace(' ', '', $sql));
    expect(array_slice($parameters, 2))->toBe($test);
})->with([
    'open' => [[PaymentPosition::Open]],
    'paid' => [[PaymentPosition::Paid]],
    'canceled' => [[PaymentPosition::Canceled]],
    'still to pay' => [[PaymentPosition::Open, PaymentPosition::BalanceDue]],
    'every position' => [PaymentPosition::cases()],
]);

it('qualifies a position test only when given a table', function (): void {
    expect(PaymentPosition::sqlTest([PaymentPosition::Refunded], 'o'))->toBe([
        '((`o`.`state` != ? AND `o`.`payment_status` = ?))',
        'canceled',
        'refunded',
    ]);
    expect(PaymentPosition::sqlTest([PaymentPosition::Refunded]))->toBe([
        '((`state` != ? AND `payment_status` = ?))',
        'canceled',
        'refunded',
    ]);
    expect(PaymentPosition::sqlTest([]))->toBe(['FALSE']);
});

it('answers placed as a WHERE test, as placed() filters', function (): void {
    // Not a draft — '' reads as one — so a project's own word is placed.
    $repository = OrderRepository::create()->placed();

    $method = new ReflectionMethod(
        Tnt\Dbi\Repository::class,
        'createQueryBuilder'
    );
    $builder = $method->invoke($repository);
    assert($builder instanceof Tnt\Dbi\QueryBuilder);

    $builder->selectAll();
    $builder->build();

    $test = OrderState::placedSqlTest('ecommerce_order');

    expect($test)->toBe([
        '`ecommerce_order`.`state` NOT IN (?, ?)',
        '',
        'draft',
    ]);
    expect($builder->getQuery())->toContain(' WHERE ' . $test[0] . ' ');
    expect($builder->getParameters())->toBe(array_slice($test, 1));
    expect(OrderState::placedSqlTest()[0])->toBe('`state` NOT IN (?, ?)');
});

it('composes forUser with the other order scopes', function (): void {
    // One repository call chain for a customer-facing history page: the
    // account's orders, drafts out, newest first (init()'s sort).
    $repository = OrderRepository::create();

    expect($repository->forUser(7)->placed())->toBe($repository);
});

it('composes the order state scopes fluently', function (): void {
    // placed() for every list a shop shows — spelled "not draft" so a state
    // word of the project's own stays in — drafts() for the reaper,
    // updatedBefore() for its abandonment cutoff.
    $repository = OrderRepository::create();

    expect($repository->placed()->updatedBefore(time()))->toBe($repository);

    $repository = OrderRepository::create();

    expect($repository->drafts()->updatedBefore(time()))->toBe($repository);
});

it('composes the cart afterlife lookups fluently', function (): void {
    // byToken() is the cookie storage's lookup, byOrder() the Paid
    // listener's, and notDeleted() scopes both: a soft-deleted cart is
    // absent everywhere it could read as a visitor's cart.
    $repository = CartRepository::create();

    expect($repository->byToken(str_repeat('ab', 16))->notDeleted())->toBe(
        $repository
    );

    $repository = CartRepository::create();

    expect($repository->byOrder(12)->notDeleted())->toBe($repository);
});

it('composes the cart line lookups fluently', function (): void {
    // Both spellings of "find the line": the full merge key with options —
    // which takes the IS NULL branch when there are none and the equality
    // branch when there are — and the variant-blind lookup quantityOf() and
    // remove() count and delete through. Running them needs a database;
    // that they compose off an unbooted container does not.
    $cart = new Cart();
    $buyable = new Tests\Support\FakeBuyable('1', 1000);

    $repository = CartItemRepository::create();
    expect($repository->forBuyable($cart, $buyable))->toBe($repository);

    $repository = CartItemRepository::create();
    expect(
        $repository->forBuyable($cart, $buyable, ['cheese' => 'no goat'])
    )->toBe($repository);

    $repository = CartItemRepository::create();
    expect($repository->forAnyVariantOf($cart, $buyable))->toBe($repository);
});

it('finds the order behind a payment id through the ledger', function (): void {
    // sc-11458: the webhook lookup — any attempt the shop started, under
    // its provider, skipping `unknown_payment` entries, oldest first.
    $repository = PaymentEntryRepository::create()
        ->forPayment('mollie', 'tr_1')
        ->onOrders();

    $method = new ReflectionMethod(
        Tnt\Dbi\Repository::class,
        'createQueryBuilder'
    );
    $builder = $method->invoke($repository);
    assert($builder instanceof Tnt\Dbi\QueryBuilder);

    $builder->selectAll();
    $builder->build();

    expect($builder->getQuery())->toBe(
        'SELECT `ecommerce_payment_entry`.* FROM `ecommerce_payment_entry`' .
            ' WHERE `ecommerce_payment_entry`.`provider` = ?' .
            ' AND `ecommerce_payment_entry`.`payment_id` = ?' .
            ' AND `ecommerce_payment_entry`.`order` IS NOT NULL' .
            ' ORDER BY `ecommerce_payment_entry`.`id` ASC'
    );
    expect($builder->getParameters())->toBe(['mollie', 'tr_1']);
});

it('reads a coupon\'s redemptions oldest first', function (): void {
    $coupon = new Coupon();
    $coupon->id = 7;

    $repository = CouponRedemptionRepository::create()->forCoupon($coupon);

    $method = new ReflectionMethod(
        Tnt\Dbi\Repository::class,
        'createQueryBuilder'
    );
    $builder = $method->invoke($repository);
    assert($builder instanceof Tnt\Dbi\QueryBuilder);

    $builder->selectAll();
    $builder->build();

    expect($builder->getQuery())->toBe(
        'SELECT `ecommerce_coupon_redemption`.* FROM `ecommerce_coupon_redemption`' .
            ' WHERE `ecommerce_coupon_redemption`.`coupon` = ?' .
            ' ORDER BY `ecommerce_coupon_redemption`.`id` ASC'
    );
    expect($builder->getParameters())->toBe([7]);
});

it('finds a coupon\'s own code row by its class and id', function (): void {
    $repository = DiscountCodeRepository::create()->forCoupon(Coupon::class, 7);

    $method = new ReflectionMethod(
        Tnt\Dbi\Repository::class,
        'createQueryBuilder'
    );
    $builder = $method->invoke($repository);
    assert($builder instanceof Tnt\Dbi\QueryBuilder);

    $builder->selectAll();
    $builder->build();

    expect($builder->getParameters())->toBe([Coupon::class, 7]);
});
