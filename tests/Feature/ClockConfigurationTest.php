<?php

declare(strict_types=1);

/*
 * What the provider makes of the clock and `ecommerce.timezone`: the wall
 * clock bound for every service that asks, a clock a shop binds instead
 * reaching the services the container builds and, on boot, Clock for the
 * models, and the configured timezone
 * — or PHP's, when there is none worth using — on Clock for the models.
 */

use Oak\Config\Repository;
use Oak\Contracts\Config\RepositoryInterface;
use Oak\Contracts\Dispatcher\DispatcherInterface;
use Oak\Dispatcher\Dispatcher;
use Psr\Clock\ClockInterface;
use Tests\Support\WebContainer;
use Tnt\Ecommerce\Clock\Clock;
use Tnt\Ecommerce\Clock\FrozenClock;
use Tnt\Ecommerce\Clock\SystemClock;
use Tnt\Ecommerce\Contracts\OrderReferenceInterface;
use Tnt\Ecommerce\EcommerceServiceProvider;
use Tnt\Ecommerce\Order\YearlyOrderReference;

afterEach(function (): void {
    Clock::set(null);
    Clock::setTimezone(null);
});

/**
 * A container registered against one shop's `ecommerce` configuration.
 *
 * @param array<string, mixed> $ecommerce
 * @return WebContainer
 */
function shopWithClockConfig(array $ecommerce): WebContainer
{
    $app = new WebContainer();

    $app->instance(
        RepositoryInterface::class,
        new Repository(['ecommerce' => $ecommerce])
    );

    (new EcommerceServiceProvider())->register($app);

    return $app;
}

it('binds the wall clock', function (): void {
    expect(shopWithClockConfig([])->get(ClockInterface::class))->toBeInstanceOf(
        SystemClock::class
    );
});

it('hands a bound clock to the services it builds', function (): void {
    $app = shopWithClockConfig([
        'order_reference' => YearlyOrderReference::class,
    ]);

    $app->instance(
        ClockInterface::class,
        new FrozenClock(new DateTimeImmutable('2031-06-15 12:00:00'))
    );

    // year() is protected: what reference() would print, without the
    // counter's database.
    $built = $app->get(OrderReferenceInterface::class);
    $year = (new ReflectionMethod(YearlyOrderReference::class, 'year'))->invoke(
        $built
    );

    expect($built)->toBeInstanceOf(YearlyOrderReference::class);
    expect($year)->toBe(2031);
});

it('hands a clock bound after register() to Clock on boot', function (): void {
    $app = shopWithClockConfig([]);
    $app->singleton(DispatcherInterface::class, Dispatcher::class);

    // A shop's own binding, after the package's provider registered.
    $clock = new FrozenClock(new DateTimeImmutable('2031-06-15 12:00:00'));
    $app->instance(ClockInterface::class, $clock);

    (new EcommerceServiceProvider())->boot($app);

    expect(Clock::now())->toBe($clock->now());
});

it('counts shop-days in the configured timezone', function (): void {
    shopWithClockConfig(['timezone' => 'Pacific/Auckland']);

    expect(Clock::timezone()->getName())->toBe('Pacific/Auckland');
});

it("falls back to PHP's timezone", function (array $ecommerce): void {
    Clock::setTimezone(new DateTimeZone('Pacific/Auckland'));

    shopWithClockConfig($ecommerce);

    expect(Clock::timezone()->getName())->toBe(date_default_timezone_get());
})->with([
    'unset' => [[]],
    'empty' => [['timezone' => '']],
    'not a timezone' => [['timezone' => 'Mars/Olympus_Mons']],
    'not a string' => [['timezone' => 2]],
]);
