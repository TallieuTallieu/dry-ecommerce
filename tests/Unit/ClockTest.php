<?php

declare(strict_types=1);

/*
 * The clock and the shop's timezone. Services take a PSR-20 clock in their
 * constructor; the models read the static Clock. A FrozenClock drives each
 * timestamp the package writes, the order number's year and a coupon's
 * expiry; the timezone decides which day — and which year — a moment falls
 * on.
 */

use Oak\Dispatcher\Dispatcher;
use Tests\Support\CartTable;
use Tests\Support\CouponStore;
use Tests\Support\FakeBuyable;
use Tests\Support\FakeCartRelease;
use Tests\Support\FakeCookie;
use Tests\Support\FakeDraftReaper;
use Tests\Support\FakePayment;
use Tests\Support\FakeRedirector;
use Tests\Support\InMemoryCart;
use Tests\Support\InMemoryCookieCartStorage;
use Tests\Support\InMemoryCoupon;
use Tests\Support\InMemoryLineOrder;
use Tests\Support\InMemoryOrder;
use Tests\Support\InMemoryOrderCart;
use Tests\Support\InMemoryPaymentLedger;
use Tnt\Ecommerce\Account\GuestUserResolver;
use Tnt\Ecommerce\Cart\CookieCartStorage;
use Tnt\Ecommerce\Cart\InMemoryCartItem;
use Tnt\Ecommerce\Cart\InMemoryCartStorage;
use Tnt\Ecommerce\Clock\Clock;
use Tnt\Ecommerce\Clock\FrozenClock;
use Tnt\Ecommerce\Clock\HeldClock;
use Tnt\Ecommerce\Clock\SystemClock;
use Tnt\Ecommerce\Discount\CouponRefusal;
use Tnt\Ecommerce\Fulfillment\InMemoryAttributeStorage;
use Tnt\Ecommerce\Model\Coupon;
use Tnt\Ecommerce\Model\Order;
use Tnt\Ecommerce\Order\YearlyOrderReference;
use Tnt\Ecommerce\Shop\Shop;

afterEach(function (): void {
    Clock::set(null);
    Clock::setTimezone(null);
});

/**
 * A clock stopped at a moment, written in UTC.
 *
 * @param string $utc
 * @return FrozenClock
 */
function frozenAt(string $utc): FrozenClock
{
    return new FrozenClock(
        new DateTimeImmutable($utc, new DateTimeZone('UTC'))
    );
}

/**
 * The real yearly reference over a counter that always answers 1.
 *
 * @param FrozenClock $clock
 * @return YearlyOrderReference
 */
function yearlyReferenceAt(FrozenClock $clock): YearlyOrderReference
{
    return new class ($clock) extends YearlyOrderReference {
        protected function next(int $year): int
        {
            return 1;
        }
    };
}

it(
    'answers the frozen moment, and the wall clock again after',
    function (): void {
        $clock = frozenAt('2026-06-15 12:00:00');

        Clock::set($clock);

        expect(Clock::now())->toBe($clock->now());
        expect(Clock::time())->toBe(1781524800);

        Clock::set(null);

        expect(abs(Clock::time() - time()))->toBeLessThanOrEqual(1);
        expect(
            abs((new SystemClock())->now()->getTimestamp() - time())
        )->toBeLessThanOrEqual(1);
    }
);

it("counts in PHP's timezone until one is set", function (): void {
    expect(Clock::timezone()->getName())->toBe(date_default_timezone_get());

    Clock::setTimezone(new DateTimeZone('Europe/Brussels'));

    expect(Clock::timezone()->getName())->toBe('Europe/Brussels');
});

it('numbers an order by the year on the clock', function (): void {
    $reference = yearlyReferenceAt(frozenAt('2027-03-01 12:00:00'));

    expect($reference->reference(new InMemoryOrder()))->toBe('2700001');
});

it(
    "puts New Year's Eve after midnight in the shop's timezone in the new year",
    function (): void {
        // 23:30 UTC on 31 December is 00:30 on 1 January in Brussels.
        $clock = frozenAt('2026-12-31 23:30:00');

        Clock::setTimezone(new DateTimeZone('UTC'));
        expect(yearlyReferenceAt($clock)->reference(new InMemoryOrder()))->toBe(
            '2600001'
        );

        Clock::setTimezone(new DateTimeZone('Europe/Brussels'));
        expect(yearlyReferenceAt($clock)->reference(new InMemoryOrder()))->toBe(
            '2700001'
        );
    }
);

it("ends a coupon at midnight in the shop's timezone", function (): void {
    // 23:30 UTC on 15 June is already 16 June in Brussels.
    $picked = (int) strtotime('2026-06-15 23:30:00 UTC');

    Clock::setTimezone(new DateTimeZone('UTC'));
    $utc = InMemoryCoupon::percentage(10);
    $utc->ends = $picked;
    $utc->keptIn(new CouponStore())->save();

    Clock::setTimezone(new DateTimeZone('Europe/Brussels'));
    $brussels = InMemoryCoupon::percentage(10);
    $brussels->ends = $picked;
    $brussels->keptIn(new CouponStore())->save();

    expect($utc->getEnds())->toBe((int) strtotime('2026-06-15 23:59:59 UTC'));
    expect($brussels->getEnds())->toBe(
        (int) strtotime('2026-06-16 23:59:59 Europe/Brussels')
    );
});

it('expires a coupon by the clock', function (): void {
    [$cart] = makeCart();
    $coupon = Coupon::percentage(10);
    $coupon->ends = 1781524800;

    Clock::set(new FrozenClock(new DateTimeImmutable('@1781524800')));
    expect($coupon->refusal($cart))->toBeNull();

    Clock::set(new FrozenClock(new DateTimeImmutable('@1781524801')));
    expect($coupon->refusal($cart))->toBe(CouponRefusal::Expired);
});

it("stamps a checked-out order with the cart's clock", function (): void {
    $clock = frozenAt('2026-06-15 12:00:00');

    $cart = new InMemoryOrderCart(
        new Shop(new InMemoryAttributeStorage()),
        new InMemoryCartStorage(),
        new FakePayment(),
        new GuestUserResolver(),
        new InMemoryPaymentLedger(new Dispatcher(), $clock),
        new FakeRedirector(),
        clock: $clock
    );

    $cart->add(new FakeBuyable('1', 1000));
    // saveColumns() stamps `updated` from the static Clock, as models do.
    Clock::set($clock);

    Oak\Facade::setContainer($app = new Oak\Container\Container());
    $app->singleton(
        Oak\Contracts\Dispatcher\DispatcherInterface::class,
        Dispatcher::class
    );

    $cart->checkout();
    $order = $cart->placed();

    expect($order->created)->toBe(1781524800);
    expect($order->updated)->toBe(1781524800);
});

it("stamps a payment entry with the ledger's clock", function (): void {
    $ledger = new InMemoryPaymentLedger(
        new Dispatcher(),
        frozenAt('2026-06-15 12:00:00')
    );

    $ledger->unknown('fake', 'tr_1');

    expect($ledger->written[0]->created)->toBe(1781524800);
});

it('stamps an order line with Clock', function (): void {
    Clock::set(frozenAt('2026-06-15 12:00:00'));

    $order = new InMemoryLineOrder();
    $order->add(new InMemoryCartItem('1', new FakeBuyable('1', 1000), 1));

    expect($order->writtenLines[0]->created)->toBe(1781524800);
    expect($order->writtenLines[0]->updated)->toBe(1781524800);
});

it("soft-deletes a cart at the release's clock", function (): void {
    $release = new FakeCartRelease(frozenAt('2026-06-15 12:00:00'));
    $release->cart = $cart = new InMemoryCart();

    $order = new Order();
    $order->id = 9;

    $release->release($order);

    expect($cart->deleted)->toBe(1781524800);
});

it("counts the reaper's cutoff back from its clock", function (): void {
    $reaper = new FakeDraftReaper(30, [], frozenAt('2026-06-15 12:00:00'));

    $reaper->reap();

    expect($reaper->askedCutoff)->toBe(1781524800 - 30 * 86400);
});

it(
    "stamps a cart row and its cookie with the storage's clock",
    function (): void {
        $table = new CartTable();
        $cookie = new FakeCookie();

        $storage = new InMemoryCookieCartStorage(
            $cookie,
            30,
            $table,
            frozenAt('2026-06-15 12:00:00')
        );

        $storage->setFulfillmentId('pickup');

        expect($table->only()->created)->toBe(1781524800);
        expect($table->only()->updated)->toBe(1781524800);
        expect($cookie->expiries[CookieCartStorage::COOKIE_NAME])->toBe(
            1781524800 + 30 * 86400
        );

        $storage->clear();

        expect($cookie->expiries[CookieCartStorage::COOKIE_NAME])->toBe(
            1781524800 - 86400
        );
    }
);

it('hands Clock to a service built without a clock', function (): void {
    // Set after the services are built: they ask at each call, not once.
    $reaper = new FakeDraftReaper(30, []);
    $release = new FakeCartRelease();
    $release->cart = $cart = new InMemoryCart();

    Clock::set(frozenAt('2026-06-15 12:00:00'));

    $order = new Order();
    $order->id = 9;

    $reaper->reap();
    $release->release($order);

    expect($reaper->askedCutoff)->toBe(1781524800 - 30 * 86400);
    expect($cart->deleted)->toBe(1781524800);
});

it('does not hold a HeldClock, which would ask itself', function (): void {
    Clock::set(new HeldClock());

    expect(abs(Clock::time() - time()))->toBeLessThanOrEqual(1);
});
