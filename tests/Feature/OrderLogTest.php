<?php

declare(strict_types=1);

/*
 * The order log: a line per package order event once `ecommerce.order_log`
 * is on, written when OrderEvents receives the event, so inside a lock it
 * lands before the commit; a shop's own lines in its own words; and a write
 * that never throws. The log is the real one over an in-memory write
 * (InMemoryOrderLog); the lock is the real one over recorded statements.
 */

use dry\admin\component\DateView;
use dry\admin\component\StringView;
use dry\http\Response;
use Oak\Config\Repository;
use Oak\Contracts\Config\RepositoryInterface;
use Oak\Contracts\Dispatcher\DispatcherInterface;
use Oak\Contracts\Logger\LoggerInterface;
use Oak\Dispatcher\Dispatcher;
use Tests\Support\FakeCartRelease;
use Tests\Support\InMemoryOrder;
use Tests\Support\InMemoryOrderLog;
use Tests\Support\InMemoryPaymentLedger;
use Tests\Support\RecordingOrderLock;
use Tests\Support\WebContainer;
use Tnt\Ecommerce\Admin\OrderLogManager;
use Tnt\Ecommerce\Cart\CartRelease;
use Tnt\Ecommerce\EcommerceServiceProvider;
use Tnt\Ecommerce\Events\Order\BalanceChanged;
use Tnt\Ecommerce\Events\Order\Canceled;
use Tnt\Ecommerce\Events\Order\Created;
use Tnt\Ecommerce\Events\Order\Credited;
use Tnt\Ecommerce\Events\Order\MoneyReceived;
use Tnt\Ecommerce\Events\Order\OrderEvent;
use Tnt\Ecommerce\Events\Order\Paid;
use Tnt\Ecommerce\Events\Order\PaymentCanceled;
use Tnt\Ecommerce\Events\Order\PaymentExpired;
use Tnt\Ecommerce\Events\Order\PaymentFailed;
use Tnt\Ecommerce\Events\Order\PaymentPartiallyRefunded;
use Tnt\Ecommerce\Events\Order\PaymentRefunded;
use Tnt\Ecommerce\Events\OrderEvents;
use Tnt\Ecommerce\Model\Order;
use Tnt\Ecommerce\Model\OrderLogEntry;
use Tnt\Ecommerce\Model\PaymentEntry;
use Tnt\Ecommerce\Order\OrderLog;
use Tnt\Ecommerce\Order\OrderLogKind;
use Tnt\Ecommerce\Order\OrderState;
use Tnt\Ecommerce\Payment\EntryKind;
use Tnt\Ecommerce\Payment\Movement;
use Tnt\Ecommerce\Payment\PaymentRedirect;
use Tnt\Ecommerce\Payment\PaymentStatus;
use Tnt\Ecommerce\ReservedLogKind;

/**
 * Placed €100 order 12.
 *
 * @return InMemoryOrder
 */
function loggedOrder(): InMemoryOrder
{
    $order = new InMemoryOrder();
    $order->id = 12;
    $order->state = OrderState::Placed->value;
    $order->total = 10000;

    return $order;
}

/**
 * A ledger entry of 2000 cents, id 7.
 *
 * @param EntryKind $kind
 * @return PaymentEntry
 */
function loggedEntry(EntryKind $kind): PaymentEntry
{
    $entry = new PaymentEntry();
    $entry->id = 7;
    $entry->kind = $kind->value;
    $entry->amount = 2000;

    return $entry;
}

/**
 * Oak's logger, keeping what it is told.
 *
 * @return LoggerInterface&object{lines: list<string>}
 */
function recordingLogger(): LoggerInterface
{
    return new class implements LoggerInterface {
        /**
         * @var list<string>
         */
        public array $lines = [];

        public function log(string $text): void
        {
            $this->lines[] = $text;
        }
    };
}

/**
 * The lone line the log wrote.
 *
 * @param InMemoryOrderLog $log
 * @return OrderLogEntry
 */
function onlyLine(InMemoryOrderLog $log): OrderLogEntry
{
    expect($log->written)->toHaveCount(1);

    return $log->written[0];
}

afterEach(function (): void {
    OrderLog::actor(null);
});

it('writes no line of the package while the log is off', function (): void {
    $log = new InMemoryOrderLog();

    $log->record(new Paid(loggedOrder()));

    expect($log->written)->toBe([]);
});

it('writes a line for every order event of the package', function (
    OrderEvent $event,
    OrderLogKind $kind
): void {
    $log = new InMemoryOrderLog(true);

    $log->record($event);

    $line = onlyLine($log);
    expect($line->kind)->toBe($kind->value);
    expect($line->order?->id)->toBe(12);
})->with([
    'placed' => [fn() => new Created(loggedOrder()), OrderLogKind::Placed],
    're-placed' => [
        fn() => new Created(loggedOrder(), true),
        OrderLogKind::RePlaced,
    ],
    'money received' => [
        fn() => new MoneyReceived(
            loggedOrder(),
            loggedEntry(EntryKind::Captured)
        ),
        OrderLogKind::MoneyReceived,
    ],
    'credited' => [
        fn() => new Credited(loggedOrder(), loggedEntry(EntryKind::Credited)),
        OrderLogKind::Credited,
    ],
    'balance changed' => [
        fn() => new BalanceChanged(loggedOrder(), 10000, 0),
        OrderLogKind::BalanceChanged,
    ],
    'paid' => [fn() => new Paid(loggedOrder()), OrderLogKind::Paid],
    'failed' => [
        fn() => new PaymentFailed(loggedOrder()),
        OrderLogKind::PaymentFailed,
    ],
    'payment canceled' => [
        fn() => new PaymentCanceled(loggedOrder()),
        OrderLogKind::PaymentCanceled,
    ],
    'expired' => [
        fn() => new PaymentExpired(loggedOrder()),
        OrderLogKind::PaymentExpired,
    ],
    'refunded' => [
        fn() => new PaymentRefunded(loggedOrder()),
        OrderLogKind::PaymentRefunded,
    ],
    'partially refunded' => [
        fn() => new PaymentPartiallyRefunded(loggedOrder()),
        OrderLogKind::PaymentPartiallyRefunded,
    ],
    'canceled' => [fn() => new Canceled(loggedOrder()), OrderLogKind::Canceled],
]);

it('stores the package\'s kinds as these words', function (): void {
    expect(
        array_map(
            static fn(OrderLogKind $kind): string => $kind->value,
            OrderLogKind::cases()
        )
    )->toBe([
        'placed',
        're_placed',
        'money_received',
        'credited',
        'balance_changed',
        'paid',
        'payment_failed',
        'payment_canceled',
        'payment_expired',
        'payment_refunded',
        'payment_partially_refunded',
        'canceled',
    ]);
});

it('keeps the facts of a line, and words them when read', function (
    OrderEvent $event,
    string $words
): void {
    $log = new InMemoryOrderLog(true);

    $log->record($event);

    expect(onlyLine($log)->describe())->toBe($words);
})->with([
    'placed, at its total' => [
        fn() => new Created(loggedOrder()),
        'Placed, total € 100,00',
    ],
    'placed again' => [
        fn() => new Created(loggedOrder(), true),
        'Placed again, total € 100,00',
    ],
    'money, at the entry\'s amount' => [
        fn() => new MoneyReceived(
            loggedOrder(),
            loggedEntry(EntryKind::Captured)
        ),
        'Received € 20,00',
    ],
    'a credit' => [
        fn() => new Credited(loggedOrder(), loggedEntry(EntryKind::Credited)),
        'Credited € 20,00',
    ],
    'a balance, before and after' => [
        fn() => new BalanceChanged(loggedOrder(), 10000, -2000),
        'Balance € 100,00 → −€ 20,00',
    ],
    'a status' => [
        fn() => new PaymentExpired(loggedOrder()),
        'Payment expired',
    ],
]);

it('reads its words in the request\'s language', function (): void {
    $log = new InMemoryOrderLog(true);
    $log->record(new BalanceChanged(loggedOrder(), 10000, 0));

    Response::$language = 'nl';

    expect(onlyLine($log)->describe())->toBe('Saldo € 100,00 → € 0,00');
});

it('keeps the ledger entry a money line is about', function (): void {
    $log = new InMemoryOrderLog(true);
    $entry = loggedEntry(EntryKind::Captured);

    $log->record(new MoneyReceived(loggedOrder(), $entry));

    $line = onlyLine($log);
    expect($line->entry)->toBe($entry);
    expect($line->amount)->toBe(2000);
});

it('keeps a balance\'s before as data', function (): void {
    $log = new InMemoryOrderLog(true);

    $log->record(new BalanceChanged(loggedOrder(), 10000, 2500));

    $line = onlyLine($log);
    expect($line->amount)->toBe(2500);
    expect($line->data)->toBe('{"before":10000}');
});

it('keeps why and who on a cancel', function (): void {
    $log = new InMemoryOrderLog(true);
    OrderLog::actor(static fn(): string => 'resolved');

    $log->record(new Canceled(loggedOrder(), 'Out of stock', 'Jan (admin)'));

    $line = onlyLine($log);
    expect($line->describe())->toBe('Canceled by shop');
    expect($line->reason)->toBe('Out of stock');
    expect($line->by)->toBe('Jan (admin)');
});

it('asks the actor who did what the event does not say', function (): void {
    $log = new InMemoryOrderLog(true);
    OrderLog::actor(static fn(): string => 'Jan (admin)');

    $log->record(new Paid(loggedOrder()));
    $log->record(new Canceled(loggedOrder()));

    expect($log->written[0]->by)->toBe('Jan (admin)');
    expect($log->written[1]->by)->toBe('Jan (admin)');
});

it('cuts who to the 255 characters its column holds', function (): void {
    $log = new InMemoryOrderLog(true);
    OrderLog::actor(static fn(): string => str_repeat('é', 300));

    $log->record(new Paid(loggedOrder()));
    $log->record(new Canceled(loggedOrder(), 'Late', str_repeat('ö', 300)));
    $log->write(loggedOrder(), 'mail', 'Sent', str_repeat('ü', 300));

    expect($log->written[0]->by)->toBe(str_repeat('é', 255));
    expect($log->written[1]->by)->toBe(str_repeat('ö', 255));
    expect($log->written[2]->by)->toBe(str_repeat('ü', 255));
});

it('leaves who empty without an actor', function (): void {
    $log = new InMemoryOrderLog(true);

    $log->record(new Paid(loggedOrder()));

    expect(onlyLine($log)->by)->toBeNull();
});

it('writes nothing for an order without a row', function (): void {
    $log = new InMemoryOrderLog(true);
    $order = loggedOrder();
    $order->id = null;

    $log->record(new Paid($order));

    expect($log->written)->toBe([]);
});

it(
    'never throws for a line it cannot write, and tells the logger',
    function (): void {
        $logger = recordingLogger();
        $log = new InMemoryOrderLog(true, $logger);
        $log->failure = new RuntimeException('no such table');

        $log->record(new Paid(loggedOrder()));

        expect($log->written)->toBe([]);
        expect($logger->lines)->toBe([
            "Order log: could not write 'paid' for order 12: no such table",
        ]);
    }
);

it('never throws for an actor that does', function (): void {
    $logger = recordingLogger();
    $log = new InMemoryOrderLog(true, $logger);
    OrderLog::actor(static function (): never {
        throw new RuntimeException('no session');
    });

    $log->record(new Paid(loggedOrder()));

    expect($log->written)->toBe([]);
    expect($logger->lines)->toHaveCount(1);
});

it(
    'writes a shop\'s own line in its own words, with the log off',
    function (): void {
        $log = new InMemoryOrderLog();
        OrderLog::actor(static fn(): string => 'resolved');

        expect(
            $log->write(
                loggedOrder(),
                'overrule',
                'Delivered on a closed day',
                'Els',
                'Customer asked'
            )
        )->toBeTrue();

        $line = onlyLine($log);
        expect($line->kind)->toBe('overrule');
        expect($line->getKind())->toBeNull();
        expect($line->describe())->toBe('Delivered on a closed day');
        expect($line->by)->toBe('Els');
        expect($line->reason)->toBe('Customer asked');

        $log->write(loggedOrder(), 'mail', 'Confirmation sent');
        expect($log->written[1]->by)->toBe('resolved');
    }
);

it('refuses a shop line of the package\'s own kind', function (
    OrderLogKind $kind
): void {
    $log = new InMemoryOrderLog();

    expect(fn() => $log->write(loggedOrder(), $kind->value, 'Paid'))->toThrow(
        ReservedLogKind::class
    );
    expect($log->written)->toBe([]);
})->with(OrderLogKind::cases());

it('answers false for a shop line it cannot write', function (): void {
    $logger = recordingLogger();
    $log = new InMemoryOrderLog(false, $logger);
    $log->failure = new RuntimeException('no such table');

    expect($log->write(loggedOrder(), 'mail', 'Sent'))->toBeFalse();
    expect($logger->lines)->toBe([
        "Order log: could not write 'mail' for order 12: no such table",
    ]);
});

/**
 * A lock over order 12, a ledger sending through the lock's sender, and a
 * log that is on, behind that sender's app. The log notes each line it
 * writes among the lock's statements, a listener each event it hears; and
 * the logger it reports to.
 *
 * @return array{RecordingOrderLock, InMemoryPaymentLedger, InMemoryOrderLog, LoggerInterface&object{lines: list<string>}}
 */
function loggedLock(): array
{
    $app = new WebContainer();
    $app->singleton(CartRelease::class, FakeCartRelease::class);
    $logger = recordingLogger();
    $log = new InMemoryOrderLog(true, $logger);
    $app->instance(OrderLog::class, $log);

    $dispatcher = new Dispatcher();
    $events = new OrderEvents($dispatcher, $app);
    $lock = new RecordingOrderLock($events);
    $ledger = new InMemoryPaymentLedger($dispatcher, events: $events);
    $lock->orders[12] = loggedOrder();

    $ledger->start(
        $lock->orders[12],
        'fake',
        new PaymentRedirect('tr_1', 'https://pay.example/tr_1')
    );
    $log->written = [];

    $log->onWrite = static function (OrderLogEntry $line) use ($lock): void {
        $lock->note('line ' . $line->kind);
    };
    $dispatcher->addListener(OrderEvent::class, static function (
        OrderEvent $event
    ) use ($lock): void {
        $lock->note('heard ' . (new ReflectionClass($event))->getShortName());
    });

    return [$lock, $ledger, $log, $logger];
}

it('writes the lines inside the lock, before its commit', function (): void {
    [$lock, $ledger] = loggedLock();

    $lock->run(12, function (Order $order) use ($ledger): void {
        reportOn($ledger, $order, PaymentStatus::Paid, [
            new Movement(EntryKind::Captured, 'cap_1', 10000),
        ]);
    });

    expect($lock->calls)->toBe([
        'isolate',
        'begin',
        'lock 12',
        'line money_received',
        'line balance_changed',
        'line paid',
        'commit',
        'heard MoneyReceived',
        'heard BalanceChanged',
        'heard Paid',
    ]);
});

it(
    'writes the lines of a lock that rolls back before the rollback',
    function (): void {
        [$lock, $ledger] = loggedLock();

        expect(
            fn() => $lock->run(12, function (Order $order) use (
                $ledger
            ): never {
                $ledger->cancel($order, 'Out of stock', 'Jan (admin)');

                throw new RuntimeException('refused');
            })
        )->toThrow(RuntimeException::class, 'refused');

        // The rollback takes the lines with the change; no event goes out.
        expect($lock->calls)->toBe([
            'isolate',
            'begin',
            'lock 12',
            'line balance_changed',
            'line canceled',
            'rollback',
        ]);
    }
);

it('writes a line at once outside a lock', function (): void {
    [$lock, $ledger, $log] = loggedLock();

    $ledger->cancel($lock->orders[12], 'Out of stock', 'Jan (admin)');

    expect($lock->calls)->toBe([
        'line balance_changed',
        'heard BalanceChanged',
        'line canceled',
        'heard Canceled',
    ]);
    expect($log->written[1]->reason)->toBe('Out of stock');
    expect($log->written[1]->by)->toBe('Jan (admin)');
});

it(
    'lets a line that cannot be written leave the change alone',
    function (): void {
        [$lock, $ledger, $log, $logger] = loggedLock();
        $log->failure = new RuntimeException('no such table');

        $canceled = $lock->run(
            12,
            fn(Order $order): bool => $ledger->cancel($order)
        );

        expect($canceled)->toBeTrue();
        expect($lock->calls)->toBe([
            'isolate',
            'begin',
            'lock 12',
            'commit',
            'heard BalanceChanged',
            'heard Canceled',
        ]);
        expect($logger->lines)->toHaveCount(2);
    }
);

/**
 * Whether the provider's log writes the package's lines.
 *
 * @param array<string, mixed> $ecommerce
 * @return bool
 */
function packageLinesOn(array $ecommerce): bool
{
    $app = new WebContainer();
    $app->instance(
        RepositoryInterface::class,
        new Repository(['ecommerce' => $ecommerce])
    );

    (new EcommerceServiceProvider())->register($app);

    $log = $app->get(OrderLog::class);
    expect($log)->toBe($app->get(OrderLog::class));

    return (bool) (new ReflectionProperty(
        OrderLog::class,
        'enabled'
    ))->getValue($log);
}

it(
    'sends an order event when oak\'s logger cannot be built, and falls back to PHP\'s',
    function (): void {
        $app = new WebContainer();
        $app->instance(
            RepositoryInterface::class,
            new Repository(['ecommerce' => ['order_log' => true]])
        );
        $app->singleton(DispatcherInterface::class, Dispatcher::class);
        $app->set(LoggerInterface::class, static function (): never {
            throw new RuntimeException('no log file');
        });
        (new EcommerceServiceProvider())->register($app);

        $heard = [];
        $app->get(DispatcherInterface::class)->addListener(
            OrderEvent::class,
            static function (OrderEvent $event) use (&$heard): void {
                $heard[] = $event::class;
            }
        );
        // The line fails before its write: no database here.
        OrderLog::actor(static function (): never {
            throw new RuntimeException('no session');
        });

        $file = (string) tempnam(sys_get_temp_dir(), 'order-log');
        $previous = ini_set('error_log', $file);

        try {
            $app->get(OrderEvents::class)->dispatch(
                new PaymentExpired(loggedOrder())
            );
        } finally {
            ini_set('error_log', (string) $previous);
        }

        expect($heard)->toBe([PaymentExpired::class]);
        expect((string) file_get_contents($file))->toContain(
            "Order log: could not write 'payment_expired' for order 12: no session"
        );
        unlink($file);
    }
);

it(
    'binds a log that writes the package\'s lines only when told',
    function (): void {
        expect(packageLinesOn([]))->toBeFalse();
        expect(packageLinesOn(['order_log' => 'yes']))->toBeFalse();
        expect(packageLinesOn(['order_log' => true]))->toBeTrue();
    }
);

it('inlines a read-only log on the order, oldest first', function (): void {
    $inline = OrderLogManager::onOrder();
    $manager = $inline->manager_to_inline;

    expect($manager)->toBeInstanceOf(OrderLogManager::class);
    assert($manager instanceof OrderLogManager);
    expect($inline->restrict_by_foreign_key)->toBe('order');
    expect($manager->actions)->toBe([]);
    expect($manager->index->row_action)->toBeNull();
    expect(
        array_map(
            static fn($component): string => $component instanceof DateView ||
            $component instanceof StringView
                ? (string) $component->field
                : $component::class,
            $manager->index->components
        )
    )->toBe(['created', 'kind', 'by']);
});
