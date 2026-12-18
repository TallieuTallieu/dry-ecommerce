<?php

use Oak\Contracts\Container\ContainerInterface;
use Oak\Contracts\Dispatcher\DispatcherInterface;
use Oak\Dispatcher\Dispatcher;
use Psr\Clock\ClockInterface;
use Tests\Support\FakeCartRelease;
use Tests\Support\FakePayment;
use Tests\Support\FakeRedirector;
use Tests\Support\InMemoryPaymentLedger;
use Tests\Support\InMemoryOrderCart;
use Tests\Support\WebContainer;
use Tnt\Ecommerce\Account\GuestUserResolver;
use Tnt\Ecommerce\Cart\Cart;
use Tnt\Ecommerce\Cart\CartRelease;
use Tnt\Ecommerce\Cart\InMemoryCartStorage;
use Tnt\Ecommerce\Clock\SystemClock;
use Tnt\Ecommerce\Contracts\FulfillmentInterface;
use Tnt\Ecommerce\Contracts\OrderReferenceInterface;
use Tnt\Ecommerce\Contracts\UserResolverInterface;
use Tnt\Ecommerce\EcommerceServiceProvider;
use Tnt\Ecommerce\Events\OrderEvents;
use Tnt\Ecommerce\Facade\Container;
use Tnt\Ecommerce\Fulfillment\InMemoryAttributeStorage;
use Tnt\Ecommerce\Model\Order;
use Tnt\Ecommerce\Payment\Movement;
use Tnt\Ecommerce\Payment\PaymentReport;
use Tnt\Ecommerce\Payment\PaymentStatus;
use Tnt\Ecommerce\Shop\Shop;
use Tnt\Ecommerce\Tax\TaxPolicy;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind a different classes or traits.
|
*/

uses(Tests\TestCase::class)->in('Feature', 'Unit');

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
*/

/**
 * A booted package, and the dispatcher its events go out on.
 *
 * Moved here from CouponRedemptionTest for the same reason makeCart() lives
 * here: the payment status tests need the booted package too, and a global
 * helper declared inside a test file is only available to the files Pest
 * happens to load after it.
 *
 * Also points the facades at the booted container. A cart built by hand
 * dispatches Created through the Dispatcher facade, which has to reach the
 * same dispatcher a test listens on, and orderEvents() reaches the sender
 * through the container facade.
 *
 * @return DispatcherInterface
 */
function bootEcommerce(): DispatcherInterface
{
    $app = new WebContainer();

    // singleton(), so that the dispatcher the provider adds listeners to is the
    // dispatcher the event is later sent through. With set() the container
    // builds a fresh one per resolution and the listener is never reached --
    // which is a mistake a test can make, not one the framework makes:
    // Oak\Dispatcher\DispatcherServiceProvider binds this as a singleton.
    $app->singleton(DispatcherInterface::class, Dispatcher::class);

    // The Paid reaction resolves CartRelease out of the container, and the
    // real one queries ecommerce_cart. The fake keeps the production release
    // logic and answers the one query from memory, so every test here can
    // send Paid with the container stopped. The tests about the release
    // itself bind their own and read it back.
    $app->singleton(CartRelease::class, FakeCartRelease::class);

    // What register() binds; boot() hands the clock to Clock, and the
    // sender's reactions resolve from the container. orderEvents() reaches
    // the sender.
    $app->singleton(ClockInterface::class, SystemClock::class);
    $app->instance(ContainerInterface::class, $app);
    $app->singleton(OrderEvents::class, OrderEvents::class);

    Oak\Facade::setContainer($app);

    (new EcommerceServiceProvider())->boot($app);

    /** @var DispatcherInterface $dispatcher */
    $dispatcher = $app->get(DispatcherInterface::class);

    return $dispatcher;
}

/**
 * The booted package's sender ({@see bootEcommerce()}): the package's
 * reactions, then the booted dispatcher. A test sends an order event
 * through it as the ledger would.
 *
 * @return OrderEvents
 */
function orderEvents(): OrderEvents
{
    /** @var OrderEvents $events */
    $events = Container::instance()->get(OrderEvents::class);

    return $events;
}

/**
 * A cart, the storage behind it and the shop it belongs to.
 *
 * Lives here rather than in one test file because more than one of them needs
 * it now — CartTest for the arithmetic, BuyableCapabilitiesTest for what the
 * cart asks a buyable. A global helper declared inside a test file is only
 * available to the files Pest happens to load after it, which is a load-order
 * dependency worth not having.
 *
 * The cart resolves accounts through a seam too, and it defaults here to the
 * same guest resolver the service provider binds when a shop has not configured
 * one — so every existing caller keeps building the cart of a shop with no
 * accounts, and a test about the account path passes one in.
 *
 * @param array<int, FulfillmentInterface> $fulfillments
 * @param UserResolverInterface|null $users Who is signed in; guest by default.
 * @param TaxPolicy|null $tax
 * @return array{0: Cart, 1: InMemoryCartStorage, 2: Shop}
 */
function makeCart(
    array $fulfillments = [],
    ?UserResolverInterface $users = null,
    ?TaxPolicy $tax = null
): array {
    $shop = new Shop(new InMemoryAttributeStorage());

    foreach ($fulfillments as $fulfillment) {
        $shop->addFulfillment($fulfillment);
    }

    $storage = new InMemoryCartStorage();
    $cart = new Cart(
        $shop,
        $storage,
        new FakePayment(),
        $users ?? new GuestUserResolver(),
        new InMemoryPaymentLedger(new Dispatcher()),
        new FakeRedirector(),
        $tax
    );

    return [$cart, $storage, $shop];
}

/**
 * The same cart, but one that checks out into memory.
 *
 * {@see makeCart()} builds the real {@see Cart}, whose `checkout()` writes rows
 * and so cannot run here. This builds {@see InMemoryOrderCart}, which differs
 * from it by two overridden methods and lets the body of `checkout()` run for
 * real against an order that keeps to memory.
 *
 * Hands back the payment as well as the storage, because what `checkout()` does
 * last — hand the finished order to the payment — is part of what there was no
 * way to check before. And the in-memory ledger and redirector behind it, for
 * what place() does with pay()'s answer.
 *
 * @param array<int, FulfillmentInterface> $fulfillments
 * @param UserResolverInterface|null $users
 * @param TaxPolicy|null $tax
 * @param DispatcherInterface|null $dispatcher Where the ledger dispatches;
 *        a fresh one with no listeners by default.
 * @return array{InMemoryOrderCart, InMemoryCartStorage, FakePayment, Shop, InMemoryPaymentLedger, FakeRedirector}
 */
function makeCheckoutCart(
    array $fulfillments = [],
    ?UserResolverInterface $users = null,
    ?TaxPolicy $tax = null,
    ?DispatcherInterface $dispatcher = null,
    ?OrderReferenceInterface $references = null
): array {
    $shop = new Shop(new InMemoryAttributeStorage());

    foreach ($fulfillments as $fulfillment) {
        $shop->addFulfillment($fulfillment);
    }

    $storage = new InMemoryCartStorage();
    $payment = new FakePayment();
    $ledger = new InMemoryPaymentLedger($dispatcher ?? new Dispatcher());
    $redirector = new FakeRedirector();
    $cart = new InMemoryOrderCart(
        $shop,
        $storage,
        $payment,
        $users ?? new GuestUserResolver(),
        $ledger,
        $redirector,
        $tax,
        $references
    );

    return [$cart, $storage, $payment, $shop, $ledger, $redirector];
}

/**
 * Hand the ledger a report about the order's current attempt, as the webhook
 * would after asking the gateway — filed under FakePayment's provider.
 *
 * @param InMemoryPaymentLedger $ledger
 * @param Order $order
 * @param PaymentStatus $status
 * @param list<Movement> $movements
 * @return void
 */
function reportOn(
    InMemoryPaymentLedger $ledger,
    Order $order,
    PaymentStatus $status,
    array $movements = []
): void {
    $ledger->apply(
        $order,
        'fake',
        new PaymentReport((string) $order->payment_id, $status, $movements)
    );
}
