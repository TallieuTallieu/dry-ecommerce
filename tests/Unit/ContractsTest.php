<?php

declare(strict_types=1);

/*
 * Smoke coverage for the package's public contracts.
 *
 * A cheap guard that the package's published surface stays published: an
 * interface renamed or moved without its consumers noticing shows up here
 * first. The behavioural coverage lives in CartTest and
 * FulfillmentAttributesTest.
 */

$contracts = [
    Tnt\Ecommerce\Contracts\AddressInterface::class,
    Tnt\Ecommerce\Contracts\AttributeStorageAwareInterface::class,
    Tnt\Ecommerce\Contracts\AttributeStorageInterface::class,
    Tnt\Ecommerce\Contracts\BuyableInterface::class,
    Tnt\Ecommerce\Contracts\CancelsPaymentInterface::class,
    Tnt\Ecommerce\Contracts\CartInterface::class,
    Tnt\Ecommerce\Contracts\CartItemInterface::class,
    Tnt\Ecommerce\Contracts\CartStorageInterface::class,
    Tnt\Ecommerce\Contracts\CouponInterface::class,
    Tnt\Ecommerce\Contracts\CustomerInterface::class,
    Tnt\Ecommerce\Contracts\DiscountableByCouponInterface::class,
    Tnt\Ecommerce\Contracts\DiscountableInterface::class,
    Tnt\Ecommerce\Contracts\FulfillmentInterface::class,
    Tnt\Ecommerce\Contracts\HasAddressesInterface::class,
    Tnt\Ecommerce\Contracts\HasStockInterface::class,
    Tnt\Ecommerce\Contracts\HasVariantsInterface::class,
    Tnt\Ecommerce\Contracts\HoldsVoucherInterface::class,
    Tnt\Ecommerce\Contracts\LedgerPortalInterface::class,
    Tnt\Ecommerce\Contracts\OrderInterface::class,
    Tnt\Ecommerce\Contracts\OrderItemInterface::class,
    Tnt\Ecommerce\Contracts\OrderReferenceInterface::class,
    Tnt\Ecommerce\Contracts\PaymentGatewayInterface::class,
    Tnt\Ecommerce\Contracts\PaymentInterface::class,
    Tnt\Ecommerce\Contracts\ReachesDeliveryInterface::class,
    Tnt\Ecommerce\Contracts\RedirectorInterface::class,
    Tnt\Ecommerce\Contracts\RefusesCouponInterface::class,
    Tnt\Ecommerce\Contracts\ResolvesPaymentIdInterface::class,
    Tnt\Ecommerce\Contracts\ShopInterface::class,
    Tnt\Ecommerce\Contracts\StockWorkerInterface::class,
    Tnt\Ecommerce\Contracts\SupplementsPaymentInterface::class,
    Tnt\Ecommerce\Contracts\TaxableInterface::class,
    Tnt\Ecommerce\Contracts\TaxRateInterface::class,
    Tnt\Ecommerce\Contracts\TestModeInterface::class,
    Tnt\Ecommerce\Contracts\TotalingInterface::class,
    Tnt\Ecommerce\Contracts\UserResolverInterface::class,
    Tnt\Ecommerce\Contracts\VariantInterface::class,
];

it('autoloads every public contract', function (string $contract): void {
    expect(interface_exists($contract))->toBeTrue();
})->with($contracts);

it('lists every interface in src/Contracts', function () use (
    $contracts
): void {
    // So a new contract can't be left off the list above.
    $files = array_map(
        static fn(string $file): string => 'Tnt\\Ecommerce\\Contracts\\' .
            basename($file, '.php'),
        glob(__DIR__ . '/../../src/Contracts/*.php') ?: []
    );

    expect($contracts)->toEqualCanonicalizing($files);
});

it('keeps test mode optional for a gateway', function (): void {
    // A shop asks for it with instanceof; NullPayment moves no money but is
    // no provider's test environment.
    expect(
        is_a(
            Tnt\Ecommerce\Contracts\PaymentGatewayInterface::class,
            Tnt\Ecommerce\Contracts\TestModeInterface::class,
            true
        )
    )->toBeFalse();
    expect(new Tnt\Ecommerce\Payment\NullPayment())->not->toBeInstanceOf(
        Tnt\Ecommerce\Contracts\TestModeInterface::class
    );
});

it('autoloads the money helper', function (): void {
    expect(class_exists(Tnt\Ecommerce\Money::class))->toBeTrue();
});

it('autoloads every published exception', function (string $class): void {
    // Published surface as much as the contracts are: a caller catches these
    // by name, so renaming one silently is the same kind of break.
    expect(class_exists($class))->toBeTrue();
    expect(is_a($class, InvalidArgumentException::class, true))->toBeTrue();
})->with([
    Tnt\Ecommerce\AmountTooLarge::class,
    Tnt\Ecommerce\CouponCodeRefused::class,
    Tnt\Ecommerce\CouponTakesNothing::class,
    Tnt\Ecommerce\NotAnAddressType::class,
    Tnt\Ecommerce\NotAnAmount::class,
    Tnt\Ecommerce\NotAPercentage::class,
    Tnt\Ecommerce\UnsupportedRate::class,
]);

it('autoloads the two kinds of address', function (string $class): void {
    // Both implement AddressInterface and the difference between them is the
    // subject of sc-11172: Address is a row in an editable book, FrozenAddress
    // is the copy an order took and is the only one safe on an invoice.
    expect(class_exists($class))->toBeTrue();
    expect(
        is_a($class, Tnt\Ecommerce\Contracts\AddressInterface::class, true)
    )->toBeTrue();
})->with([
    Tnt\Ecommerce\Address\FrozenAddress::class,
    Tnt\Ecommerce\Model\Address::class,
]);

it('publishes the address type as an enum', function (): void {
    expect(enum_exists(Tnt\Ecommerce\Address\AddressType::class))->toBeTrue();
});

it('publishes the coupon type and refusal as enums', function (
    string $enum
): void {
    expect(enum_exists($enum))->toBeTrue();
})->with([
    Tnt\Ecommerce\Discount\CouponType::class,
    Tnt\Ecommerce\Discount\CouponRefusal::class,
]);
