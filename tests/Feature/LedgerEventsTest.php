<?php

declare(strict_types=1);

/*
 * sc-12908: what the ledger tells a shop about money and cancels.
 * MoneyReceived for every capture it writes, Credited for every credit, then
 * BalanceChanged when the balance moved, then the status event — in that
 * order within one call, sent once the call's last write is done, so a
 * listener that throws stops none of them. A replay writes nothing and sends nothing. Placing
 * sends Created, isRePlaced() on re-placing, and no BalanceChanged. A
 * cancel returns whether this call canceled, writes canceled_at, and its
 * Canceled carries the reason, who and when.
 *
 * Everything keeps to memory through InMemoryOrder and InMemoryPaymentLedger.
 */

use dry\db\DuplicateEntryException;
use Oak\Dispatcher\Dispatcher;
use Tests\Support\FakeBuyable;
use Tests\Support\FakeCartRelease;
use Tests\Support\FakePayment;
use Tests\Support\InMemoryOrder;
use Tests\Support\InMemoryPaymentLedger;
use Tnt\Ecommerce\Admin\CancelOrderAction;
use Tnt\Ecommerce\Cart\CartRelease;
use Tnt\Ecommerce\Clock\FrozenClock;
use Tnt\Ecommerce\Contracts\OrderInterface;
use Tnt\Ecommerce\Contracts\PaymentInterface;
use Tnt\Ecommerce\Events\Order\BalanceChanged;
use Tnt\Ecommerce\Events\Order\Canceled;
use Tnt\Ecommerce\Events\Order\Created;
use Tnt\Ecommerce\Events\Order\Credited;
use Tnt\Ecommerce\Events\Order\MoneyReceived;
use Tnt\Ecommerce\Events\Order\OrderEvent;
use Tnt\Ecommerce\Events\Order\PaymentCanceled;
use Tnt\Ecommerce\Facade\Container;
use Tnt\Ecommerce\Order\OrderState;
use Tnt\Ecommerce\Payment\EntryKind;
use Tnt\Ecommerce\Payment\Movement;
use Tnt\Ecommerce\Payment\PaymentOutcome;
use Tnt\Ecommerce\Payment\PaymentRedirect;
use Tnt\Ecommerce\Payment\PaymentRefused;
use Tnt\Ecommerce\Payment\PaymentReport;
use Tnt\Ecommerce\Payment\PaymentSettled;
use Tnt\Ecommerce\Payment\PaymentStatus;

/**
 * A placed €100 order with attempt `tr_1` started, its ledger on a frozen
 * clock, and every order event heard from then on, in order.
 *
 * @param list<OrderEvent> $heard
 * @return array{InMemoryOrder, InMemoryPaymentLedger, Dispatcher}
 */
function ledgerHeard(array &$heard): array
{
    $dispatcher = new Dispatcher();
    $ledger = new InMemoryPaymentLedger(
        $dispatcher,
        new FrozenClock(new DateTimeImmutable('@1781524800'))
    );

    $order = new InMemoryOrder();
    $order->state = OrderState::Placed->value;
    $order->total = 10000;
    $order->balance = 10000;
    $order->save();

    $ledger->start(
        $order,
        'fake',
        new PaymentRedirect('tr_1', 'https://pay.example/tr_1')
    );

    $dispatcher->addListener(OrderEvent::class, function (
        OrderEvent $event
    ) use (&$heard): void {
        $heard[] = $event;
    });

    return [$order, $ledger, $dispatcher];
}

/**
 * The short class names of what was heard.
 *
 * @param list<OrderEvent> $heard
 * @return list<string>
 */
function heardNames(array $heard): array
{
    return array_map(
        static fn(OrderEvent $event): string => substr(
            strrchr($event::class, '\\') ?: '',
            1
        ),
        $heard
    );
}

/**
 * The event heard at $at, which must be a $class.
 *
 * @template T of OrderEvent
 * @param list<OrderEvent> $heard
 * @param int $at
 * @param class-string<T> $class
 * @return T
 */
function heardAt(array $heard, int $at, string $class): OrderEvent
{
    $event = $heard[$at] ?? null;

    if (!($event instanceof $class)) {
        throw new LogicException(sprintf('No %s heard at %d.', $class, $at));
    }

    return $event;
}

/**
 * A listener, added after the one that hears, that throws on a $class.
 *
 * @param class-string<OrderEvent> $class
 * @return Closure(OrderEvent): void
 */
function throwingOn(string $class): Closure
{
    return static function (OrderEvent $event) use ($class): void {
        if ($event instanceof $class) {
            throw new RuntimeException('listener');
        }
    };
}

it(
    'sends MoneyReceived, then BalanceChanged, then Paid for a capture',
    function (): void {
        $heard = [];
        [$order, $ledger] = ledgerHeard($heard);

        reportOn($ledger, $order, PaymentStatus::Paid, [
            new Movement(EntryKind::Captured, 'cap_1', 10000),
        ]);

        expect(heardNames($heard))->toBe([
            'MoneyReceived',
            'BalanceChanged',
            'Paid',
        ]);

        $received = heardAt($heard, 0, MoneyReceived::class);
        expect($received->getEntry()->reference)->toBe('cap_1');
        expect($received->getEntry()->amount)->toBe(10000);

        $changed = heardAt($heard, 1, BalanceChanged::class);
        expect($changed->getBefore())->toBe(10000);
        expect($changed->getAfter())->toBe(0);
    }
);

it('sends nothing for a replayed report', function (): void {
    $heard = [];
    [$order, $ledger] = ledgerHeard($heard);
    $paid = [new Movement(EntryKind::Captured, 'cap_1', 10000)];

    reportOn($ledger, $order, PaymentStatus::Paid, $paid);
    $heard = [];
    reportOn($ledger, $order, PaymentStatus::Paid, $paid);

    expect($heard)->toBe([]);
});

it('sends MoneyReceived for a supplement on a paid order', function (): void {
    $heard = [];
    [$order, $ledger] = ledgerHeard($heard);
    reportOn($ledger, $order, PaymentStatus::Paid, [
        new Movement(EntryKind::Captured, 'cap_1', 10000),
    ]);
    $heard = [];

    $ledger->receive($order, 500, 'cash', 'till_1');

    expect(heardNames($heard))->toBe(['MoneyReceived', 'BalanceChanged']);
    expect(heardAt($heard, 0, MoneyReceived::class)->getEntry()->method)->toBe(
        'cash'
    );
    expect(heardAt($heard, 1, BalanceChanged::class)->getAfter())->toBe(-500);
});

it(
    'sends MoneyReceived for money on a canceled order, no Paid',
    function (): void {
        $heard = [];
        [$order, $ledger] = ledgerHeard($heard);
        $ledger->cancel($order);
        $heard = [];

        reportOn($ledger, $order, PaymentStatus::Paid, [
            new Movement(EntryKind::Captured, 'cap_1', 10000),
        ]);

        expect(heardNames($heard))->toBe(['MoneyReceived', 'BalanceChanged']);
        $changed = heardAt($heard, 1, BalanceChanged::class);
        expect($changed->getBefore())->toBe(0);
        expect($changed->getAfter())->toBe(-10000);
    }
);

it(
    'sends Credited for a credit written, nothing for its replay',
    function (): void {
        $heard = [];
        [$order, $ledger] = ledgerHeard($heard);
        reportOn($ledger, $order, PaymentStatus::Paid, [
            new Movement(EntryKind::Captured, 'cap_1', 10000),
        ]);
        $order->total = 8000;
        $ledger->rebalance($order);
        $heard = [];

        $ledger->credit($order, 2000, 'coupon', 'CODE-1');
        $ledger->credit($order, 2000, 'coupon', 'CODE-1');

        expect(heardNames($heard))->toBe(['Credited', 'BalanceChanged']);
        expect(
            heardAt($heard, 0, Credited::class)->getEntry()->reference
        )->toBe('CODE-1');
        $changed = heardAt($heard, 1, BalanceChanged::class);
        expect($changed->getBefore())->toBe(-2000);
        expect($changed->getAfter())->toBe(0);
    }
);

it(
    'sends BalanceChanged when a rebalance moves it, and only then',
    function (): void {
        $heard = [];
        [$order, $ledger] = ledgerHeard($heard);

        $order->total = 12000;
        $ledger->rebalance($order);
        $ledger->rebalance($order);

        expect(heardNames($heard))->toBe(['BalanceChanged']);
        $changed = heardAt($heard, 0, BalanceChanged::class);
        expect($changed->getBefore())->toBe(10000);
        expect($changed->getAfter())->toBe(12000);
    }
);

it(
    'cancels once: true, canceled_at, then BalanceChanged and Canceled with reason and who',
    function (): void {
        $heard = [];
        [$order, $ledger] = ledgerHeard($heard);

        expect(
            $ledger->cancel($order, 'Out of stock', 'Jan (admin)')
        )->toBeTrue();
        expect($ledger->cancel($order))->toBeFalse();

        expect($order->getCanceledAt())->toBe(1781524800);
        expect(heardNames($heard))->toBe(['BalanceChanged', 'Canceled']);
        $changed = heardAt($heard, 0, BalanceChanged::class);
        expect($changed->getBefore())->toBe(10000);
        expect($changed->getAfter())->toBe(0);

        $canceled = heardAt($heard, 1, Canceled::class);
        expect($canceled->getReason())->toBe('Out of stock');
        expect($canceled->getBy())->toBe('Jan (admin)');
        expect($canceled->getCanceledAt())->toBe(1781524800);
    }
);

it(
    'returns false to the second of two requests canceling the same order',
    function (): void {
        $heard = [];
        [$order, $ledger] = ledgerHeard($heard);
        $other = new InMemoryOrder();
        $other->id = $order->id;
        $other->state = OrderState::Placed->value;
        $other->total = 10000;
        $other->balance = 10000;

        expect($ledger->cancel($order))->toBeTrue();
        expect($ledger->cancel($other))->toBeFalse();

        // The copy keeps no time of its own: the other call's write holds it.
        expect($other->getCanceledAt())->toBeNull();
        expect(heardNames($heard))->toBe(['BalanceChanged', 'Canceled']);
    }
);

it(
    'answers "already was" when another request canceled it first',
    function (): void {
        $heard = [];
        [$order, $ledger] = ledgerHeard($heard);
        $order->order_id = '2600012';
        $stale = new InMemoryOrder();
        $stale->id = $order->id;
        $stale->order_id = '2600012';
        $stale->state = OrderState::Placed->value;
        $stale->total = 10000;

        $ledger->cancel($order);

        expect((new CancelOrderAction($ledger))->cancel($stale))->toBe([
            'message' => 'Order 2600012 was not canceled: it already was.',
        ]);
    }
);

it(
    'sends Created on placing, isRePlaced() on re-placing, never BalanceChanged',
    function (): void {
        // Booted: the cart sends through the app's sender.
        $dispatcher = bootEcommerce();
        $heard = [];
        $dispatcher->addListener(OrderEvent::class, function (
            OrderEvent $event
        ) use (&$heard): void {
            $heard[] = $event;
        });

        [$cart] = makeCheckoutCart(dispatcher: $dispatcher);
        $order = new InMemoryOrder();
        $order->created = time();
        $order->updated = time();
        $order->state = OrderState::Draft->value;

        $cart->add(new FakeBuyable('1', 2000));
        $cart->place($order);
        $cart->add(new FakeBuyable('2', 3000));
        $cart->place($order);

        expect(heardNames($heard))->toBe(['Created', 'Created']);
        expect(heardAt($heard, 0, Created::class)->isRePlaced())->toBeFalse();
        expect(heardAt($heard, 1, Created::class)->isRePlaced())->toBeTrue();
        expect($order->getBalance())->toBe(5000);
    }
);

it(
    'sends a checkout paid at once Created, then MoneyReceived, BalanceChanged and Paid',
    function (): void {
        $dispatcher = bootEcommerce();
        $heard = [];
        $dispatcher->addListener(OrderEvent::class, function (
            OrderEvent $event
        ) use (&$heard): void {
            $heard[] = $event;
        });

        [$cart, , $payment] = makeCheckoutCart(dispatcher: $dispatcher);
        $payment->outcome = new PaymentSettled(
            new PaymentReport('tr_1', PaymentStatus::Paid, [
                new Movement(EntryKind::Captured, 'cap_1', 2000),
            ])
        );
        $order = new InMemoryOrder();
        $order->created = time();
        $order->updated = time();
        $order->state = OrderState::Draft->value;

        $cart->add(new FakeBuyable('1', 2000));
        $cart->place($order);

        // The balance placing wrote is Created's; the capture moves it.
        expect(heardNames($heard))->toBe([
            'Created',
            'MoneyReceived',
            'BalanceChanged',
            'Paid',
        ]);
        $changed = heardAt($heard, 2, BalanceChanged::class);
        expect($changed->getBefore())->toBe(2000);
        expect($changed->getAfter())->toBe(0);
    }
);

it(
    'writes the balance and status, and sends Paid, though a MoneyReceived listener throws',
    function (): void {
        $heard = [];
        [$order, $ledger, $dispatcher] = ledgerHeard($heard);
        $dispatcher->addListener(
            OrderEvent::class,
            throwingOn(MoneyReceived::class)
        );

        expect(
            fn() => $ledger->receive($order, 10000, 'cash', 'till_1')
        )->toThrow(RuntimeException::class, 'listener');

        expect($ledger->balances[$order->id])->toBe(0);
        expect($ledger->statuses[$order->id])->toBe(PaymentStatus::Paid->value);
        // Every event went out, then the listener's throwable left the call.
        expect(heardNames($heard))->toBe([
            'MoneyReceived',
            'BalanceChanged',
            'Paid',
        ]);
    }
);

it(
    'pays a checkout paid at once, with its reactions, though a MoneyReceived listener throws',
    function (): void {
        $dispatcher = bootEcommerce();
        $heard = [];
        $dispatcher->addListener(OrderEvent::class, function (
            OrderEvent $event
        ) use (&$heard): void {
            $heard[] = $event;
        });
        $dispatcher->addListener(
            OrderEvent::class,
            throwingOn(MoneyReceived::class)
        );

        [$cart, , $payment, , $ledger] = makeCheckoutCart(
            dispatcher: $dispatcher
        );
        $payment->outcome = new PaymentSettled(
            new PaymentReport('tr_1', PaymentStatus::Paid, [
                new Movement(EntryKind::Captured, 'cap_1', 2000),
            ])
        );
        $order = new InMemoryOrder();
        $order->created = time();
        $order->updated = time();
        $order->state = OrderState::Draft->value;
        $cart->add(new FakeBuyable('1', 2000));

        expect(fn() => $cart->place($order))->toThrow(
            RuntimeException::class,
            'listener'
        );

        expect($ledger->balances[$order->id])->toBe(0);
        expect($ledger->statuses[$order->id])->toBe(PaymentStatus::Paid->value);
        expect(heardNames($heard))->toBe([
            'Created',
            'MoneyReceived',
            'BalanceChanged',
            'Paid',
        ]);

        // Paid's reaction ran: it looked up the cart to release.
        /** @var FakeCartRelease $release */
        $release = Container::instance()->get(CartRelease::class);
        expect($release->lookedUp)->toBe([(int) $order->id]);
    }
);

it(
    'cancels and sends Canceled though a BalanceChanged listener throws',
    function (): void {
        $heard = [];
        [$order, $ledger, $dispatcher] = ledgerHeard($heard);
        $dispatcher->addListener(
            OrderEvent::class,
            throwingOn(BalanceChanged::class)
        );

        expect(fn() => $ledger->cancel($order, 'Out of stock'))->toThrow(
            RuntimeException::class,
            'listener'
        );

        expect($ledger->states[$order->id])->toBe(OrderState::Canceled->value);
        expect(heardNames($heard))->toBe(['BalanceChanged', 'Canceled']);
        expect(heardAt($heard, 1, Canceled::class)->getReason())->toBe(
            'Out of stock'
        );
    }
);

it(
    'still sends MoneyReceived for a capture written before a later write threw',
    function (): void {
        $heard = [];
        [$order, $ledger] = ledgerHeard($heard);
        reportOn($ledger, $order, PaymentStatus::Paid, [
            new Movement(EntryKind::Captured, 'cap_1', 10000),
        ]);
        $other = new InMemoryOrder();
        $other->state = OrderState::Placed->value;
        $other->total = 10000;
        $other->balance = 10000;
        $other->save();
        $ledger->start(
            $other,
            'fake',
            new PaymentRedirect('tr_2', 'https://pay.example/tr_2')
        );
        $heard = [];

        // cap_1 is the first order's: the table's UNIQUE refuses it here.
        expect(
            fn() => reportOn($ledger, $other, PaymentStatus::Paid, [
                new Movement(EntryKind::Captured, 'cap_2', 4000),
                new Movement(EntryKind::Captured, 'cap_1', 6000),
            ])
        )->toThrow(DuplicateEntryException::class);

        expect(heardNames($heard))->toBe(['MoneyReceived']);
        expect(
            heardAt($heard, 0, MoneyReceived::class)->getEntry()->reference
        )->toBe('cap_2');
    }
);

it(
    "sends the abandoned attempt's events before restart() pays again",
    function (): void {
        $heard = [];
        [$order, $ledger] = ledgerHeard($heard);
        $hear = function () use (&$heard): array {
            return heardNames($heard);
        };
        $payment = new class ($hear) implements PaymentInterface {
            /**
             * @var list<string>|null
             */
            public ?array $heardAtPay = null;

            /**
             * @param Closure(): list<string> $hear
             */
            public function __construct(private Closure $hear) {}

            public function provider(): string
            {
                return 'fake';
            }

            public function pay(OrderInterface $order): PaymentOutcome
            {
                $this->heardAtPay = ($this->hear)();

                return new PaymentRefused('tr_2');
            }
        };

        $ledger->restart($order, $payment);

        expect($payment->heardAtPay)->toBe(['PaymentCanceled']);
        expect(heardNames($heard))->toBe(['PaymentCanceled', 'PaymentFailed']);
    }
);

it(
    'stops restart() before pay() when a PaymentCanceled listener throws',
    function (): void {
        $heard = [];
        [$order, $ledger, $dispatcher] = ledgerHeard($heard);
        $dispatcher->addListener(
            OrderEvent::class,
            throwingOn(PaymentCanceled::class)
        );
        $payment = new FakePayment();

        expect(fn() => $ledger->restart($order, $payment))->toThrow(
            RuntimeException::class,
            'listener'
        );

        expect($payment->paid)->toBe([]);
        expect(heardNames($heard))->toBe(['PaymentCanceled']);
    }
);

it(
    'sends what a listener writes through the ledger while it hears',
    function (): void {
        $heard = [];
        [$order, $ledger, $dispatcher] = ledgerHeard($heard);
        $dispatcher->addListener(OrderEvent::class, function (
            OrderEvent $event
        ) use ($ledger, $order): void {
            if ($event instanceof MoneyReceived) {
                $ledger->credit($order, 500, 'coupon', 'THANKS');
            }
        });

        // €5 too much, given back as a credit from inside send().
        $ledger->receive($order, 10500, 'cash', 'till_1');

        expect(heardNames($heard))->toBe([
            'MoneyReceived',
            'Credited',
            'BalanceChanged',
            'BalanceChanged',
            'Paid',
        ]);
        $credited = heardAt($heard, 2, BalanceChanged::class);
        expect($credited->getBefore())->toBe(-500);
        expect($credited->getAfter())->toBe(0);
    }
);
