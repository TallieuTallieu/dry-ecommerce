<?php

declare(strict_types=1);

/*
 * sc-12742: Shop::ledger() hands out the container's payment ledger, the one
 * a shop would otherwise fetch with `$app->get(PaymentLedger::class)`.
 */

use Oak\Config\Repository;
use Oak\Contracts\Config\RepositoryInterface;
use Oak\Contracts\Dispatcher\DispatcherInterface;
use Oak\Dispatcher\Dispatcher;
use Tests\Support\WebContainer;
use Tnt\Ecommerce\EcommerceServiceProvider;
use Tnt\Ecommerce\Facade\Shop;
use Tnt\Ecommerce\Payment\PaymentLedger;

it('returns the ledger the container holds', function (): void {
    $app = new WebContainer();
    $app->instance(RepositoryInterface::class, new Repository([]));
    $app->singleton(DispatcherInterface::class, Dispatcher::class);

    (new EcommerceServiceProvider())->register($app);

    Oak\Facade::setContainer($app);

    expect(Shop::ledger())->toBe($app->get(PaymentLedger::class));
    expect(Shop::ledger())->toBe(Shop::ledger());
});
