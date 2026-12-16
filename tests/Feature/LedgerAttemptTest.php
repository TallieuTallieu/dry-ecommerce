<?php

declare(strict_types=1);

/*
 * sc-12709: the ledger pays a placed order again (restart), records money
 * taken outside the gateway (receive), and ends a live attempt (abandon),
 * through the gateway's cancel() when it has one. Without them a shop wrote
 * payment_id and payment_status itself, faked a settled report for cash and
 * a canceled one to withdraw a payment link.
 *
 * Everything keeps to memory through InMemoryOrder and InMemoryPaymentLedger.
 */

use Oak\Config\Repository;
use Oak\Contracts\Config\RepositoryInterface;
use Oak\Contracts\Dispatcher\DispatcherInterface;
use Oak\Dispatcher\Dispatcher;
use Tests\Support\CancelingGateway;
use Tests\Support\FakePayment;
use Tests\Support\InMemoryOrder;
use Tests\Support\InMemoryPaymentLedger;
use Tests\Support\WebContainer;
use Tnt\Ecommerce\AlreadyCanceled;
use Tnt\Ecommerce\AlreadyPaid;
use Tnt\Ecommerce\EcommerceServiceProvider;
use Tnt\Ecommerce\Events\Order\Paid;
use Tnt\Ecommerce\Events\Order\PaymentCanceled;
use Tnt\Ecommerce\Events\Order\PaymentFailed;
use Tnt\Ecommerce\NotPlaced;
use Tnt\Ecommerce\Order\OrderState;
use Tnt\Ecommerce\Payment\EntryKind;
use Tnt\Ecommerce\Payment\Movement;
use Tnt\Ecommerce\Payment\PaymentLedger;
use Tnt\Ecommerce\Payment\PaymentPosition;
use Tnt\Ecommerce\Payment\PaymentRedirect;
use Tnt\Ecommerce\Payment\PaymentRefused;
use Tnt\Ecommerce\Payment\PaymentReport;
use Tnt\Ecommerce\Payment\PaymentStatus;

/**
 * A placed €100 order with a live attempt `tr_1` under `fake`, and a ledger
 * over $gateway. Every payment event is counted into $heard.
 *
 * @param array<string, int> $heard
 * @return array{InMemoryOrder, InMemoryPaymentLedger}
 */
function liveOrder(?CancelingGateway $gateway = null, array &$heard = []): array
{
    $dispatcher = new Dispatcher();

    foreach (
        [Paid::class, PaymentCanceled::class, PaymentFailed::class]
        as $event
    ) {
        $dispatcher->addListener($event, function () use (
            &$heard,
            $event
        ): void {
            $heard[$event] = ($heard[$event] ?? 0) + 1;
        });
    }

    $ledger = new InMemoryPaymentLedger($dispatcher, null, $gateway);

    $order = new InMemoryOrder();
    $order->state = OrderState::Placed->value;
    $order->total = 10000;
    $order->save();

    $ledger->start(
        $order,
        'fake',
        new PaymentRedirect('tr_1', 'https://pay.example/tr_1')
    );

    return [$order, $ledger];
}

/**
 * A report on `tr_1`.
 *
 * @param list<Movement> $movements
 */
function tr1(PaymentStatus $status, array $movements = []): PaymentReport
{
    return new PaymentReport('tr_1', $status, $movements);
}

// abandon()

it(
    'records the attempt abandoned when the gateway cannot cancel',
    function (): void {
        $heard = [];
        [$order, $ledger] = liveOrder(null, $heard);

        $ledger->abandon($order);

        expect($ledger->kinds())->toBe([
            'attempt_started',
            'attempt_abandoned',
        ]);
        expect($ledger->written[1]->payment_id)->toBe('tr_1');
        expect($ledger->written[1]->provider)->toBe('fake');
        expect($order->getPaymentStatus())->toBe(PaymentStatus::Canceled);
        expect($order->hasLiveAttempt())->toBeFalse();
        expect($heard)->toBe([PaymentCanceled::class => 1]);
    }
);

it(
    'records the attempt abandoned when the gateway says nothing',
    function (): void {
        $gateway = new CancelingGateway();
        [$order, $ledger] = liveOrder($gateway);

        $ledger->abandon($order);

        expect($gateway->canceled)->toBe(['tr_1']);
        expect($ledger->kinds())->toBe([
            'attempt_started',
            'attempt_abandoned',
        ]);
        expect($order->getPaymentStatus())->toBe(PaymentStatus::Canceled);
    }
);

it('follows what the gateway reports of the cancel', function (
    PaymentReport $report,
    PaymentStatus $expected,
    array $kinds
): void {
    $gateway = new CancelingGateway();
    $gateway->reports['tr_1'] = $report;
    [$order, $ledger] = liveOrder($gateway);

    $ledger->abandon($order);

    expect($order->getPaymentStatus())->toBe($expected);
    expect($ledger->kinds())->toBe(['attempt_started', ...$kinds]);
})->with([
    'canceled' => [
        tr1(PaymentStatus::Canceled),
        PaymentStatus::Canceled,
        ['status_reported'],
    ],
    'already expired' => [
        tr1(PaymentStatus::Expired),
        PaymentStatus::Expired,
        ['status_reported'],
    ],
    'paid meanwhile' => [
        tr1(PaymentStatus::Paid, [
            new Movement(EntryKind::Captured, 'tr_1', 10000),
        ]),
        PaymentStatus::Paid,
        ['captured', 'status_reported'],
    ],
    'still open' => [
        tr1(PaymentStatus::Pending),
        PaymentStatus::Canceled,
        ['attempt_abandoned'],
    ],
]);

it('asks no gateway of another provider', function (): void {
    $gateway = new CancelingGateway('other');
    [$order, $ledger] = liveOrder($gateway);

    $ledger->abandon($order);

    expect($gateway->canceled)->toBe([]);
    expect($ledger->kinds())->toBe(['attempt_started', 'attempt_abandoned']);
});

it('does nothing without a live attempt', function (): void {
    $gateway = new CancelingGateway();
    [$order, $ledger] = liveOrder($gateway);
    reportOn($ledger, $order, PaymentStatus::Failed);
    $written = $ledger->kinds();

    $ledger->abandon($order);

    expect($gateway->canceled)->toBe([]);
    expect($ledger->kinds())->toBe($written);
    expect($order->getPaymentStatus())->toBe(PaymentStatus::Failed);
});

it('keeps an abandoned attempt canceled whatever is reported', function (
    PaymentStatus $reported
): void {
    [$order, $ledger] = liveOrder();
    $ledger->abandon($order);

    reportOn($ledger, $order, $reported);

    expect($order->getPaymentStatus())->toBe(PaymentStatus::Canceled);
})->with([
    'pending' => PaymentStatus::Pending,
    'expired' => PaymentStatus::Expired,
    'failed' => PaymentStatus::Failed,
]);

it('lets money arriving after an abandon pay the order', function (): void {
    $heard = [];
    [$order, $ledger] = liveOrder(null, $heard);
    $ledger->abandon($order);

    reportOn($ledger, $order, PaymentStatus::Paid, [
        new Movement(EntryKind::Captured, 'tr_1', 10000),
    ]);

    expect($order->getPaymentStatus())->toBe(PaymentStatus::Paid);
    expect($ledger->balances[(int) $order->id])->toBe(0);
    expect($heard[Paid::class] ?? 0)->toBe(1);
});

it(
    'reads money arriving after an abandon as to give back once the order is paid otherwise',
    function (): void {
        [$order, $ledger] = liveOrder();
        $ledger->abandon($order);
        $ledger->receive($order, 10000, 'cash');

        $ledger->apply(
            $order,
            'fake',
            tr1(PaymentStatus::Paid, [
                new Movement(EntryKind::Captured, 'tr_1', 10000),
            ])
        );

        expect($order->getPaymentStatus())->toBe(PaymentStatus::Paid);
        expect($order->getBalance())->toBe(-10000);
        expect($order->getPaymentPosition())->toBe(PaymentPosition::ToGiveBack);
    }
);

it(
    'reads money arriving after an abandon as to give back on a canceled order',
    function (): void {
        $heard = [];
        [$order, $ledger] = liveOrder(null, $heard);
        $ledger->abandon($order);
        $ledger->cancel($order);

        reportOn($ledger, $order, PaymentStatus::Paid, [
            new Movement(EntryKind::Captured, 'tr_1', 10000),
        ]);

        expect($order->getBalance())->toBe(-10000);
        expect($order->getToGiveBack())->toBe(10000);
        expect($heard[Paid::class] ?? 0)->toBe(0);
    }
);

it('builds the container ledger with the bound gateway', function (): void {
    $app = new WebContainer();
    $app->instance(
        RepositoryInterface::class,
        new Repository([
            'ecommerce' => ['payment' => CancelingGateway::class],
        ])
    );
    $app->singleton(DispatcherInterface::class, Dispatcher::class);

    (new EcommerceServiceProvider())->register($app);

    /** @var PaymentLedger $ledger */
    $ledger = $app->get(PaymentLedger::class);
    /** @var CancelingGateway $gateway */
    $gateway = $app->get(Tnt\Ecommerce\Contracts\PaymentInterface::class);

    $order = new InMemoryOrder();
    $order->state = OrderState::Placed->value;
    $order->payment_id = 'tr_1';
    $order->payment_status = PaymentStatus::Pending->value;

    // The real ledger writes to the database: stop at the gateway.
    $gateway->reports['tr_1'] = tr1(PaymentStatus::Canceled);

    try {
        $ledger->abandon($order);
    } catch (Throwable) {
        // No connection behind apply()'s writes.
    }

    expect($gateway->canceled)->toBe(['tr_1']);
});

// restart()

it('pays a failed order again with a fresh attempt', function (): void {
    [$order, $ledger] = liveOrder();
    reportOn($ledger, $order, PaymentStatus::Failed);
    $payment = new FakePayment();

    $outcome = $ledger->restart($order, $payment);

    expect($outcome)->toBeInstanceOf(PaymentRedirect::class);
    expect($payment->paid)->toBe([$order]);
    expect($order->payment_id)->toBe('tr_fake_1');
    expect($order->getPaymentStatus())->toBe(PaymentStatus::Pending);
    expect($ledger->kinds())->toBe([
        'attempt_started',
        'status_reported',
        'attempt_started',
    ]);
});

it(
    'abandons the live attempt before paying again, and supersedes it',
    function (): void {
        $heard = [];
        [$order, $ledger] = liveOrder(null, $heard);

        $ledger->restart($order, new FakePayment());

        expect($ledger->kinds())->toBe([
            'attempt_started',
            'attempt_abandoned',
            'attempt_started',
        ]);
        expect($order->payment_id)->toBe('tr_fake_1');
        expect($order->getPaymentStatus())->toBe(PaymentStatus::Pending);
        expect($heard)->toBe([PaymentCanceled::class => 1]);
    }
);

it(
    'refuses to pay again once the live attempt turns out paid',
    function (): void {
        $gateway = new CancelingGateway();
        $gateway->reports['tr_1'] = tr1(PaymentStatus::Paid, [
            new Movement(EntryKind::Captured, 'tr_1', 10000),
        ]);
        [$order, $ledger] = liveOrder($gateway);
        $payment = new FakePayment();

        expect(fn() => $ledger->restart($order, $payment))->toThrow(
            AlreadyPaid::class
        );
        expect($order->getPaymentStatus())->toBe(PaymentStatus::Paid);
        expect($order->payment_id)->toBe('tr_1');
        expect($payment->paid)->toBe([]);
    }
);

it('refuses to pay an order paid in full or in part again', function (
    int $captured
): void {
    [$order, $ledger] = liveOrder();
    reportOn($ledger, $order, PaymentStatus::Paid, [
        new Movement(EntryKind::Captured, 'tr_1', $captured),
    ]);
    $payment = new FakePayment();

    expect(fn() => $ledger->restart($order, $payment))->toThrow(
        AlreadyPaid::class,
        "cannot be paid again: its payment status is 'paid'"
    );
    expect($payment->paid)->toBe([]);
})->with(['in full' => 10000, 'in part' => 4000]);

it('pays a fully refunded order again', function (): void {
    [$order, $ledger] = liveOrder();
    reportOn($ledger, $order, PaymentStatus::Refunded, [
        new Movement(EntryKind::Captured, 'tr_1', 10000),
        new Movement(EntryKind::Refunded, 're_1', 10000),
    ]);

    $ledger->restart($order, new FakePayment());

    expect($order->payment_id)->toBe('tr_fake_1');
    expect($order->getPaymentStatus())->toBe(PaymentStatus::Pending);
});

it('refuses to pay a canceled order or a draft again', function (): void {
    [$canceled, $ledger] = liveOrder();
    $ledger->cancel($canceled);

    $draft = new InMemoryOrder();
    $draft->state = OrderState::Draft->value;

    expect(fn() => $ledger->restart($canceled, new FakePayment()))->toThrow(
        AlreadyCanceled::class,
        'cannot be paid again'
    );
    expect(fn() => $ledger->restart($draft, new FakePayment()))->toThrow(
        NotPlaced::class,
        'cannot be paid again'
    );
});

it(
    'dispatches PaymentFailed again when the new attempt is refused',
    function (): void {
        $heard = [];
        [$order, $ledger] = liveOrder(null, $heard);
        reportOn($ledger, $order, PaymentStatus::Failed);
        $payment = new FakePayment();
        $payment->outcome = new PaymentRefused();

        $ledger->restart($order, $payment);

        expect($order->getPaymentStatus())->toBe(PaymentStatus::Failed);
        expect($order->payment_id)->toBeNull();
        expect($heard[PaymentFailed::class])->toBe(2);
    }
);

// receive()

it(
    'records money taken outside the gateway as a manual capture',
    function (): void {
        $heard = [];
        [$order, $ledger] = liveOrder(null, $heard);
        $ledger->abandon($order);

        $ledger->receive($order, 10000, 'cash', 'till-7');

        $entry = $ledger->written[2];
        expect($entry->kind)->toBe(EntryKind::Captured->value);
        expect($entry->provider)->toBe(PaymentLedger::PROVIDER_MANUAL);
        expect($entry->payment_id)->toBe('till-7');
        expect($entry->reference)->toBe('till-7');
        expect($entry->getAmount())->toBe(10000);
        expect($entry->getMethod())->toBe('cash');
        expect($order->payment_id)->toBe('tr_1');
        expect($order->getPaymentStatus())->toBe(PaymentStatus::Paid);
        expect($order->getPaymentMethod())->toBe('cash');
        expect($ledger->balances[(int) $order->id])->toBe(0);
        expect($heard[Paid::class])->toBe(1);
    }
);

it('makes a reference when none is given', function (): void {
    [$order, $ledger] = liveOrder();

    $ledger->receive($order, 10000, 'cash');
    $ledger->receive($order, 500, 'cash');

    expect($ledger->written[1]->reference)->toStartWith('manual_');
    expect($ledger->written[2]->reference)->not->toBe(
        $ledger->written[1]->reference
    );
});

it('receives the same reference once', function (): void {
    [$order, $ledger] = liveOrder();

    $ledger->receive($order, 10000, 'cash', 'till-7');
    $ledger->receive($order, 10000, 'cash', 'till-7');

    expect($ledger->kinds())->toBe(['attempt_started', 'captured']);
});

it('refuses a negative amount received', function (): void {
    [$order, $ledger] = liveOrder();

    expect(fn() => $ledger->receive($order, -1, 'cash'))->toThrow(
        InvalidArgumentException::class
    );
    expect($ledger->kinds())->toBe(['attempt_started']);
});
