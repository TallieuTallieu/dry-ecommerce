<?php

declare(strict_types=1);

namespace Tnt\Ecommerce\Model;

use dry\orm\Model;
use ReflectionClass;
use ReflectionProperty;
use Tnt\Ecommerce\UnsupportedModel;

/**
 * Which class the package builds and loads for an order, an order line, a
 * customer and an address: its own, or a project's subclass named in
 * `ecommerce.models`. The service provider fills it while it registers.
 *
 * dry reads a model's relations straight off its static `$special_fields`,
 * so {@see use()} rewrites those arrays in place: every package relation
 * that names one of the four models names the project's class instead. A
 * project class that declares its own `$special_fields` gets the package's
 * relations merged into it, its own keys first. {@see reset()} puts every
 * array back. See docs/orders.md#a-projects-own-models.
 */
final class Models
{
    /**
     * The `ecommerce.models` keys, and the package model each replaces.
     */
    public const KEYS = [
        'order' => Order::class,
        'order_item' => OrderItem::class,
        'customer' => Customer::class,
        'address' => Address::class,
    ];

    /**
     * Every package model, whose relations {@see use()} rewrites. One that
     * inherits dry's `$special_fields` instead of declaring its own is
     * skipped: writing it would write every model's.
     */
    private const PACKAGE_MODELS = [
        Address::class,
        Cart::class,
        CartItem::class,
        Coupon::class,
        CouponRedemption::class,
        Customer::class,
        DiscountCode::class,
        Order::class,
        OrderItem::class,
        OrderLogEntry::class,
        PaymentEntry::class,
        Stock::class,
        StockItem::class,
    ];

    /**
     * Package model => the class built in its place.
     *
     * @var array<class-string<Model>, class-string<Model>>
     */
    private static array $map = [];

    /**
     * Each `$special_fields` as it was before the first write, by the class
     * that declares it.
     *
     * @var array<class-string<Model>, array<string, string>>
     */
    private static array $snapshots = [];

    /**
     * The class built and loaded as an order.
     *
     * @return class-string<Order>
     */
    public static function order(): string
    {
        return self::resolve(Order::class);
    }

    /**
     * The class built and loaded as an order line.
     *
     * @return class-string<OrderItem>
     */
    public static function orderItem(): string
    {
        return self::resolve(OrderItem::class);
    }

    /**
     * The class built and loaded as a customer.
     *
     * @return class-string<Customer>
     */
    public static function customer(): string
    {
        return self::resolve(Customer::class);
    }

    /**
     * The class built and loaded as an address.
     *
     * @return class-string<Address>
     */
    public static function address(): string
    {
        return self::resolve(Address::class);
    }

    /**
     * The class configured in place of a package model; any other class,
     * a project's own included, as it is.
     *
     * @template T of object
     * @param class-string<T> $class
     * @return class-string<T>
     */
    public static function resolve(string $class): string
    {
        /** @var class-string<T> */
        return self::$map[$class] ?? $class;
    }

    /**
     * Build these classes in place of the package's, and point every
     * relation at them. Replaces what an earlier call set. Null or an empty
     * array sets nothing. The whole map is checked before anything changes.
     *
     * @param mixed $models `ecommerce.models`: key => class name.
     * @return void
     *
     * @throws UnsupportedModel When the map names something the package
     *                          cannot use.
     */
    public static function use(mixed $models): void
    {
        $map = self::validated($models);

        self::reset();

        if ($map === []) {
            return;
        }

        self::$map = $map;

        foreach (self::PACKAGE_MODELS as $model) {
            if (self::declares($model)) {
                self::write($model, self::resolved(self::snapshot($model)));
            }
        }

        foreach ($map as $package => $class) {
            $declaring = self::declaringClass($class);

            // A project class between the package's and dry's is the one
            // place left: the package's own was written above.
            if (
                $declaring === $package ||
                $declaring === Model::class ||
                !is_subclass_of($declaring, $package)
            ) {
                continue;
            }

            self::write(
                $declaring,
                self::resolved(self::snapshot($declaring)) +
                    self::resolved(self::snapshot($package))
            );
        }
    }

    /**
     * Back to the package's own classes, every `$special_fields` as it was.
     *
     * @return void
     */
    public static function reset(): void
    {
        foreach (self::$snapshots as $class => $fields) {
            self::write($class, $fields);
        }

        self::$snapshots = [];
        self::$map = [];
    }

    /**
     * The map, checked: package model => class.
     *
     * @param mixed $models
     * @return array<class-string<Model>, class-string<Model>>
     *
     * @throws UnsupportedModel
     */
    private static function validated(mixed $models): array
    {
        if ($models === null) {
            return [];
        }

        if (!is_array($models)) {
            throw UnsupportedModel::notAMap($models);
        }

        $map = [];

        foreach ($models as $key => $class) {
            if (!is_string($key) || !isset(self::KEYS[$key])) {
                throw UnsupportedModel::unknownKey(
                    $key,
                    array_keys(self::KEYS)
                );
            }

            $package = self::KEYS[$key];

            if (!is_string($class) || $class === '') {
                throw UnsupportedModel::notAClassName($key, $class);
            }

            if (!class_exists($class)) {
                throw UnsupportedModel::missing($key, $class);
            }

            if (!is_a($class, $package, true)) {
                throw UnsupportedModel::notAModelOf($key, $class, $package);
            }

            $reflection = new ReflectionClass($class);

            if (!$reflection->isInstantiable()) {
                throw UnsupportedModel::notInstantiable($key, $class);
            }

            foreach (['TABLE', 'CONNECTION', 'DATABASE'] as $constant) {
                if (
                    $reflection->getConstant($constant) !==
                    (new ReflectionClass($package))->getConstant($constant)
                ) {
                    throw UnsupportedModel::otherTable(
                        $key,
                        $class,
                        $package,
                        $constant
                    );
                }
            }

            if ($class !== $package) {
                $map[$package] = $class;
            }
        }

        return $map;
    }

    /**
     * Whether a class declares `$special_fields` itself, rather than
     * sharing a parent's.
     *
     * @param class-string<Model> $class
     * @return bool
     */
    private static function declares(string $class): bool
    {
        return self::declaringClass($class) === $class;
    }

    /**
     * The class whose `$special_fields` a class reads: itself, or the
     * parent it inherits them from.
     *
     * @param class-string<Model> $class
     * @return class-string
     */
    private static function declaringClass(string $class): string
    {
        return (new ReflectionProperty($class, 'special_fields'))
            ->getDeclaringClass()
            ->getName();
    }

    /**
     * A class's `$special_fields` as it was before the first write.
     *
     * @param class-string<Model> $class
     * @return array<string, string>
     */
    private static function snapshot(string $class): array
    {
        if (!isset(self::$snapshots[$class])) {
            /** @var array<string, string> $fields */
            $fields = (new ReflectionProperty(
                $class,
                'special_fields'
            ))->getValue();
            self::$snapshots[$class] = $fields;
        }

        return self::$snapshots[$class];
    }

    /**
     * Relations with every package model swapped for its configured class.
     *
     * @param array<string, string> $fields
     * @return array<string, string>
     */
    private static function resolved(array $fields): array
    {
        return array_map(
            static fn(string $class): string => self::$map[$class] ?? $class,
            $fields
        );
    }

    /**
     * @param class-string<Model> $class
     * @param array<string, string> $fields
     * @return void
     */
    private static function write(string $class, array $fields): void
    {
        (new ReflectionProperty($class, 'special_fields'))->setValue(
            null,
            $fields
        );
    }
}
