<?php

declare(strict_types=1);

/*
 * sc-12712: the shop edits a placed order — adds lines, sets a line's
 * quantity — and the ledger counts its money again as placing counted it.
 * A percentage coupon's shares scale and new lines take its percentage; any
 * other share is kept, held to the line's price, and new lines take none.
 * The totals and the balance land in one write, then BalanceChanged and
 * Edited go out. A paid order stays paid; its balance says the difference.
 * sc-12949: the edit releases the customer's basket — soft-deleted, its
 * link kept — so the next visit starts a fresh cart and nothing can re-place
 * the order over the edit.
 */

use Oak\Dispatcher\Dispatcher;
use Tests\Support\CartTable;
use Tests\Support\CouponStore;
use Tests\Support\FakeBuyable;
use Tests\Support\FakeCookie;
use Tests\Support\FakeDiscountCode;
use Tests\Support\FakeFulfillment;
use Tests\Support\FakeTaxableBuyable;
use Tests\Support\FakeUndiscountedBuyable;
use Tests\Support\InMemoryCart;
use Tests\Support\InMemoryCookieCartStorage;
use Tests\Support\InMemoryCoupon;
use Tests\Support\InMemoryOrder;
use Tests\Support\InMemoryOrderCart;
use Tests\Support\InMemoryOrderItem;
use Tests\Support\InMemoryPaymentLedger;
use Tests\Support\PercentageTaxRate;
use Tnt\Ecommerce\AlreadyCanceled;
use Tnt\Ecommerce\Cart\InMemoryCartStorage;
use Tnt\Ecommerce\Contracts\CartItemInterface;
use Tnt\Ecommerce\Events\Order\BalanceChanged;
use Tnt\Ecommerce\Events\Order\Edited;
use Tnt\Ecommerce\Events\Order\OrderEvent;
use Tnt\Ecommerce\NotPlaced;
use Tnt\Ecommerce\NotRetotalable;
use Tnt\Ecommerce\Payment\EntryKind;
use Tnt\Ecommerce\Payment\Movement;
use Tnt\Ecommerce\Payment\PaymentPosition;
use Tnt\Ecommerce\Payment\PaymentStatus;
use Tnt\Ecommerce\PaymentUnderWay;
use Tnt\Ecommerce\Tax\PriceConvention;
use Tnt\Ecommerce\Tax\TaxPolicy;

beforeEach(function (): void {
    // The Dispatcher facade wants a container, as in PlaceOrderTest.
    $app = new Oak\Container\Container();

    Oak\Facade::setContainer($app);

    $app->singleton(
        Oak\Contracts\Dispatcher\DispatcherInterface::class,
        Oak\Dispatcher\Dispatcher::class
    );
});

/**
 * A checkout cart whose ledger's events are kept in $heard, in order.
 *
 * @param list<OrderEvent> $heard
 * @param list<\Tnt\Ecommerce\Contracts\FulfillmentInterface> $fulfillments
 * @return array{InMemoryOrderCart, InMemoryPaymentLedger, InMemoryCartStorage, CartTable}
 */
function editCart(
    array &$heard,
    array $fulfillments = [],
    ?TaxPolicy $tax = null
): array {
    $dispatcher = new Dispatcher();
    $dispatcher->addListener(OrderEvent::class, function (
        OrderEvent $event
    ) use (&$heard): void {
        $heard[] = $event;
    });

    [$cart, $storage, , , $ledger] = makeCheckoutCart(
        $fulfillments,
        tax: $tax ?? new TaxPolicy(PriceConvention::Inclusive, 21),
        dispatcher: $dispatcher
    );
    $ledger->carts = new CartTable();

    return [$cart, $ledger, $storage, $ledger->carts];
}

/**
 * The customer's basket as a row of the ledger's `ecommerce_cart`, linked to
 * the order the way placing links it, behind the visitor's cookie.
 *
 * @param InMemoryPaymentLedger $ledger
 * @param FakeCookie $cookie
 * @param InMemoryOrder $order
 * @return InMemoryCart
 */
function basketRow(
    InMemoryPaymentLedger $ledger,
    FakeCookie $cookie,
    InMemoryOrder $order
): InMemoryCart {
    assert($ledger->carts !== null);
    $before = array_keys($ledger->carts->rows);

    (new InMemoryCookieCartStorage($cookie, 30, $ledger->carts))->setOrderId(
        (int) $order->id
    );

    $id = array_values(
        array_diff(array_keys($ledger->carts->rows), $before)
    )[0];

    return $ledger->carts->rows[$id];
}

/**
 * A cart row of its own in the ledger's `ecommerce_cart`.
 *
 * @param InMemoryPaymentLedger $ledger
 * @param int|null $order
 * @param int|null $deleted
 * @return InMemoryCart
 */
function cartRow(
    InMemoryPaymentLedger $ledger,
    ?int $order,
    ?int $deleted = null
): InMemoryCart {
    $row = new InMemoryCart($ledger->carts);
    $row->order = $order;
    $row->deleted = $deleted;
    $row->save();

    return $row;
}

/**
 * Cart lines to add to an order, from a cart of their own.
 *
 * @param array<int, array{\Tnt\Ecommerce\Contracts\BuyableInterface, int}> $buyables
 * @return array<int, CartItemInterface>
 */
function linesOf(array $buyables): array
{
    [$cart] = makeCart();

    foreach ($buyables as [$buyable, $quantity]) {
        $cart->add($buyable, $quantity);
    }

    return $cart->items();
}

/**
 * The order's money as one array, to compare before and after.
 *
 * @param InMemoryOrder $order
 * @return array<string, int>
 */
function figuresOf(InMemoryOrder $order): array
{
    return [
        'subtotal' => $order->getSubTotal(),
        'reduction' => $order->getReduction(),
        'fulfillment_reduction' => $order->getFulfillmentReduction(),
        'tax' => $order->getTax(),
        'total' => $order->getTotal(),
    ];
}

/**
 * Each line's price and share, in the order written.
 *
 * @param InMemoryOrder $order
 * @return list<array{int, int|null}>
 */
function lineFigures(InMemoryOrder $order): array
{
    return array_map(
        static fn(InMemoryOrderItem $line): array => [
            $line->getPrice(),
            $line->getReduction(),
        ],
        $order->getItems()
    );
}

/**
 * What was heard, each event as its name and, for the two that carry
 * amounts, its before and after.
 *
 * @param list<OrderEvent> $heard
 * @return list<array{string, int|null, int|null}>
 */
function heardIn(array $heard): array
{
    return array_map(
        static fn(OrderEvent $event): array => [
            (new ReflectionClass($event))->getShortName(),
            $event instanceof BalanceChanged || $event instanceof Edited
                ? $event->getBefore()
                : null,
            $event instanceof BalanceChanged || $event instanceof Edited
                ? $event->getAfter()
                : null,
        ],
        $heard
    );
}

it('changes nothing when an order is retotaled unedited', function (
    PriceConvention $convention,
    string $coupon
): void {
    /** @var list<OrderEvent> $heard */
    $heard = [];
    [$cart, $ledger] = editCart(
        $heard,
        [new FakeFulfillment('post', 495)],
        new TaxPolicy($convention, 21)
    );
    $code = FakeDiscountCode::forCoupon(
        ($coupon === 'percentage'
            ? InMemoryCoupon::percentage('7.5')
            : InMemoryCoupon::fixed(1500)
        )->keptIn(new CouponStore())
    );

    $cart->add(new FakeTaxableBuyable('1', 1999, new PercentageTaxRate(6)), 3);
    $cart->add(new FakeTaxableBuyable('2', 1250, new PercentageTaxRate(21)));
    $cart->add(new FakeUndiscountedBuyable('3', 500));
    $cart->add(new FakeBuyable('4', 333));
    $cart->setFulfillment(new FakeFulfillment('post', 495));
    $cart->addDiscount($code);
    $cart->checkout();

    $order = $cart->placed();
    reportOn($ledger, $order, PaymentStatus::Failed);
    $placed = figuresOf($order);
    $balance = $order->getBalance();
    /** @var list<OrderEvent> $heard */
    $heard = [];

    $ledger->retotal($order);

    expect(figuresOf($order))->toBe($placed);
    expect($order->getBalance())->toBe($balance);
    expect(heardIn($heard))->toBe([
        ['Edited', $placed['total'], $placed['total']],
    ]);
})->with([
    'inclusive, percentage' => [PriceConvention::Inclusive, 'percentage'],
    'inclusive, fixed' => [PriceConvention::Inclusive, 'fixed'],
    'exclusive, percentage' => [PriceConvention::Exclusive, 'percentage'],
    'exclusive, fixed' => [PriceConvention::Exclusive, 'fixed'],
]);

it(
    'scales a percentage coupon\'s shares, and gives new lines that take it the percentage',
    function (): void {
        /** @var list<OrderEvent> $heard */
        $heard = [];
        $post = new FakeFulfillment('post', 495);
        [$cart, $ledger] = editCart($heard, [$post]);

        $cart->add(new FakeTaxableBuyable('1', 3000, new PercentageTaxRate(6)));
        $cart->add(new FakeUndiscountedBuyable('2', 500));
        $cart->setFulfillment($post);
        $cart->addDiscount(
            FakeDiscountCode::forCoupon(
                InMemoryCoupon::percentage(10)->keptIn(new CouponStore())
            )
        );
        $cart->checkout();

        $order = $cart->placed();
        reportOn($ledger, $order, PaymentStatus::Failed);

        expect(lineFigures($order))->toBe([[3000, 300], [500, 0]]);
        expect($order->getTax())->toBe(153 + 87 + 86);

        $order->getItems()[0]->setQuantity(3);
        $order->addLines(
            linesOf([
                [
                    new FakeTaxableBuyable(
                        '3',
                        1250,
                        new PercentageTaxRate(21)
                    ),
                    1,
                ],
                [new FakeUndiscountedBuyable('4', 200), 1],
            ])
        );
        $ledger->retotal($order);

        expect(lineFigures($order))->toBe([
            [9000, 900],
            [500, 0],
            [1250, 125],
            [200, 0],
        ]);
        expect(figuresOf($order))->toBe([
            'subtotal' => 10950,
            'reduction' => 1025,
            'fulfillment_reduction' => 0,
            // 8100 at 6%, 500, 1125 and 200 at 21%, delivery 495 at 21%.
            'tax' => 458 + 87 + 195 + 35 + 86,
            'total' => 10950 + 495 - 1025,
        ]);
    }
);

it(
    'keeps a fixed coupon\'s shares, held to the new price, and gives new lines none',
    function (): void {
        /** @var list<OrderEvent> $heard */
        $heard = [];
        $post = new FakeFulfillment('post', 1000);
        [$cart, $ledger] = editCart($heard, [$post]);

        $cart->add(new FakeTaxableBuyable('1', 3000, new PercentageTaxRate(6)));
        $cart->add(
            new FakeTaxableBuyable('2', 250, new PercentageTaxRate(21)),
            4
        );
        $cart->setFulfillment($post);
        $cart->addDiscount(
            FakeDiscountCode::forCoupon(
                InMemoryCoupon::fixed(2000)->keptIn(new CouponStore())
            )
        );
        $cart->checkout();

        $order = $cart->placed();
        reportOn($ledger, $order, PaymentStatus::Failed);

        // 2000 over [3000, 1000, delivery 1000].
        expect(lineFigures($order))->toBe([[3000, 1200], [1000, 400]]);
        expect($order->getFulfillmentReduction())->toBe(400);

        $order->getItems()[1]->setQuantity(1);
        $order->addLines(
            linesOf([
                [
                    new FakeTaxableBuyable('3', 800, new PercentageTaxRate(21)),
                    1,
                ],
            ])
        );
        $ledger->retotal($order);

        expect(lineFigures($order))->toBe([[3000, 1200], [250, 250], [800, 0]]);
        expect(figuresOf($order))->toBe([
            'subtotal' => 4050,
            'reduction' => 1200 + 250 + 400,
            'fulfillment_reduction' => 400,
            // 1800 at 6%, 0 and 800 at 21%, delivery 600 at 21%.
            'tax' => 102 + 0 + 139 + 104,
            'total' => 4050 + 1000 - 1850,
        ]);
    }
);

it('gives new lines no share on an order without a coupon', function (): void {
    /** @var list<OrderEvent> $heard */
    $heard = [];
    [$cart, $ledger] = editCart($heard);

    $cart->add(new FakeBuyable('1', 3000));
    $cart->checkout();

    $order = $cart->placed();
    reportOn($ledger, $order, PaymentStatus::Failed);

    $order->getItems()[0]->setQuantity(2);
    $order->addLines(linesOf([[new FakeBuyable('2', 700), 2]]));
    $ledger->retotal($order);

    expect(lineFigures($order))->toBe([[6000, 0], [1400, 0]]);
    expect($order->getTotal())->toBe(7400);
});

it(
    'edits a paid order: it stays paid, and its balance says the difference',
    function (): void {
        /** @var list<OrderEvent> $heard */
        $heard = [];
        [$cart, $ledger] = editCart(
            $heard,
            tax: new TaxPolicy(PriceConvention::Exclusive)
        );

        $cart->add(
            new FakeTaxableBuyable('1', 1000, new PercentageTaxRate(21)),
            2
        );
        $cart->checkout();

        $order = $cart->placed();
        reportOn($ledger, $order, PaymentStatus::Paid, [
            new Movement(EntryKind::Captured, 'cap_1', 2420),
        ]);

        expect($order->getTotal())->toBe(2420);
        expect($order->isEditable())->toBeTrue();

        /** @var list<OrderEvent> $heard */
        $heard = [];
        $order->getItems()[0]->setQuantity(3);
        $ledger->retotal($order);

        expect($order->getTotal())->toBe(3630);
        expect($order->getBalance())->toBe(1210);
        expect($ledger->balances[$order->id])->toBe(1210);
        expect($order->getPaymentStatus())->toBe(PaymentStatus::Paid);
        expect($order->getPaymentPosition())->toBe(PaymentPosition::BalanceDue);
        expect(heardIn($heard))->toBe([
            ['BalanceChanged', 0, 1210],
            ['Edited', 2420, 3630],
        ]);

        $order->getItems()[0]->setQuantity(1);
        $ledger->retotal($order);

        expect($order->getTotal())->toBe(1210);
        expect($order->getBalance())->toBe(-1210);
        expect($order->getPaymentStatus())->toBe(PaymentStatus::Paid);
        expect($order->getPaymentPosition())->toBe(PaymentPosition::ToGiveBack);
    }
);

it('writes the totals and the balance in one statement', function (): void {
    /** @var list<OrderEvent> $heard */
    $heard = [];
    [$cart, $ledger] = editCart($heard);

    $cart->add(new FakeBuyable('1', 3000));
    $cart->checkout();

    $order = $cart->placed();
    reportOn($ledger, $order, PaymentStatus::Failed);

    $order->getItems()[0]->setQuantity(2);
    $ledger->retotal($order);

    expect($ledger->totalWrites)->toBe([
        [
            'subtotal' => 6000,
            'reduction' => 0,
            'tax' => 0,
            'total' => 6000,
            'balance' => 6000,
        ],
    ]);
});

it('refuses to edit a draft', function (): void {
    $draft = InMemoryOrder::newDraft();
    $ledger = new InMemoryPaymentLedger(new Dispatcher());

    expect($draft->isEditable())->toBeFalse();
    expect(fn() => $ledger->retotal($draft))->toThrow(NotPlaced::class);
    expect(
        fn() => $draft->addLines(linesOf([[new FakeBuyable('1', 100), 1]]))
    )->toThrow(NotPlaced::class);
});

it('refuses to edit a canceled order', function (): void {
    /** @var list<OrderEvent> $heard */
    $heard = [];
    [$cart, $ledger] = editCart($heard);

    $cart->add(new FakeBuyable('1', 3000));
    $cart->checkout();

    $order = $cart->placed();
    reportOn($ledger, $order, PaymentStatus::Failed);
    $ledger->cancel($order);
    /** @var list<OrderEvent> $heard */
    $heard = [];

    expect($order->isEditable())->toBeFalse();
    expect(fn() => $order->getItems()[0]->setQuantity(2))->toThrow(
        AlreadyCanceled::class
    );
    expect(
        fn() => $order->addLines(linesOf([[new FakeBuyable('2', 100), 1]]))
    )->toThrow(AlreadyCanceled::class);
    expect(fn() => $ledger->retotal($order))->toThrow(AlreadyCanceled::class);
    expect($order->getItems()[0]->getQuantity())->toBe(1);
    expect($ledger->totalWrites)->toBe([]);
    expect($heard)->toBe([]);
});

it(
    'refuses to edit an order with a payment under way, a supplement too',
    function (): void {
        /** @var list<OrderEvent> $heard */
        $heard = [];
        [$cart, $ledger] = editCart($heard);

        $cart->add(new FakeBuyable('1', 3000));
        $cart->checkout();

        // The checkout's own attempt, still pending.
        $order = $cart->placed();

        expect($order->isEditable())->toBeFalse();
        expect(fn() => $order->getItems()[0]->setQuantity(2))->toThrow(
            PaymentUnderWay::class
        );
        expect(
            fn() => $order->addLines(linesOf([[new FakeBuyable('2', 100), 1]]))
        )->toThrow(PaymentUnderWay::class);
        expect(fn() => $ledger->retotal($order))->toThrow(
            PaymentUnderWay::class
        );

        // Paid, then a new attempt for more: the status stays paid.
        reportOn($ledger, $order, PaymentStatus::Paid, [
            new Movement(EntryKind::Captured, 'cap_1', 3000),
        ]);

        expect($order->isEditable())->toBeTrue();

        $ledger->start(
            $order,
            'fake',
            new \Tnt\Ecommerce\Payment\PaymentRedirect(
                'tr_top_up',
                'https://pay.example/supplement'
            )
        );

        expect($order->getPaymentStatus())->toBe(PaymentStatus::Paid);
        expect($order->isEditable())->toBeFalse();
        expect(fn() => $ledger->retotal($order))->toThrow(
            PaymentUnderWay::class
        );
    }
);

it('refuses a quantity below 1', function (): void {
    /** @var list<OrderEvent> $heard */
    $heard = [];
    [$cart, $ledger] = editCart($heard);

    $cart->add(new FakeBuyable('1', 3000));
    $cart->checkout();
    reportOn($ledger, $cart->placed(), PaymentStatus::Failed);

    expect(fn() => $cart->placed()->getItems()[0]->setQuantity(0))->toThrow(
        InvalidArgumentException::class
    );
});

it(
    'retotals an order placed before its figures were frozen where they are 0',
    function (): void {
        /** @var list<OrderEvent> $heard */
        $heard = [];
        [$cart, $ledger] = editCart($heard);

        $cart->add(
            new FakeTaxableBuyable('1', 1210, new PercentageTaxRate(21))
        );
        $cart->checkout();

        $order = $cart->placed();
        reportOn($ledger, $order, PaymentStatus::Failed);

        // As a pre-revision order reads: no shares, no delivery rate.
        $order->getItems()[0]->reduction = null;
        $order->delivery_vat_percentage = null;
        $placed = figuresOf($order);

        $ledger->retotal($order);

        expect(figuresOf($order))->toBe($placed);
    }
);

it(
    'refuses an order placed before its figures were frozen whose lines took a share',
    function (): void {
        /** @var list<OrderEvent> $heard */
        $heard = [];
        [$cart, $ledger] = editCart($heard);

        $cart->add(new FakeBuyable('1', 3000));
        $cart->addDiscount(
            FakeDiscountCode::forCoupon(
                InMemoryCoupon::fixed(500)->keptIn(new CouponStore())
            )
        );
        $cart->checkout();

        $order = $cart->placed();
        reportOn($ledger, $order, PaymentStatus::Failed);
        $order->getItems()[0]->reduction = null;

        expect(fn() => $ledger->retotal($order))->toThrow(
            NotRetotalable::class,
            'ecommerce:fill-order-line-figures'
        );
        expect($ledger->totalWrites)->toBe([]);
    }
);

it(
    'refuses an order placed before its delivery rate was frozen whose delivery costs',
    function (): void {
        /** @var list<OrderEvent> $heard */
        $heard = [];
        $post = new FakeFulfillment('post', 495);
        [$cart, $ledger] = editCart($heard, [$post]);

        $cart->add(new FakeBuyable('1', 3000));
        $cart->setFulfillment($post);
        $cart->checkout();

        $order = $cart->placed();
        reportOn($ledger, $order, PaymentStatus::Failed);
        $order->delivery_vat_percentage = null;

        expect(fn() => $ledger->retotal($order))->toThrow(
            NotRetotalable::class,
            'ecommerce:fill-order-line-figures'
        );
    }
);

it(
    'refuses an order whose taxed line was placed before line rates were kept',
    function (): void {
        /** @var list<OrderEvent> $heard */
        $heard = [];
        [$cart, $ledger] = editCart(
            $heard,
            tax: new TaxPolicy(PriceConvention::Exclusive)
        );

        $cart->add(
            new FakeTaxableBuyable('1', 1000, new PercentageTaxRate(21))
        );
        $cart->checkout();

        $order = $cart->placed();
        reportOn($ledger, $order, PaymentStatus::Failed);

        // As a line placed before 3.14.0 reads: no rate.
        $order->getItems()[0]->vat_percentage = null;

        expect(figuresOf($order))->toMatchArray([
            'tax' => 210,
            'total' => 1210,
        ]);
        expect(fn() => $ledger->retotal($order))->toThrow(
            NotRetotalable::class,
            'before line VAT rates were kept'
        );
        expect($ledger->totalWrites)->toBe([]);
        expect($order->getTotal())->toBe(1210);
    }
);

it(
    'retotals a line without a rate when its product carries no tax, or is gone and the order took none',
    function (string $class): void {
        /** @var list<OrderEvent> $heard */
        $heard = [];
        [$cart, $ledger] = editCart($heard);

        $cart->add(new FakeBuyable('1', 3000));
        $cart->checkout();

        $order = $cart->placed();
        reportOn($ledger, $order, PaymentStatus::Failed);
        $order->getItems()[0]->item_class = $class;
        $order->getItems()[0]->setQuantity(2);

        $ledger->retotal($order);

        expect($order->getTax())->toBe(0);
        expect($order->getTotal())->toBe(6000);
    }
)->with([
    'no tax' => [FakeBuyable::class],
    'gone' => ['Gone\\Product'],
]);

it(
    'refuses a line without a rate whose product is gone when the order took tax',
    function (): void {
        /** @var list<OrderEvent> $heard */
        $heard = [];
        [$cart, $ledger] = editCart($heard);

        $cart->add(new FakeBuyable('1', 3000));
        $cart->add(
            new FakeTaxableBuyable('2', 1210, new PercentageTaxRate(21))
        );
        $cart->checkout();

        $order = $cart->placed();
        reportOn($ledger, $order, PaymentStatus::Failed);
        $order->getItems()[0]->item_class = 'Gone\\Product';

        expect($order->getTax())->toBe(210);
        expect(fn() => $ledger->retotal($order))->toThrow(
            NotRetotalable::class,
            'before line VAT rates were kept'
        );
    }
);

it(
    'releases its basket, so the next visit starts a fresh cart',
    function (): void {
        /** @var list<OrderEvent> $heard */
        $heard = [];
        [$cart, $ledger, , $carts] = editCart($heard);

        $cart->add(new FakeBuyable('1', 3000));
        $cart->checkout();

        $order = $cart->placed();
        reportOn($ledger, $order, PaymentStatus::Failed);

        $cookie = new FakeCookie();
        $basket = basketRow($ledger, $cookie, $order);
        // A second tab's cart on the same order, one released at an earlier
        // payment, and another order's.
        $tab = cartRow($ledger, (int) $order->id);
        $earlier = cartRow($ledger, (int) $order->id, 1000);
        $other = cartRow($ledger, (int) $order->id + 1);

        $order->getItems()[0]->setQuantity(2);
        $ledger->retotal($order);

        expect($ledger->released)->toBe([$order->id]);
        expect($basket->deleted)->toBeInt();
        expect($basket->order)->toBe($order->id);
        expect($tab->deleted)->toBeInt();
        expect($tab->order)->toBe($order->id);
        expect($earlier->deleted)->toBe(1000);
        expect($other->deleted)->toBeNull();

        // The next visit finds no cart behind its cookie: a fresh one starts,
        // linked to nothing, so its checkout cannot re-place the order.
        $next = new InMemoryCookieCartStorage($cookie, 30, $carts);

        expect($next->getOrderId())->toBeNull();
        expect($next->items())->toBe([]);

        $next->setFulfillmentId('pickup');

        expect($carts->rows)->toHaveCount(5);
        expect($next->getOrderId())->toBeNull();
        expect($basket->fulfillment_method)->toBeNull();
        expect($order->getTotal())->toBe(6000);
    }
);

it('releases no basket when the retotal is refused', function (
    Closure $refusable
): void {
    /** @var list<OrderEvent> $heard */
    $heard = [];
    [$cart, $ledger, , $carts] = editCart($heard);

    $cart->add(new FakeBuyable('1', 3000));
    $cart->checkout();

    $order = $cart->placed();
    $refusable($ledger, $order);
    $cookie = new FakeCookie();
    $basket = basketRow($ledger, $cookie, $order);

    expect(fn() => $ledger->retotal($order))->toThrow(Exception::class);
    expect($ledger->released)->toBe([]);
    expect($basket->deleted)->toBeNull();
    expect($basket->order)->toBe($order->id);
    expect(
        (new InMemoryCookieCartStorage($cookie, 30, $carts))->getOrderId()
    )->toBe($order->id);
})->with([
    // The checkout's own attempt, still pending.
    'a payment under way' => [static function (): void {}],
    'not retotalable' => [
        static function (
            InMemoryPaymentLedger $ledger,
            InMemoryOrder $order
        ): void {
            reportOn($ledger, $order, PaymentStatus::Failed);
            $order->getItems()[0]->vat_percentage = null;
            $order->getItems()[0]->item_class = FakeTaxableBuyable::class;
        },
    ],
]);
