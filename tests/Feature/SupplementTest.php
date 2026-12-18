<?php

declare(strict_types=1);

/*
 * sc-12710: a supplement — a payment for the balance due, beside the order's
 * first payment. startSupplement() abandons whatever is under way, then
 * starts one for the whole balance due through a gateway's supplement(). One
 * is live at a time; money on an earlier one still lands through the webhook,
 * found by its entries.
 *
 * Everything keeps to memory through InMemoryOrder and InMemoryPaymentLedger.
 */

use Oak\Dispatcher\Dispatcher;
use Tests\Support\FakePayment;
use Tests\Support\InMemoryOrder;
use Tests\Support\InMemoryPaymentLedger;
use Tests\Support\InMemoryPaymentWebhook;
use Tests\Support\SupplementingGateway;
use Tnt\Ecommerce\AlreadyCanceled;
use Tnt\Ecommerce\Events\Order\Paid;
use Tnt\Ecommerce\Events\Order\PaymentCanceled;
use Tnt\Ecommerce\Events\Order\PaymentFailed;
use Tnt\Ecommerce\NoBalanceDue;
use Tnt\Ecommerce\NotPlaced;
use Tnt\Ecommerce\NotSupplementable;
use Tnt\Ecommerce\Order\OrderState;
use Tnt\Ecommerce\Payment\EntryKind;
use Tnt\Ecommerce\Payment\Movement;
use Tnt\Ecommerce\Payment\NullPayment;
use Tnt\Ecommerce\Payment\PaymentPosition;
use Tnt\Ecommerce\Payment\PaymentRedirect;
use Tnt\Ecommerce\Payment\PaymentRefused;
use Tnt\Ecommerce\Payment\PaymentReport;
use Tnt\Ecommerce\Payment\PaymentStatus;

/**
 * A placed €100 order paid on `tr_1` under `fake`, its total then raised to
 * €120, and a ledger over $gateway: €20 balance due. Paid, PaymentFailed and
 * PaymentCanceled are counted into $heard.
 *
 * @param array<string, int> $heard
 * @return array{InMemoryOrder, InMemoryPaymentLedger}
 */
function owingOrder(SupplementingGateway $gateway, array &$heard = []): array
{
    $dispatcher = new Dispatcher();

    foreach (
        [Paid::class, PaymentFailed::class, PaymentCanceled::class]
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
    reportOn($ledger, $order, PaymentStatus::Paid, [
        new Movement(EntryKind::Captured, 'tr_1', 10000),
    ]);

    $order->total = 12000;
    $ledger->rebalance($order);

    return [$order, $ledger];
}

/**
 * A paid report on $paymentId, capturing $cents under its own id.
 *
 * @param string $paymentId
 * @param int $cents
 * @return PaymentReport
 */
function paidOn(string $paymentId, int $cents): PaymentReport
{
    return new PaymentReport($paymentId, PaymentStatus::Paid, [
        new Movement(EntryKind::Captured, $paymentId, $cents),
    ]);
}

it(
    'starts a supplement for the balance due beside the first payment',
    function (): void {
        $heard = [];
        $gateway = new SupplementingGateway();
        [$order, $ledger] = owingOrder($gateway, $heard);

        $outcome = $ledger->startSupplement($order, $gateway);

        expect($outcome)->toBeInstanceOf(PaymentRedirect::class);
        expect($gateway->supplemented)->toBe([2000]);
        expect($gateway->paid)->toBe(0);
        expect($order->payment_id)->toBe('tr_fake_1');
        expect($ledger->kinds())->toBe([
            'attempt_started',
            'captured',
            'status_reported',
            'attempt_started',
        ]);
        expect($order->getPaymentStatus())->toBe(PaymentStatus::Paid);
        expect($order->hasPaymentUnderWay())->toBeTrue();
        expect($order->getPaymentPosition())->toBe(PaymentPosition::BalanceDue);

        reportOn($ledger, $order, PaymentStatus::Paid, [
            new Movement(EntryKind::Captured, 'tr_fake_1', 2000),
        ]);

        expect($order->getPaymentStatus())->toBe(PaymentStatus::Paid);
        expect($order->getBalance())->toBe(0);
        expect($order->hasPaymentUnderWay())->toBeFalse();
        expect($heard)->toBe([Paid::class => 1]);
    }
);

it('takes a supplement on the spot through NullPayment', function (): void {
    $heard = [];
    [$order, $ledger] = owingOrder(new SupplementingGateway(), $heard);

    $ledger->startSupplement($order, new NullPayment());

    $capture = $ledger->written[count($ledger->written) - 2];
    expect($capture->kind)->toBe(EntryKind::Captured->value);
    expect($capture->provider)->toBe('null');
    expect($capture->getAmount())->toBe(2000);
    expect($order->payment_id)->toBe($capture->payment_id);
    expect($order->getBalance())->toBe(0);
    expect($order->getPaymentStatus())->toBe(PaymentStatus::Paid);
    expect($heard)->toBe([Paid::class => 1]);
});

it(
    'refuses a gateway that cannot supplement, before writing anything',
    function (): void {
        [$order, $ledger] = owingOrder(new SupplementingGateway());
        $written = count($ledger->written);
        $payment = new FakePayment();

        expect(fn() => $ledger->startSupplement($order, $payment))->toThrow(
            NotSupplementable::class,
            'cannot start a supplement'
        );
        expect($payment->paid)->toBe([]);
        expect($ledger->written)->toHaveCount($written);
    }
);

it('refuses to supplement a draft or a canceled order', function (): void {
    $gateway = new SupplementingGateway();
    [$canceled, $ledger] = owingOrder($gateway);
    $ledger->cancel($canceled);

    $draft = new InMemoryOrder();
    $draft->state = OrderState::Draft->value;

    expect(fn() => $ledger->startSupplement($draft, $gateway))->toThrow(
        NotPlaced::class,
        'cannot take a supplement'
    );
    expect(fn() => $ledger->startSupplement($canceled, $gateway))->toThrow(
        AlreadyCanceled::class,
        'cannot take a supplement'
    );
    expect($gateway->supplemented)->toBe([]);
});

it('refuses an order without a balance due', function (
    Closure $arrange,
    string $message
): void {
    $gateway = new SupplementingGateway();
    [$order, $ledger] = owingOrder($gateway);
    $arrange($ledger, $order);

    expect(fn() => $ledger->startSupplement($order, $gateway))->toThrow(
        NoBalanceDue::class,
        $message
    );
    expect($gateway->supplemented)->toBe([]);
})->with([
    'nothing due' => [
        function (InMemoryPaymentLedger $ledger, InMemoryOrder $order): void {
            $order->total = 10000;
            $ledger->rebalance($order);
        },
        'nothing is due',
    ],
    'money to give back' => [
        function (InMemoryPaymentLedger $ledger, InMemoryOrder $order): void {
            $order->total = 8000;
            $ledger->rebalance($order);
        },
        'nothing is due',
    ],
    'partially refunded' => [
        fn(InMemoryPaymentLedger $ledger, InMemoryOrder $order) => reportOn(
            $ledger,
            $order,
            PaymentStatus::Paid,
            [new Movement(EntryKind::Refunded, 're_1', 1000)]
        ),
        'partially refunded',
    ],
]);

it(
    'refuses an order nobody paid for without abandoning its payment',
    function (): void {
        $gateway = new SupplementingGateway();
        $ledger = new InMemoryPaymentLedger(new Dispatcher(), null, $gateway);
        $order = new InMemoryOrder();
        $order->state = OrderState::Placed->value;
        $order->total = 10000;
        $order->save();
        $ledger->start(
            $order,
            'fake',
            new PaymentRedirect('tr_1', 'https://pay.example/tr_1')
        );

        expect(fn() => $ledger->startSupplement($order, $gateway))->toThrow(
            NoBalanceDue::class,
            'restart()'
        );
        expect($gateway->canceled)->toBe([]);
        expect($order->hasPaymentUnderWay())->toBeTrue();
        expect($gateway->supplemented)->toBe([]);
    }
);

it('abandons the live supplement before starting the next', function (): void {
    $heard = [];
    $gateway = new SupplementingGateway();
    [$order, $ledger] = owingOrder($gateway, $heard);

    $ledger->startSupplement($order, $gateway);
    $ledger->startSupplement($order, $gateway);

    expect($gateway->canceled)->toBe(['tr_fake_1']);
    expect($gateway->supplemented)->toBe([2000, 2000]);
    expect(array_slice($ledger->kinds(), 3))->toBe([
        'attempt_started',
        'attempt_abandoned',
        'attempt_started',
    ]);
    expect($ledger->written[4]->payment_id)->toBe('tr_fake_1');
    expect($order->payment_id)->toBe('tr_fake_2');
    expect($order->getPaymentStatus())->toBe(PaymentStatus::Paid);
    expect($order->hasPaymentUnderWay())->toBeTrue();
    expect($heard)->toBe([Paid::class => 1]);
});

it(
    'lands a supplement paid meanwhile, and then finds nothing due',
    function (): void {
        $heard = [];
        $gateway = new SupplementingGateway();
        [$order, $ledger] = owingOrder($gateway, $heard);

        $ledger->startSupplement($order, $gateway);
        $gateway->reports['tr_fake_1'] = paidOn('tr_fake_1', 2000);

        expect(fn() => $ledger->startSupplement($order, $gateway))->toThrow(
            NoBalanceDue::class,
            'nothing is due'
        );
        expect($gateway->canceled)->toBe(['tr_fake_1']);
        expect($gateway->supplemented)->toBe([2000]);
        expect($order->getBalance())->toBe(0);
        expect($order->getPaymentStatus())->toBe(PaymentStatus::Paid);
        expect($heard)->toBe([Paid::class => 1]);
    }
);

it(
    'lands money on an earlier supplement through the webhook, and reads an over-payment as to give back',
    function (): void {
        $heard = [];
        $gateway = new SupplementingGateway();
        [$order, $ledger] = owingOrder($gateway, $heard);
        $webhook = new InMemoryPaymentWebhook($gateway, $ledger);

        $ledger->startSupplement($order, $gateway);
        $ledger->startSupplement($order, $gateway);

        // The first checkout stayed open in another tab and was paid after
        // all: it lands as a capture, and the newer one is not abandoned.
        $gateway->reports['tr_fake_1'] = paidOn('tr_fake_1', 2000);
        $webhook->handle('tr_fake_1');

        expect($order->getBalance())->toBe(0);
        expect($order->payment_id)->toBe('tr_fake_2');
        expect($order->hasPaymentUnderWay())->toBeTrue();

        $gateway->reports['tr_fake_2'] = paidOn('tr_fake_2', 2000);
        $webhook->handle('tr_fake_2');

        expect($order->getBalance())->toBe(-2000);
        expect($order->getPaymentStatus())->toBe(PaymentStatus::Paid);
        expect($order->getPaymentPosition())->toBe(PaymentPosition::ToGiveBack);
        expect($heard)->toBe([Paid::class => 1]);
    }
);

it('keeps a paid order paid when a payment is refused before an id', function (
    Closure $refuse
): void {
    $heard = [];
    $gateway = new SupplementingGateway();
    [$order, $ledger] = owingOrder($gateway, $heard);
    $written = count($ledger->written);

    $refuse($ledger, $order, $gateway);

    expect($ledger->written)->toHaveCount($written);
    expect($order->payment_id)->toBe('tr_1');
    expect($order->getPaymentStatus())->toBe(PaymentStatus::Paid);
    expect($order->getPaymentPosition())->toBe(PaymentPosition::BalanceDue);
    expect($heard)->toBe([Paid::class => 1]);
})->with([
    'start()' => [
        fn(
            InMemoryPaymentLedger $ledger,
            InMemoryOrder $order
        ) => $ledger->start($order, 'fake', new PaymentRefused()),
    ],
    'startSupplement()' => [
        function (
            InMemoryPaymentLedger $ledger,
            InMemoryOrder $order,
            SupplementingGateway $gateway
        ): void {
            $gateway->outcome = new PaymentRefused();
            $ledger->startSupplement($order, $gateway);
        },
    ],
]);
