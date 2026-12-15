<?php

declare(strict_types=1);

/*
 * Two things a storage of a project's own needed to copy the package's for:
 * claiming the cart's order compare-and-set, so of two requests placing one
 * cart only one links its order; and a second cart beside the first, under a
 * session key or cookie name of its own. The row storages' claim is one SQL
 * statement; here its two seams answer from a CartTable (ClaimsInCartTable),
 * and everything around them is production code.
 */

use Oak\Session\Session;
use Tests\Support\CartTable;
use Tests\Support\FakeCookie;
use Tests\Support\InMemoryCart;
use Tests\Support\InMemoryCookieCartStorage;
use Tests\Support\InMemorySessionCartStorage;
use Tnt\Ecommerce\Cart\CookieCartStorage;
use Tnt\Ecommerce\Cart\InMemoryCartStorage;
use Tnt\Ecommerce\Cart\SessionCartStorage;
use Tnt\Ecommerce\Contracts\CartStorageInterface;
use Tnt\Ecommerce\Model\Cart as CartModel;

/**
 * One of the storages the package ships, with a cart row already there.
 *
 * @param string $kind
 * @return CartStorageInterface
 */
function claimingStorage(string $kind): CartStorageInterface
{
    $storage = match ($kind) {
        'in memory' => new InMemoryCartStorage(),
        'session' => new InMemorySessionCartStorage(
            new Session('test', new SessionHandler()),
            new CartTable()
        ),
        'cookie' => new InMemoryCookieCartStorage(
            new FakeCookie(),
            30,
            new CartTable()
        ),
        default => throw new LogicException($kind),
    };

    $storage->setFulfillmentId('pickup');

    return $storage;
}

it('claims a cart pointing at nothing', function (string $kind): void {
    $storage = claimingStorage($kind);

    expect($storage->claimOrderId(7, null))->toBe(7);
    expect($storage->getOrderId())->toBe(7);
})->with(['in memory', 'session', 'cookie']);

it('refuses a claim when another order got there first', function (
    string $kind
): void {
    $storage = claimingStorage($kind);

    // Both requests read "no order"; the first one claims.
    expect($storage->claimOrderId(7, null))->toBe(7);

    // The second sees who won, and the cart keeps pointing there.
    expect($storage->claimOrderId(8, null))->toBe(7);
    expect($storage->getOrderId())->toBe(7);
})->with(['in memory', 'session', 'cookie']);

it('moves a claim on from the order the caller read', function (
    string $kind
): void {
    $storage = claimingStorage($kind);
    $storage->setOrderId(7);

    expect($storage->claimOrderId(8, 6))->toBe(7);
    expect($storage->claimOrderId(8, 7))->toBe(8);
    expect($storage->getOrderId())->toBe(8);
})->with(['in memory', 'session', 'cookie']);

it('claims nothing without a cart row', function (): void {
    $storage = new InMemoryCookieCartStorage(
        new FakeCookie(),
        30,
        ($table = new CartTable())
    );

    expect($storage->claimOrderId(7, null))->toBeNull();
    expect($table->rows)->toBe([]);
});

it('never claims a released cart', function (): void {
    $table = new CartTable();
    $storage = new InMemoryCookieCartStorage(new FakeCookie(), 30, $table);
    $storage->setOrderId(7);
    $table->only()->deleted = 1781524800;

    expect($storage->claimOrderId(8, 7))->toBeNull();
    expect($table->only()->order)->toBe(7);
});

it('keeps a second session cart under its own key', function (): void {
    $session = new Session('test', new SessionHandler());

    // The webshop's cart id, which the second cart must neither read nor
    // overwrite.
    $session->set(SessionCartStorage::SESSION_KEY, 5);

    $kassa = new class ($session, new CartTable()) extends
        InMemorySessionCartStorage
    {
        public const SESSION_KEY = 'kassa_cart';
    };

    // Reading key `cart` would look row 5 up; `kassa_cart` holds nothing.
    expect($kassa->getOrderId())->toBeNull();

    $kassa->setFulfillmentId('pickup');

    expect($session->get('kassa_cart'))->toBe(1);
    expect($session->get(SessionCartStorage::SESSION_KEY))->toBe(5);

    $kassa->clear();

    expect($session->get('kassa_cart'))->toBeNull();
    expect($session->get(SessionCartStorage::SESSION_KEY))->toBe(5);
});

it('keeps a second cookie cart under its own name', function (): void {
    $table = new CartTable();
    $cookie = new FakeCookie();

    $second = new class ($cookie, 30, $table) extends CookieCartStorage {
        public const COOKIE_NAME = 'kassa_cart';

        public function __construct(
            FakeCookie $cookie,
            int $days,
            private readonly CartTable $table
        ) {
            parent::__construct($cookie, $days);
        }

        protected function loadByToken(string $token): ?CartModel
        {
            return $this->table->byToken($token);
        }

        protected function newCartRow(): CartModel
        {
            return new InMemoryCart($this->table);
        }
    };

    $second->setFulfillmentId('pickup');

    $token = $cookie->get('kassa_cart');

    expect($token)->toBe($table->only()->token);
    expect($cookie->has(CookieCartStorage::COOKIE_NAME))->toBeFalse();

    // A later request finds the row by the second cookie's token.
    $again = new $second($cookie, 30, $table);

    expect($again->getFulfillmentId())->toBe('pickup');
});
