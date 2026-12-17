<?php

declare(strict_types=1);

/*
 * What placing freezes for an order to be edited later: each line's share of
 * the reduction, the order's delivery rate and the shipped percentage
 * coupon's percentage. The shares come from the split the cart taxed with, so
 * they add up to the reduction less what came off delivery, to the cent.
 */

use Tests\Support\CouponStore;
use Tests\Support\FakeBuyable;
use Tests\Support\FakeDiscountCode;
use Tests\Support\FakeFulfillment;
use Tests\Support\FakeUndiscountedBuyable;
use Tests\Support\InMemoryCoupon;
use Tests\Support\InMemoryOrder;
use Tests\Support\PercentageCoupon;
use Tnt\Ecommerce\Payment\PaymentStatus;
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
 * Each frozen line's share, in the order the cart had the lines.
 *
 * @param InMemoryOrder $order
 * @return list<int|null>
 */
function frozenShares(InMemoryOrder $order): array
{
    return array_values(
        array_map(
            static fn($line): ?int => $line->getReduction(),
            $order->frozen
        )
    );
}

it(
    'freezes each line\'s share of a reduction that reached delivery',
    function (): void {
        $fulfillment = new FakeFulfillment('post', 1000);
        [$cart] = makeCheckoutCart([$fulfillment]);
        $coupon = InMemoryCoupon::fixed(2000)->keptIn(new CouponStore());

        $cart->add(new FakeBuyable('1', 3000));
        $cart->add(new FakeBuyable('2', 1000));
        $cart->setFulfillment($fulfillment);
        $cart->addDiscount(FakeDiscountCode::forCoupon($coupon));
        $cart->checkout();

        $order = $cart->placed();

        // 2000 over [3000, 1000, delivery 1000].
        expect($order->getReduction())->toBe(2000);
        expect($order->getFulfillmentReduction())->toBe(400);
        expect(frozenShares($order))->toBe([1200, 400]);
        expect(array_sum(frozenShares($order)))->toBe(
            $order->getReduction() - $order->getFulfillmentReduction()
        );

        // A fixed coupon has no percentage to freeze.
        expect($order->getDiscountPercentage())->toBeNull();
    }
);

it(
    'splits to the cent, the last cents where the cart put them',
    function (): void {
        [$cart] = makeCheckoutCart();
        $coupon = InMemoryCoupon::fixed(100)->keptIn(new CouponStore());

        $cart->add(new FakeBuyable('1', 1000));
        $cart->add(new FakeBuyable('2', 1000));
        $cart->add(new FakeBuyable('3', 1000));
        $cart->addDiscount(FakeDiscountCode::forCoupon($coupon));
        $cart->checkout();

        expect(frozenShares($cart->placed()))->toBe([34, 33, 33]);
    }
);

it(
    'freezes the shipped percentage coupon\'s percentage, and no share for a line that takes none',
    function (): void {
        [$cart] = makeCheckoutCart();
        $coupon = InMemoryCoupon::percentage('7.5')->keptIn(new CouponStore());

        $cart->add(new FakeBuyable('1', 3000));
        $cart->add(new FakeUndiscountedBuyable('2', 500));
        $cart->addDiscount(FakeDiscountCode::forCoupon($coupon));
        $cart->checkout();

        $order = $cart->placed();

        expect($order->getReduction())->toBe(225);
        expect(frozenShares($order))->toBe([225, 0]);
        expect($order->getDiscountPercentage())->toBe(7.5);
    }
);

it('freezes no percentage for a shop\'s own coupon', function (): void {
    [$cart] = makeCheckoutCart();

    $cart->add(new FakeBuyable('1', 3000));
    $cart->addDiscount(FakeDiscountCode::withCoupon(new PercentageCoupon(10)));
    $cart->checkout();

    $order = $cart->placed();

    expect($order->getReduction())->toBe(300);
    expect(frozenShares($order))->toBe([300]);
    expect($order->discount_percentage)->toBeNull();
});

it('freezes a share of 0 on every line without a coupon', function (): void {
    [$cart] = makeCheckoutCart();

    $cart->add(new FakeBuyable('1', 3000));
    $cart->add(new FakeBuyable('2', 500));
    $cart->checkout();

    expect(frozenShares($cart->placed()))->toBe([0, 0]);
    expect($cart->placed()->getDiscountPercentage())->toBeNull();
});

it('freezes the delivery rate it taxed with', function (): void {
    [$cart] = makeCheckoutCart(
        tax: new TaxPolicy(PriceConvention::Inclusive, 21)
    );

    $cart->add(new FakeBuyable('1', 3000));
    $cart->checkout();

    expect($cart->placed()->getDeliveryVatPercentage())->toBe(21.0);
});

it(
    'freezes 0 as the delivery rate of a shop that sets none',
    function (): void {
        [$cart] = makeCheckoutCart();

        $cart->add(new FakeBuyable('1', 3000));
        $cart->checkout();

        expect($cart->placed()->getDeliveryVatPercentage())->toBe(0.0);
    }
);

it('re-freezes the figures on re-placement', function (): void {
    [$cart, , , , $ledger] = makeCheckoutCart();
    $coupon = InMemoryCoupon::percentage(10)->keptIn(new CouponStore());

    $cart->add(new FakeBuyable('1', 3000));
    $cart->addDiscount(FakeDiscountCode::forCoupon($coupon));
    $cart->checkout();

    $order = $cart->placed();
    reportOn($ledger, $order, PaymentStatus::Failed);

    $cart->removeDiscount();
    $cart->add(new FakeBuyable('2', 500));
    $cart->place($order);

    expect($order->getReduction())->toBe(0);
    expect(frozenShares($order))->toBe([0, 0]);
    expect($order->getDiscountPercentage())->toBeNull();
});
