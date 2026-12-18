<?php

namespace Tnt\Ecommerce;

use DateTimeZone;
use dry\admin\Module;
use dry\admin\Portal;
use Oak\Contracts\Config\RepositoryInterface;
use Oak\Contracts\Console\KernelInterface;
use Oak\Contracts\Container\ContainerInterface;
use Oak\Contracts\Logger\LoggerInterface;
use Oak\Migration\MigrationManager;
use Oak\Migration\Migrator;
use Oak\ServiceProvider;
use Psr\Clock\ClockInterface;
use Tnt\Ecommerce\Account\GuestUserResolver;
use Tnt\Ecommerce\Admin\LedgerManager;
use Tnt\Ecommerce\Cart\Cart;
use Tnt\Ecommerce\Cart\CartLifetime;
use Tnt\Ecommerce\Cart\CookieCartStorage;
use Tnt\Ecommerce\Cart\SessionCartStorage;
use Tnt\Ecommerce\Clock\Clock;
use Tnt\Ecommerce\Clock\SystemClock;
use Tnt\Ecommerce\Console\FillOrderBalancesCommand;
use Tnt\Ecommerce\Console\FillOrderLineFiguresCommand;
use Tnt\Ecommerce\Console\FillOrderUuidsCommand;
use Tnt\Ecommerce\Console\ReapDraftsCommand;
use Tnt\Ecommerce\Contracts\AttributeStorageInterface;
use Tnt\Ecommerce\Contracts\CartInterface;
use Tnt\Ecommerce\Contracts\CartStorageInterface;
use Tnt\Ecommerce\Contracts\LedgerPortalInterface;
use Tnt\Ecommerce\Contracts\OrderReferenceInterface;
use Tnt\Ecommerce\Contracts\PaymentGatewayInterface;
use Tnt\Ecommerce\Contracts\PaymentInterface;
use Tnt\Ecommerce\Contracts\RedirectorInterface;
use Tnt\Ecommerce\Contracts\ShopInterface;
use Tnt\Ecommerce\Contracts\UserResolverInterface;
use Tnt\Ecommerce\Events\OrderEvents;
use Tnt\Ecommerce\Fulfillment\CartAttributeStorage;
use Tnt\Ecommerce\Model\Models;
use Tnt\Ecommerce\Order\OrderLock;
use Tnt\Ecommerce\Order\OrderLog;
use Tnt\Ecommerce\Order\RandomOrderReference;
use Tnt\Ecommerce\Payment\HttpRedirector;
use Tnt\Ecommerce\Payment\NullPayment;
use Tnt\Ecommerce\Payment\PaymentLedger;
use Tnt\Ecommerce\Revisions\AddBalanceToOrderTable;
use Tnt\Ecommerce\Revisions\AddBoxToAddresses;
use Tnt\Ecommerce\Revisions\AddCanceledAtToOrderTable;
use Tnt\Ecommerce\Revisions\AddCartLifecycleColumns;
use Tnt\Ecommerce\Revisions\AddCouponToPaymentEntry;
use Tnt\Ecommerce\Revisions\AddDeliveryVatAndDiscountPercentageToOrderTable;
use Tnt\Ecommerce\Revisions\AddFulfillmentAttributesToOrderTable;
use Tnt\Ecommerce\Revisions\AddFulfillmentReductionToOrderTable;
use Tnt\Ecommerce\Revisions\AddIndexesToEcommerceTables;
use Tnt\Ecommerce\Revisions\AddOptionsToLineTables;
use Tnt\Ecommerce\Revisions\AddOrderDetailColumns;
use Tnt\Ecommerce\Revisions\AddOrderLineIndexes;
use Tnt\Ecommerce\Revisions\AddOrderStateColumn;
use Tnt\Ecommerce\Revisions\AddParentToLineTables;
use Tnt\Ecommerce\Revisions\AddPaymentMethodToPaymentEntry;
use Tnt\Ecommerce\Revisions\AddReductionAndTitleToOrderItemTable;
use Tnt\Ecommerce\Revisions\AddUuidToOrderTable;
use Tnt\Ecommerce\Revisions\AddVariantToLineTables;
use Tnt\Ecommerce\Revisions\AddVatPercentageToOrderItem;
use Tnt\Ecommerce\Revisions\AddVoucherToCartTable;
use Tnt\Ecommerce\Revisions\CreateAddressTable;
use Tnt\Ecommerce\Revisions\CreateCartItemTable;
use Tnt\Ecommerce\Revisions\CreateCartTable;
use Tnt\Ecommerce\Revisions\CreateCouponRedemptionTable;
use Tnt\Ecommerce\Revisions\CreateCouponTable;
use Tnt\Ecommerce\Revisions\CreateCustomerTable;
use Tnt\Ecommerce\Revisions\CreateDiscountCodeTable;
use Tnt\Ecommerce\Revisions\CreateFulfillmentMethodTable;
use Tnt\Ecommerce\Revisions\CreateOrderItemTable;
use Tnt\Ecommerce\Revisions\CreateOrderLogTable;
use Tnt\Ecommerce\Revisions\CreateOrderTable;
use Tnt\Ecommerce\Revisions\CreateOrderSequenceTable;
use Tnt\Ecommerce\Revisions\CreatePaymentEntryTable;
use Tnt\Ecommerce\Revisions\CreateStockItemTable;
use Tnt\Ecommerce\Revisions\CreateStockTable;
use Tnt\Ecommerce\Revisions\DropAddressNameColumns;
use Tnt\Ecommerce\Revisions\MakeCustomerUserUnique;
use Tnt\Ecommerce\Revisions\MakeDiscountCodeUnique;
use Tnt\Ecommerce\Revisions\MakeOrderCustomerNullable;
use Tnt\Ecommerce\Revisions\MakeOrderBalanceNotNull;
use Tnt\Ecommerce\Revisions\MakeOrderPlacementColumnsNullable;
use Tnt\Ecommerce\Revisions\MakeOrderStateDefaultDraft;
use Tnt\Ecommerce\Shop\Shop;
use Tnt\Ecommerce\Tax\PriceConvention;
use Tnt\Ecommerce\Tax\TaxPolicy;

class EcommerceServiceProvider extends ServiceProvider
{
    public function boot(ContainerInterface $app)
    {
        // The models, and services built without a clock, read Clock: hand
        // it the bound clock — a shop's own, if it bound one after us.
        /** @var ClockInterface $clock */
        $clock = $app->get(ClockInterface::class);
        Clock::set($clock);

        if ($app->isRunningInConsole()) {
            // getWith() answers plain `object`; narrow before calling on it.
            /** @var Migrator $migrator */
            $migrator = $app->getWith(Migrator::class, [
                'name' => 'ecommerce',
            ]);

            $migrator->setRevisions([
                CreateCustomerTable::class,
                CreateDiscountCodeTable::class,
                CreateFulfillmentMethodTable::class,
                CreateOrderTable::class,
                CreateOrderItemTable::class,
                CreateCartTable::class,
                CreateCartItemTable::class,
                CreateStockTable::class,
                CreateStockItemTable::class,

                // Append only, never insert: Oak's migrator counts revisions
                // run rather than remembering which, so reordering makes an
                // existing shop run the wrong statement.
                CreateAddressTable::class,
                AddFulfillmentAttributesToOrderTable::class,
                AddOptionsToLineTables::class,
                DropAddressNameColumns::class,
                MakeOrderCustomerNullable::class,
                AddOrderStateColumn::class,
                AddCartLifecycleColumns::class,
                AddIndexesToEcommerceTables::class,
                MakeOrderPlacementColumnsNullable::class,
                MakeCustomerUserUnique::class,
                AddOrderLineIndexes::class,
                AddParentToLineTables::class,
                AddBoxToAddresses::class,
                CreatePaymentEntryTable::class,
                AddVariantToLineTables::class,
                AddVatPercentageToOrderItem::class,
                AddPaymentMethodToPaymentEntry::class,
                AddUuidToOrderTable::class,
                CreateOrderSequenceTable::class,
                CreateCouponTable::class,
                CreateCouponRedemptionTable::class,
                MakeDiscountCodeUnique::class,
                AddFulfillmentReductionToOrderTable::class,
                AddBalanceToOrderTable::class,
                MakeOrderStateDefaultDraft::class,
                MakeOrderBalanceNotNull::class,
                AddOrderDetailColumns::class,
                AddCanceledAtToOrderTable::class,
                AddReductionAndTitleToOrderItemTable::class,
                AddDeliveryVatAndDiscountPercentageToOrderTable::class,
                CreateOrderLogTable::class,
                AddVoucherToCartTable::class,
                AddCouponToPaymentEntry::class,
            ]);

            /** @var MigrationManager $manager */
            $manager = $app->get(MigrationManager::class);
            $manager->addMigrator($migrator);

            // getWith()/get() answer plain `object`; narrow before calling.
            /** @var KernelInterface $kernel */
            $kernel = $app->get(KernelInterface::class);
            $kernel->registerCommand(ReapDraftsCommand::class);
            $kernel->registerCommand(FillOrderUuidsCommand::class);
            $kernel->registerCommand(FillOrderBalancesCommand::class);
            $kernel->registerCommand(FillOrderLineFiguresCommand::class);
        }
    }

    public function register(ContainerInterface $app)
    {
        // ContainerInterface::get() answers plain `object`; narrow once here.
        /** @var RepositoryInterface $config */
        $config = $app->get(RepositoryInterface::class);

        // What "now" is for every service that asks; a test binds a
        // FrozenClock. The models read Clock, pointed at this binding in
        // boot(), which also carries the shop's timezone — a shop-day (an
        // order number's year, a coupon's last day) is counted in it.
        $app->singleton(ClockInterface::class, SystemClock::class);
        Clock::setTimezone(self::configuredTimezone($config));

        // The classes built and loaded as an order, an order line, a
        // customer and an address: a project's subclasses, or the package's
        // own. Unlike the settings below, a bad value throws here: a
        // half-applied map would load the wrong class without a word. See
        // docs/orders.md#a-projects-own-models.
        Models::use($config->get('ecommerce.models'));

        // Singletons: a second instance of either would be a diverging copy
        // of per-request state. The attributes live on the cart row through
        // whichever cart storage is bound below; SessionAttributeStorage
        // still exists for shops that bind it back themselves.
        $app->singleton(
            AttributeStorageInterface::class,
            CartAttributeStorage::class
        );

        // With a lifetime configured the cart lives in a cookie of its own
        // and survives the session; without one, today's session-backed
        // behaviour. Same fallback style as the tax policy below: an unset
        // or unusable value changes nothing.
        $lifetime = CartLifetime::days($config);

        if ($lifetime !== null) {
            $app->singleton(
                CartStorageInterface::class,
                CookieCartStorage::class
            );
            $app->whenAsksGive(
                CookieCartStorage::class,
                'lifetimeDays',
                $lifetime
            );
        } else {
            $app->singleton(
                CartStorageInterface::class,
                SessionCartStorage::class
            );
        }

        $app->singleton(ShopInterface::class, Shop::class);

        // What order_id looks like. The default is the row id and ten random
        // characters; a shop with its own numbering names a class. See
        // docs/orders.md#the-order-reference.
        $app->singleton(
            OrderReferenceInterface::class,
            self::configuredClass(
                $config,
                'ecommerce.order_reference',
                RandomOrderReference::class
            )
        );

        $app->singleton(CartInterface::class, Cart::class);

        // Cart::inMemory() builds a cart off the container itself. Oak's
        // console provider binds it the same way; not every shop has that.
        if (!$app->has(ContainerInterface::class)) {
            $app->instance(ContainerInterface::class, $app);
        }

        if ($app->isRunningInConsole()) {
            $app->set(ReapDraftsCommand::class, ReapDraftsCommand::class);
            $app->set(
                FillOrderUuidsCommand::class,
                FillOrderUuidsCommand::class
            );
            $app->set(
                FillOrderBalancesCommand::class,
                FillOrderBalancesCommand::class
            );
            $app->set(
                FillOrderLineFiguresCommand::class,
                FillOrderLineFiguresCommand::class
            );
        }

        $gateway = self::configuredClass(
            $config,
            'ecommerce.payment',
            NullPayment::class
        );

        $app->singleton(PaymentInterface::class, $gateway);

        // The webhook handler asks for the richer contract by name, so a
        // gateway that implements it is bound under that name too — and a
        // shop on a synchronous gateway fails to resolve PaymentWebhook
        // loudly instead of half-working.
        if (is_subclass_of($gateway, PaymentGatewayInterface::class)) {
            $app->singleton(PaymentGatewayInterface::class, $gateway);
        }

        // Where place() sends the visitor after a PaymentRedirect. A seam
        // rather than a direct call to dry's Response so place() can run in
        // a test without exiting.
        $app->singleton(RedirectorInterface::class, HttpRedirector::class);

        // The one writer of the payment ledger and of payment_status. Built
        // with the gateway bound above, which abandon() asks to withdraw an
        // attempt.
        $app->singleton(PaymentLedger::class, PaymentLedger::class);

        // The one sender of the order events, with the package's own
        // reactions. A singleton: OrderLock and every writer share its queue.
        $app->singleton(OrderEvents::class, OrderEvents::class);

        // A singleton: run() counts its nesting, and a second instance
        // would open a second transaction inside the first.
        $app->singleton(OrderLock::class, OrderLock::class);

        // The order log. The table is always there; the package writes its
        // own lines only once `ecommerce.order_log` is true. Its logger is
        // built only to report a failure: every order event resolves the
        // log, and a logger that cannot be built must not stop one. See
        // docs/order-log.md.
        $app->singleton(
            OrderLog::class,
            static fn(): OrderLog => new OrderLog(
                $config->get('ecommerce.order_log') === true,
                static fn(): ?LoggerInterface => $app->has(
                    LoggerInterface::class
                )
                    ? self::logger($app)
                    : null
            )
        );

        // Who is signed in. The default answers "nobody" — correct for a shop
        // with no accounts.
        $app->singleton(
            UserResolverInterface::class,
            self::configuredClass(
                $config,
                'ecommerce.user_resolver',
                GuestUserResolver::class
            )
        );

        // How the shop taxes. Both defaults leave an existing shop's totals
        // where they were: inclusive prices, delivery at 0%.
        $app->singleton(TaxPolicy::class, function () use ($config): TaxPolicy {
            return new TaxPolicy(
                self::configuredConvention($config),
                self::configuredRate($config, 'ecommerce.delivery_tax_rate')
            );
        });

        // The read-only ledger screen. Built only when asked for, and never
        // added to the admin by the package: a project opts in from its
        // admin.inc.php. See docs/admin.md.
        $app->singleton(
            LedgerPortalInterface::class,
            static fn(): Portal => self::ledgerPortal()
        );

        // StockWorkerInterface is deliberately not bound: a worker cannot be
        // built without being told which stock it counts.
    }

    /**
     * @param ContainerInterface $app
     * @return LoggerInterface
     */
    private static function logger(ContainerInterface $app): LoggerInterface
    {
        /** @var LoggerInterface $logger */
        $logger = $app->get(LoggerInterface::class);

        return $logger;
    }

    /**
     * The admin portal holding the ledger screen.
     *
     * @return Portal
     */
    private static function ledgerPortal(): Portal
    {
        return new Portal(
            'payments',
            'Payments',
            [new LedgerManager()],
            [
                'icon' => Module::ICON_CURRENCY,
            ]
        );
    }

    /**
     * The convention a shop quotes its prices under. Anything unset or
     * unrecognised reads as inclusive — the reading that leaves totals alone.
     *
     * @param RepositoryInterface $config
     * @return PriceConvention
     */
    private static function configuredConvention(
        RepositoryInterface $config
    ): PriceConvention {
        $configured = $config->get('ecommerce.prices');

        if (!is_string($configured)) {
            return PriceConvention::Inclusive;
        }

        return PriceConvention::tryFrom($configured) ??
            PriceConvention::Inclusive;
    }

    /**
     * A rate from configuration, or 0 when the shop has not set one. Anything
     * that is not a number reads as 0 rather than being coerced.
     *
     * @param RepositoryInterface $config
     * @param string $key
     * @return int|float
     */
    private static function configuredRate(
        RepositoryInterface $config,
        string $key
    ): int|float {
        $configured = $config->get($key);

        return is_int($configured) || is_float($configured) ? $configured : 0;
    }

    /**
     * `ecommerce.timezone`, or null — PHP's default — when it is unset or
     * not a timezone PHP knows.
     *
     * @param RepositoryInterface $config
     * @return DateTimeZone|null
     */
    private static function configuredTimezone(
        RepositoryInterface $config
    ): ?DateTimeZone {
        $configured = $config->get('ecommerce.timezone');

        if (!is_string($configured) || $configured === '') {
            return null;
        }

        try {
            return new DateTimeZone($configured);
        } catch (\Exception) {
            return null;
        }
    }

    /**
     * The class a config key names, or the default when it names nothing.
     * Anything that is not a class name falls back rather than erroring while
     * booting.
     *
     * @param RepositoryInterface $config
     * @param string $key
     * @param class-string $default
     * @return string
     */
    private static function configuredClass(
        RepositoryInterface $config,
        string $key,
        string $default
    ): string {
        $configured = $config->get($key);

        return is_string($configured) && $configured !== ''
            ? $configured
            : $default;
    }
}
