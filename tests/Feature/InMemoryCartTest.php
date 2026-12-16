<?php

declare(strict_types=1);

/*
 * sc-12742: Cart::inMemory(), a cart of its own for a preview or a quote. The
 * container builds it, so a shop's own cart class comes back, with an
 * in-memory storage in place of the visitor's: its lines are its own and the
 * session is never read or written.
 */

use Oak\Config\Repository;
use Oak\Contracts\Config\RepositoryInterface;
use Oak\Contracts\Dispatcher\DispatcherInterface;
use Oak\Dispatcher\Dispatcher;
use Oak\Session\Session;
use Tests\Support\CountingSessionHandler;
use Tests\Support\FakeBuyable;
use Tests\Support\InMemoryOrderCart;
use Tests\Support\WebContainer;
use Tnt\Ecommerce\Cart\Cart;
use Tnt\Ecommerce\Contracts\CartInterface;
use Tnt\Ecommerce\EcommerceServiceProvider;

/**
 * A registered shop whose session has an id, so any read of it reaches the
 * handler.
 *
 * @param CountingSessionHandler $handler
 * @return WebContainer
 */
function shopWithCountedSession(CountingSessionHandler $handler): WebContainer
{
    $app = new WebContainer();

    $app->instance(RepositoryInterface::class, new Repository([]));
    $app->singleton(DispatcherInterface::class, Dispatcher::class);

    (new EcommerceServiceProvider())->register($app);

    $session = new Session('test', $handler);
    $session->setId('abc123');
    $app->instance(Session::class, $session);

    Oak\Facade::setContainer($app);

    return $app;
}

it('keeps its lines in memory, apart from every other cart', function (): void {
    shopWithCountedSession(new CountingSessionHandler());

    $cart = Cart::inMemory();
    $cart->add(new FakeBuyable('1', 1225), 2);

    expect($cart->items())->toHaveCount(1);
    expect($cart->getSubTotal())->toBe(2450);
    expect(Cart::inMemory()->items())->toBe([]);
});

it('never reads or writes the session', function (): void {
    $handler = new CountingSessionHandler();
    shopWithCountedSession($handler);

    $cart = Cart::inMemory();
    $cart->add(new FakeBuyable('1', 1225));
    $cart->getTotal();
    $cart->clear();

    expect($handler->calls)->toBe(0);
});

it('builds the cart class the shop binds', function (): void {
    $app = shopWithCountedSession(new CountingSessionHandler());
    $app->singleton(CartInterface::class, InMemoryOrderCart::class);

    expect(Cart::inMemory())->toBeInstanceOf(InMemoryOrderCart::class);
    expect(Cart::inMemory())->not->toBe(Cart::inMemory());
});
