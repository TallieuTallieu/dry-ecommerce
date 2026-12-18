<?php

declare(strict_types=1);

/*
 * Models: which class the package uses for an order, an order line, a
 * customer and an address, and the relations that follow. dry reads a
 * model's relations off its static `$special_fields`, so what use() writes
 * there is what dry will hydrate.
 */

use dry\orm\Model;
use dry\orm\special\Boolean;
use Tests\Support\AbstractProjectOrder;
use Tests\Support\ProjectAddress;
use Tests\Support\ProjectCustomer;
use Tests\Support\ProjectOrder;
use Tests\Support\ProjectOrderItem;
use Tnt\Ecommerce\Admin\LedgerPayment;
use Tnt\Ecommerce\Model\Address;
use Tnt\Ecommerce\Model\Coupon;
use Tnt\Ecommerce\Model\CouponRedemption;
use Tnt\Ecommerce\Model\Customer;
use Tnt\Ecommerce\Model\DiscountCode;
use Tnt\Ecommerce\Model\Models;
use Tnt\Ecommerce\Model\Order;
use Tnt\Ecommerce\Model\OrderItem;
use Tnt\Ecommerce\Model\OrderLogEntry;
use Tnt\Ecommerce\Model\PaymentEntry;
use Tnt\Ecommerce\UnsupportedModel;

afterEach(function (): void {
    Models::reset();
});

/**
 * Every map key set to the project's class.
 *
 * @return array<string, class-string>
 */
function projectModels(): array
{
    return [
        'order' => ProjectOrder::class,
        'order_item' => ProjectOrderItem::class,
        'customer' => ProjectCustomer::class,
        'address' => ProjectAddress::class,
    ];
}

/**
 * Every `$special_fields` the tests here read, by class.
 *
 * @return array<class-string, array<string, string>>
 */
function specialFields(): array
{
    $fields = [];

    foreach (
        [
            Model::class,
            Order::class,
            OrderItem::class,
            Customer::class,
            Address::class,
            PaymentEntry::class,
            LedgerPayment::class,
            CouponRedemption::class,
            OrderLogEntry::class,
            Coupon::class,
            ProjectOrder::class,
            ProjectOrderItem::class,
            ProjectCustomer::class,
            ProjectAddress::class,
        ]
        as $class
    ) {
        /** @var array<string, string> $value */
        $value = (new ReflectionProperty($class, 'special_fields'))->getValue();
        $fields[$class] = $value;
    }

    return $fields;
}

it('uses the package\'s own classes without a map', function (
    mixed $models
): void {
    $before = specialFields();

    Models::use($models);

    expect(Models::order())->toBe(Order::class);
    expect(Models::orderItem())->toBe(OrderItem::class);
    expect(Models::customer())->toBe(Customer::class);
    expect(Models::address())->toBe(Address::class);
    expect(Models::resolve(Order::class))->toBe(Order::class);
    expect(specialFields())->toBe($before);
})->with([[null], [[]]]);

it('answers the configured classes', function (): void {
    Models::use(projectModels());

    expect(Models::order())->toBe(ProjectOrder::class);
    expect(Models::orderItem())->toBe(ProjectOrderItem::class);
    expect(Models::customer())->toBe(ProjectCustomer::class);
    expect(Models::address())->toBe(ProjectAddress::class);
});

it('leaves any other class as it is', function (): void {
    Models::use(projectModels());

    expect(Models::resolve(PaymentEntry::class))->toBe(PaymentEntry::class);
    expect(Models::resolve(ProjectOrder::class))->toBe(ProjectOrder::class);
});

it('allows the package\'s own class', function (): void {
    $before = specialFields();

    Models::use(['order' => Order::class]);

    expect(Models::order())->toBe(Order::class);
    expect(specialFields())->toBe($before);
});

it('refuses a map it cannot use, and changes nothing', function (
    mixed $models,
    string $key
): void {
    Models::use(['address' => ProjectAddress::class]);
    $before = specialFields();

    try {
        Models::use($models);
        $thrown = null;
    } catch (UnsupportedModel $error) {
        $thrown = $error;
    }

    expect($thrown)->toBeInstanceOf(UnsupportedModel::class);
    expect($thrown?->getKey())->toBe($key);
    expect(Models::address())->toBe(ProjectAddress::class);
    expect(Models::order())->toBe(Order::class);
    expect(specialFields())->toBe($before);
})->with([
    'not an array' => [ProjectOrder::class, ''],
    'an unknown key' => [
        ['payment_entry' => ProjectOrder::class],
        'payment_entry',
    ],
    'a list' => [[ProjectOrder::class], '0'],
    'an empty value' => [['order' => ''], 'order'],
    'a value that is not a string' => [['order' => 12], 'order'],
    'a null value' => [['order' => null], 'order'],
    'a missing class' => [['order' => 'App\\Model\\NoSuchOrder'], 'order'],
    'not a subclass' => [['order' => ProjectCustomer::class], 'order'],
    'an abstract class' => [['order' => AbstractProjectOrder::class], 'order'],
    'a valid key before a bad one' => [
        ['order' => ProjectOrder::class, 'customer' => ProjectOrder::class],
        'customer',
    ],
]);

it('refuses a class that reads another table', function (
    string $class,
    string $constant
): void {
    expect(fn() => Models::use(['order' => $class]))->toThrow(
        UnsupportedModel::class,
        $constant
    );
    expect(Models::order())->toBe(Order::class);
})->with([
    'TABLE' => [
        (new class extends Order {
            const TABLE = 'project_order';
        })::class,
        'TABLE',
    ],
    'CONNECTION' => [
        (new class extends Order {
            const CONNECTION = 'archive';
        })::class,
        'CONNECTION',
    ],
    'DATABASE' => [
        (new class extends Order {
            const DATABASE = 'archive';
        })::class,
        'DATABASE',
    ],
]);

it(
    'points every package relation at the configured classes',
    function (): void {
        Models::use(projectModels());

        expect(Order::$special_fields)->toBe([
            'customer' => ProjectCustomer::class,
            'discount' => DiscountCode::class,
        ]);
        expect(OrderItem::$special_fields)->toBe([
            'order' => ProjectOrder::class,
            'parent' => ProjectOrderItem::class,
        ]);
        expect(Address::$special_fields)->toBe([
            'customer' => ProjectCustomer::class,
        ]);
        expect(PaymentEntry::$special_fields['order'])->toBe(
            ProjectOrder::class
        );
        expect(LedgerPayment::$special_fields['order'])->toBe(
            ProjectOrder::class
        );
        expect(CouponRedemption::$special_fields['order'])->toBe(
            ProjectOrder::class
        );
        expect(OrderLogEntry::$special_fields['order'])->toBe(
            ProjectOrder::class
        );
    }
);

it('reaches a subclass that keeps the package\'s relations', function (): void {
    Models::use(projectModels());

    expect(ProjectOrderItem::$special_fields['order'])->toBe(
        ProjectOrder::class
    );
    expect(ProjectAddress::$special_fields['customer'])->toBe(
        ProjectCustomer::class
    );
});

it(
    'merges the package\'s relations into a redeclared array',
    function (): void {
        Models::use(projectModels());

        // Its own key kept, the stale package class resolved, the relation it
        // never copied added.
        expect(ProjectOrder::$special_fields)->toBe([
            'is_test' => Boolean::class,
            'customer' => ProjectCustomer::class,
            'discount' => DiscountCode::class,
        ]);
    }
);

it(
    'does not merge a redeclaring subclass the map does not name',
    function (): void {
        Models::use(['customer' => ProjectCustomer::class]);

        expect(ProjectOrder::$special_fields)->toBe([
            'is_test' => Boolean::class,
            'customer' => Customer::class,
        ]);
    }
);

it('writes a customer\'s relations into no other model', function (): void {
    Models::use(projectModels());

    expect(ProjectCustomer::$special_fields)->toBe(['vip' => Boolean::class]);
    expect(Customer::$special_fields)->toBe([]);
    expect(Model::$special_fields)->toBe([]);
    expect(Coupon::$special_fields)->toBe([]);
});

it(
    'replaces an earlier map, and reset() restores every array',
    function (): void {
        $before = specialFields();

        Models::use(projectModels());
        Models::use(['order' => ProjectOrder::class]);

        expect(Models::customer())->toBe(Customer::class);
        expect(Order::$special_fields['customer'])->toBe(Customer::class);
        expect(ProjectOrder::$special_fields['customer'])->toBe(
            Customer::class
        );
        expect(OrderItem::$special_fields['order'])->toBe(ProjectOrder::class);
        expect(OrderItem::$special_fields['parent'])->toBe(OrderItem::class);

        Models::reset();

        expect(Models::order())->toBe(Order::class);
        expect(specialFields())->toBe($before);
    }
);

it('knows every model the package declares', function (): void {
    $listed = (new ReflectionClassConstant(
        Models::class,
        'PACKAGE_MODELS'
    ))->getValue();
    $declared = [];

    foreach (glob(__DIR__ . '/../../src/Model/*.php') ?: [] as $file) {
        $class = 'Tnt\\Ecommerce\\Model\\' . basename($file, '.php');

        if (is_subclass_of($class, Model::class)) {
            $declared[] = $class;
        }
    }

    expect($listed)->toEqualCanonicalizing($declared);
});
