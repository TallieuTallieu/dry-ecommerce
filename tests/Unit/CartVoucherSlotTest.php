<?php

declare(strict_types=1);

/*
 * The voucher's slot on the shipped storages: beside the discount, never in
 * its place, and gone with the cart.
 */

use Oak\Session\Session;
use Tests\Support\CartTable;
use Tests\Support\FakeCookie;
use Tests\Support\FakeDiscountCode;
use Tests\Support\InMemoryCookieCartStorage;
use Tests\Support\InMemorySessionCartStorage;
use Tnt\Ecommerce\Cart\InMemoryCartStorage;
use Tnt\Ecommerce\Contracts\CartStorageInterface;
use Tnt\Ecommerce\Contracts\HoldsVoucherInterface;

/**
 * @param string $kind
 * @return CartStorageInterface&HoldsVoucherInterface
 */
function voucherStorage(
    string $kind
): CartStorageInterface&HoldsVoucherInterface {
    return match ($kind) {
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
}

it('holds a voucher beside the discount', function (string $kind): void {
    $storage = voucherStorage($kind);
    $discount = FakeDiscountCode::withoutCoupon();
    $voucher = FakeDiscountCode::withoutCoupon();

    expect($storage->getVoucher())->toBeNull();

    $storage->setDiscount($discount);
    $storage->setVoucher($voucher);

    expect($storage->getDiscount())->toBe($discount);
    expect($storage->getVoucher())->toBe($voucher);

    $storage->setVoucher(null);

    expect($storage->getVoucher())->toBeNull();
    expect($storage->getDiscount())->toBe($discount);
})->with(['in memory', 'session', 'cookie']);

it('forgets the voucher with the cart', function (): void {
    $storage = new InMemoryCartStorage();
    $storage->setVoucher(FakeDiscountCode::withoutCoupon());

    $storage->clear();

    expect($storage->getVoucher())->toBeNull();
});
