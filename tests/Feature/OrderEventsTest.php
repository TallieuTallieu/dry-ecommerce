<?php

declare(strict_types=1);

/*
 * When the order events go out, and in what order.
 *
 * Every order event goes through one sender, OrderEvents. Outside a lock it
 * sends at once; inside the outermost OrderLock::run() it keeps them until
 * the commit and drops them on a rollback. Sending runs the package's own
 * reactions before any listener, then dispatches the event object, so a
 * listener on a parent class hears it too. The lock here is the real one
 * over recorded statements (RecordingOrderLock); listeners note what they
 * hear among those statements.
 */

use Oak\Config\Repository;
use Oak\Contracts\Config\RepositoryInterface;
use Oak\Contracts\Dispatcher\DispatcherInterface;
use Oak\Dispatcher\Dispatcher;
use Tests\Support\FakeBuyable;
use Tests\Support\FakeCoupon;
use Tests\Support\FakeRedirector;
use Tests\Support\InMemoryOrder;
use Tests\Support\InMemoryOrderCart;
use Tests\Support\InMemoryPaymentLedger;
use Tests\Support\InMemoryPaymentWebhook;
use Tests\Support\RecordingOrderLock;
use Tests\Support\UnsavedCustomer;
use Tests\Support\WebContainer;
use Tnt\Ecommerce\Account\GuestUserResolver;
use Tnt\Ecommerce\Cart\InMemoryCartStorage;
use Tnt\Ecommerce\Contracts\OrderInterface;
use Tnt\Ecommerce\Contracts\PaymentGatewayInterface;
use Tnt\Ecommerce\EcommerceServiceProvider;
use Tnt\Ecommerce\Events\Order\BalanceChanged;
use Tnt\Ecommerce\Events\Order\Canceled;
use Tnt\Ecommerce\Events\Order\Created;
use Tnt\Ecommerce\Events\Order\OrderEvent;
use Tnt\Ecommerce\Events\Order\Paid;
use Tnt\Ecommerce\Events\Order\PaymentCameToNothing;
use Tnt\Ecommerce\Events\Order\PaymentCanceled;
use Tnt\Ecommerce\Events\Order\PaymentExpired;
use Tnt\Ecommerce\Events\Order\PaymentFailed;
use Tnt\Ecommerce\Events\OrderEvents;
use Tnt\Ecommerce\Fulfillment\InMemoryAttributeStorage;
use Tnt\Ecommerce\Model\Order;
use Tnt\Ecommerce\Order\OrderLock;
use Tnt\Ecommerce\Order\OrderState;
use Tnt\Ecommerce\Payment\EntryKind;
use Tnt\Ecommerce\Payment\Movement;
use Tnt\Ecommerce\Payment\NullPayment;
use Tnt\Ecommerce\Payment\PaymentLedger;
use Tnt\Ecommerce\Payment\PaymentOutcome;
use Tnt\Ecommerce\Payment\PaymentRedirect;
use Tnt\Ecommerce\Payment\PaymentReport;
use Tnt\Ecommerce\Payment\PaymentStatus;
use Tnt\Ecommerce\Shop\Shop;

/**
 * A lock whose "table" holds placed €100 order 12 with live attempt `tr_1`,
 * a ledger sending through the lock's sender, and the dispatcher behind it,
 * whose Paid, Canceled and Created listeners note what they hear among the
 * lock's statements.
 *
 * @return array{RecordingOrderLock, InMemoryPaymentLedger, Dispatcher, OrderEvents}
 */
function lockedLedger(): array
{
    $dispatcher = new Dispatcher();
    $events = new OrderEvents($dispatcher);
    $lock = new RecordingOrderLock($events);
    $ledger = new InMemoryPaymentLedger($dispatcher, events: $events);

    $order = new InMemoryOrder();
    $order->id = 12;
    $order->state = OrderState::Placed->value;
    $order->total = 10000;
    $lock->orders[12] = $order;

    $ledger->start(
        $order,
        'fake',
        new PaymentRedirect('tr_1', 'https://pay.example/tr_1')
    );

    foreach (
        [
            'Paid' => Paid::class,
            'Canceled' => Canceled::class,
            'Created' => Created::class,
        ]
        as $name => $event
    ) {
        $dispatcher->addListener($event, function () use ($lock, $name): void {
            $lock->note('heard ' . $name);
        });
    }

    return [$lock, $ledger, $dispatcher, $events];
}

/**
 * The provider's report that the order's attempt was paid in full.
 *
 * @param InMemoryPaymentLedger $ledger
 * @param Order $order
 * @return void
 */
function reportPaid(InMemoryPaymentLedger $ledger, Order $order): void
{
    reportOn($ledger, $order, PaymentStatus::Paid, [
        new Movement(EntryKind::Captured, 'cap_1', 10000),
    ]);
}

it('sends an event at once outside a lock', function (): void {
    [$lock, $ledger] = lockedLedger();

    reportPaid($ledger, $lock->orders[12]);

    expect($lock->calls)->toBe(['heard Paid']);
});

it('holds the events of a lock until its commit', function (): void {
    [$lock, $ledger] = lockedLedger();

    $lock->run(12, function (Order $order) use ($lock, $ledger): void {
        reportPaid($ledger, $order);
        $lock->note('reported');
    });

    expect($lock->calls)->toBe([
        'isolate',
        'begin',
        'lock 12',
        'reported',
        'commit',
        'heard Paid',
    ]);
});

it('drops the events of a lock that rolls back', function (): void {
    [$lock, $ledger] = lockedLedger();

    expect(
        fn() => $lock->run(12, function (Order $order) use ($ledger): never {
            reportPaid($ledger, $order);

            throw new RuntimeException('refused');
        })
    )->toThrow(RuntimeException::class, 'refused');

    // And it keeps nothing after: the next event goes out at once.
    $ledger->cancel($lock->orders[12]);

    expect($lock->calls)->toBe([
        'isolate',
        'begin',
        'lock 12',
        'rollback',
        'heard Canceled',
    ]);
});

it('sends a nested lock its events after the outer commit', function (): void {
    [$lock, $ledger] = lockedLedger();

    $lock->run(12, function () use ($lock, $ledger): void {
        $lock->run(12, function (Order $order) use ($lock, $ledger): void {
            reportPaid($ledger, $order);
            $lock->note('inner done');
        });
        $lock->note('outer done');
    });

    expect($lock->calls)->toBe([
        'isolate',
        'begin',
        'lock 12',
        'lock 12',
        'inner done',
        'outer done',
        'commit',
        'heard Paid',
    ]);
});

it(
    'sends every event after the commit, then rethrows the first throw',
    function (): void {
        [$lock, $ledger, $dispatcher] = lockedLedger();

        $dispatcher->addListener(Paid::class, static function (): never {
            throw new RuntimeException('mail server down');
        });

        expect(
            fn() => $lock->run(12, function (Order $order) use ($ledger): void {
                reportPaid($ledger, $order);
                $ledger->cancel($order);
            })
        )->toThrow(RuntimeException::class, 'mail server down');

        // Committed, never rolled back; the cancel after it still went out.
        expect($lock->calls)->toBe([
            'isolate',
            'begin',
            'lock 12',
            'commit',
            'heard Paid',
            'heard Canceled',
        ]);
    }
);

it('frees the lock before its events go out', function (): void {
    [$lock, $ledger, $dispatcher] = lockedLedger();

    // A listener that takes the lock again opens a transaction of its own.
    $dispatcher->addListener(Paid::class, function () use ($lock): void {
        $lock->run(12, function () use ($lock): void {
            $lock->note('listener change');
        });
    });

    $lock->run(12, function (Order $order) use ($ledger): void {
        reportPaid($ledger, $order);
    });

    expect($lock->calls)->toBe([
        'isolate',
        'begin',
        'lock 12',
        'commit',
        'heard Paid',
        'isolate',
        'begin',
        'lock 12',
        'listener change',
        'commit',
    ]);
});

it(
    'sends what a placement inside a lock dispatches after the commit',
    function (): void {
        [$lock, , $dispatcher, $events] = lockedLedger();

        $cart = new InMemoryOrderCart(
            new Shop(new InMemoryAttributeStorage()),
            new InMemoryCartStorage(),
            new NullPayment(),
            new GuestUserResolver(),
            new InMemoryPaymentLedger($dispatcher, events: $events),
            new FakeRedirector(),
            events: $events
        );
        $cart->add(new FakeBuyable('1', 2000));

        $lock->run(12, function () use ($cart, $lock): void {
            $cart->checkout(new UnsavedCustomer());
            $lock->note('placed');
        });

        expect($lock->calls)->toBe([
            'isolate',
            'begin',
            'lock 12',
            'placed',
            'commit',
            'heard Created',
            'heard Paid',
        ]);
    }
);

it(
    'applies a webhook report under the lock, asked before taking it',
    function (): void {
        [$lock, $ledger] = lockedLedger();

        $gateway = new class ($lock) implements PaymentGatewayInterface {
            public function __construct(private RecordingOrderLock $lock) {}

            public function provider(): string
            {
                return 'fake';
            }

            public function pay(OrderInterface $order): PaymentOutcome
            {
                throw new LogicException('Not needed for this test.');
            }

            public function reportOf(string $paymentId): PaymentReport
            {
                $this->lock->note('asked the provider');

                return new PaymentReport($paymentId, PaymentStatus::Paid, [
                    new Movement(EntryKind::Captured, 'cap_1', 10000),
                ]);
            }
        };

        (new InMemoryPaymentWebhook($gateway, $ledger, $lock))->handle('tr_1');

        expect($lock->calls)->toBe([
            'asked the provider',
            'isolate',
            'begin',
            'lock 12',
            'commit',
            'heard Paid',
        ]);
        expect($lock->orders[12]->getPaymentStatus())->toBe(
            PaymentStatus::Paid
        );
        // The order found is a subclass; the locked copy is read as one.
        expect($lock->classes)->toBe([InMemoryOrder::class]);
    }
);

it(
    'gives a ledger built by hand the booted sender, reactions and queue',
    function (): void {
        $dispatcher = bootEcommerce();
        $lock = new RecordingOrderLock(orderEvents());
        // As a project builds one, with no sender of its own, on the app's
        // own dispatcher.
        $ledger = new InMemoryPaymentLedger($dispatcher);
        $coupon = new FakeCoupon(500);

        $order = new InMemoryOrder();
        $order->id = 12;
        $order->state = OrderState::Placed->value;
        $order->total = 10000;
        $order->discount = Tests\Support\FakeDiscountCode::withCoupon($coupon);
        $lock->orders[12] = $order;
        $ledger->start(
            $order,
            'fake',
            new PaymentRedirect('tr_1', 'https://pay.example/tr_1')
        );

        $dispatcher->addListener(Paid::class, function () use (
            $lock,
            $coupon
        ): void {
            $lock->note('heard Paid, redeemed ' . $coupon->redeemCount);
        });

        $lock->run(12, function (Order $order) use (
            $lock,
            $ledger,
            $coupon
        ): void {
            reportPaid($ledger, $order);
            $lock->note('reported, redeemed ' . $coupon->redeemCount);
        });

        expect($lock->calls)->toBe([
            'isolate',
            'begin',
            'lock 12',
            'reported, redeemed 0',
            'commit',
            'heard Paid, redeemed 1',
        ]);
    }
);

it('drops the events of a lock whose rollback throws', function (): void {
    $dispatcher = new Dispatcher();
    $events = new OrderEvents($dispatcher);
    $heard = 0;
    $dispatcher->addListener(Paid::class, function () use (&$heard): void {
        $heard++;
    });

    $lock = new class ($events) extends OrderLock {
        protected function lock(int $id, string $class = Order::class): Order
        {
            return new InMemoryOrder();
        }

        protected function beginIsolated(): void {}

        protected function isolate(): void {}

        protected function begin(): void {}

        protected function commit(): void {}

        protected function rollback(): void
        {
            throw new RuntimeException('connection lost');
        }
    };
    $order = new InMemoryOrder();

    expect(
        fn() => $lock->run(12, function () use ($events, $order): never {
            $events->dispatch(new Paid($order));

            throw new RuntimeException('refused');
        })
    )->toThrow(RuntimeException::class, 'connection lost');
    expect($heard)->toBe(0);

    // Nothing is kept after it: the next event goes out at once.
    $events->dispatch(new Paid($order));

    expect($heard)->toBe(1);
});

it(
    'keeps a ledger built on a dispatcher of its own apart from the app',
    function (): void {
        $app = bootEcommerce();
        $lock = new RecordingOrderLock(orderEvents());
        // As a seeder builds one, so that no mail goes out.
        $own = new Dispatcher();
        $ledger = new InMemoryPaymentLedger($own);
        $coupon = new FakeCoupon(500);

        $order = new InMemoryOrder();
        $order->id = 12;
        $order->state = OrderState::Placed->value;
        $order->total = 10000;
        $order->discount = Tests\Support\FakeDiscountCode::withCoupon($coupon);
        $lock->orders[12] = $order;
        $ledger->start(
            $order,
            'fake',
            new PaymentRedirect('tr_1', 'https://pay.example/tr_1')
        );

        $app->addListener(Paid::class, function () use ($lock): void {
            $lock->note('app heard Paid');
        });
        $own->addListener(Paid::class, function () use ($lock): void {
            $lock->note('own heard Paid');
        });

        $lock->run(12, function (Order $order) use ($lock, $ledger): void {
            reportPaid($ledger, $order);
            $lock->note('reported');
        });

        // At once, to its own dispatcher alone, without the reactions.
        expect($lock->calls)->toBe([
            'isolate',
            'begin',
            'lock 12',
            'own heard Paid',
            'reported',
            'commit',
        ]);
        expect($coupon->redeemCount)->toBe(0);
    }
);

it('runs the package reactions before any listener', function (): void {
    $dispatcher = bootEcommerce();
    $coupon = new FakeCoupon(500);
    $redeemedWhenHeard = null;

    $dispatcher->addListener(Paid::class, function () use (
        $coupon,
        &$redeemedWhenHeard
    ): void {
        $redeemedWhenHeard = $coupon->redeemCount;
    });

    $order = new InMemoryOrder();
    $order->total = 3500;
    $order->discount = Tests\Support\FakeDiscountCode::withCoupon($coupon);

    orderEvents()->dispatch(new Paid($order));

    expect($redeemedWhenHeard)->toBe(1);
});

it('reaches a listener on the event a payment came to nothing with', function (
    PaymentStatus $status,
    string $event
): void {
    [$lock, $ledger, $dispatcher] = lockedLedger();
    $heard = [];

    $dispatcher->addListener(PaymentCameToNothing::class, function (
        PaymentCameToNothing $cameToNothing
    ) use (&$heard): void {
        $heard[] = $cameToNothing::class;
    });

    reportOn($ledger, $lock->orders[12], $status);

    expect($heard)->toBe([$event]);
})->with([
    'failed' => [PaymentStatus::Failed, PaymentFailed::class],
    'canceled' => [PaymentStatus::Canceled, PaymentCanceled::class],
    'expired' => [PaymentStatus::Expired, PaymentExpired::class],
]);

it(
    'does not take the shop cancel for a payment that came to nothing',
    function (): void {
        [$lock, $ledger, $dispatcher] = lockedLedger();
        $cameToNothing = 0;
        $heard = [];

        $dispatcher->addListener(PaymentCameToNothing::class, function () use (
            &$cameToNothing
        ): void {
            $cameToNothing++;
        });
        $dispatcher->addListener(OrderEvent::class, function (
            OrderEvent $event
        ) use (&$heard): void {
            $heard[] = $event::class;
        });

        $ledger->cancel($lock->orders[12]);

        expect($cameToNothing)->toBe(0);
        expect($heard)->toBe([BalanceChanged::class, Canceled::class]);
    }
);

it('hands the lock and the ledger the one shared sender', function (): void {
    $app = new WebContainer();
    $app->instance(RepositoryInterface::class, new Repository([]));
    $app->singleton(DispatcherInterface::class, Dispatcher::class);

    (new EcommerceServiceProvider())->register($app);

    $events = $app->get(OrderEvents::class);

    expect($events)->toBe($app->get(OrderEvents::class));
    expect(
        (new ReflectionProperty(OrderLock::class, 'events'))->getValue(
            $app->get(OrderLock::class)
        )
    )->toBe($events);
    expect(
        (new ReflectionProperty(PaymentLedger::class, 'events'))->getValue(
            $app->get(PaymentLedger::class)
        )
    )->toBe($events);
});
