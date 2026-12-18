<?php

declare(strict_types=1);

/*
 * sc-12944: once somebody paid for an order, money decides its payment
 * status. The current attempt's last report decides only while nobody has
 * (Order::isPaidFor()), so a raised total, a late report on an attempt the
 * order was paid around, or a new attempt for the difference (a supplement)
 * never takes a paid order back to expired or pending, nor fires Paid again.
 *
 * Everything keeps to memory through InMemoryOrder and InMemoryPaymentLedger.
 */

use Oak\Dispatcher\Dispatcher;
use Tests\Support\CancelingGateway;
use Tests\Support\InMemoryOrder;
use Tests\Support\InMemoryPaymentLedger;
use Tnt\Ecommerce\Events\Order\Paid;
use Tnt\Ecommerce\Events\Order\PaymentCameToNothing;
use Tnt\Ecommerce\Events\Order\PaymentCanceled;
use Tnt\Ecommerce\Events\Order\PaymentExpired;
use Tnt\Ecommerce\Order\OrderState;
use Tnt\Ecommerce\Payment\EntryKind;
use Tnt\Ecommerce\Payment\Movement;
use Tnt\Ecommerce\Payment\PaymentRedirect;
use Tnt\Ecommerce\Payment\PaymentStatus;

/**
 * A placed €100 order with a live attempt `tr_1` under `fake`, and a ledger
 * over $gateway. Paid, PaymentExpired, PaymentCanceled and every
 * PaymentCameToNothing are counted into $heard.
 *
 * @param array<string, int> $heard
 * @return array{InMemoryOrder, InMemoryPaymentLedger}
 */
function paidAroundOrder(
    array &$heard = [],
    ?CancelingGateway $gateway = null
): array {
    $dispatcher = new Dispatcher();

    foreach (
        [
            Paid::class,
            PaymentExpired::class,
            PaymentCanceled::class,
            PaymentCameToNothing::class,
        ]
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

it('keeps an order paid in cash paid once its total is raised', function (
    Closure $recompute
): void {
    // The link expired, the customer paid at the counter, staff added a
    // line. tr_1 is still the current attempt and captured nothing, but
    // somebody paid for the order: money decides, not tr_1's expiry.
    $heard = [];
    [$order, $ledger] = paidAroundOrder($heard);

    reportOn($ledger, $order, PaymentStatus::Expired);
    $ledger->receive($order, 10000, 'cash');

    $order->total = 12000;
    $ledger->rebalance($order);

    $recompute($ledger, $order);

    expect($order->payment_id)->toBe('tr_1');
    expect($order->getPaymentStatus())->toBe(PaymentStatus::Paid);
    expect($heard)->toBe([
        PaymentExpired::class => 1,
        PaymentCameToNothing::class => 1,
        Paid::class => 1,
    ]);
})->with([
    'the difference partly received' => [
        fn(
            InMemoryPaymentLedger $ledger,
            InMemoryOrder $order
        ) => $ledger->receive($order, 1000, 'cash'),
    ],
    'a credit' => [
        fn(
            InMemoryPaymentLedger $ledger,
            InMemoryOrder $order
        ) => $ledger->credit($order, 500, 'coupon', 'GIFT-1'),
    ],
    'a late webhook' => [
        fn(InMemoryPaymentLedger $ledger, InMemoryOrder $order) => reportOn(
            $ledger,
            $order,
            PaymentStatus::Expired
        ),
    ],
]);

it('keeps a paid order paid through a supplement attempt', function (): void {
    // Paid €100, the total raised to €120, a new attempt for the €20: the
    // order stays paid while it runs and when it pays, and Paid fires once.
    $heard = [];
    [$order, $ledger] = paidAroundOrder($heard);

    reportOn($ledger, $order, PaymentStatus::Paid, [
        new Movement(EntryKind::Captured, 'cap_1', 10000),
    ]);

    $order->total = 12000;
    $ledger->rebalance($order);

    $ledger->start(
        $order,
        'fake',
        new PaymentRedirect('tr_2', 'https://pay.example/tr_2')
    );

    expect($order->payment_id)->toBe('tr_2');
    expect($order->getPaymentStatus())->toBe(PaymentStatus::Paid);
    expect($order->hasLiveAttempt())->toBeFalse();
    expect($order->hasPaymentUnderWay())->toBeTrue();

    reportOn($ledger, $order, PaymentStatus::Expired);

    expect($order->getPaymentStatus())->toBe(PaymentStatus::Paid);
    expect($order->hasPaymentUnderWay())->toBeFalse();

    $ledger->start(
        $order,
        'fake',
        new PaymentRedirect('tr_3', 'https://pay.example/tr_3')
    );
    reportOn($ledger, $order, PaymentStatus::Paid, [
        new Movement(EntryKind::Captured, 'cap_3', 2000),
    ]);

    expect($order->getPaymentStatus())->toBe(PaymentStatus::Paid);
    expect($order->getBalance())->toBe(0);
    expect($order->hasPaymentUnderWay())->toBeFalse();
    expect($heard)->toBe([Paid::class => 1]);
});

it('abandons a payment under way on a paid order', function (
    Closure $arrange,
    string $attempt
): void {
    // The order reads paid, so its attempt is no live one; abandon() must
    // still withdraw it, or the customer can pay a second time.
    $heard = [];
    $gateway = new CancelingGateway();
    [$order, $ledger] = paidAroundOrder($heard, $gateway);

    $arrange($ledger, $order);
    $ledger->abandon($order);

    $last = $ledger->written[count($ledger->written) - 1];
    expect($gateway->canceled)->toBe([$attempt]);
    expect($last->kind)->toBe(EntryKind::AttemptAbandoned->value);
    expect($last->payment_id)->toBe($attempt);
    expect($order->getPaymentStatus())->toBe(PaymentStatus::Paid);
    expect($order->hasPaymentUnderWay())->toBeFalse();
    expect($heard)->toBe([Paid::class => 1]);
})->with([
    'a supplement' => [
        function (InMemoryPaymentLedger $ledger, InMemoryOrder $order): void {
            reportOn($ledger, $order, PaymentStatus::Paid, [
                new Movement(EntryKind::Captured, 'cap_1', 10000),
            ]);

            $order->total = 12000;
            $ledger->rebalance($order);

            $ledger->start(
                $order,
                'fake',
                new PaymentRedirect('tr_2', 'https://pay.example/tr_2')
            );
        },
        'tr_2',
    ],
    'its attempt, paid in cash around it' => [
        fn(
            InMemoryPaymentLedger $ledger,
            InMemoryOrder $order
        ) => $ledger->receive($order, 10000, 'cash'),
        'tr_1',
    ],
]);

it('still lets a fully refunded order read its new attempt', function (): void {
    // Nobody has paid for it any more, so the attempt decides again.
    [$order, $ledger] = paidAroundOrder();

    reportOn($ledger, $order, PaymentStatus::Paid, [
        new Movement(EntryKind::Captured, 'cap_1', 10000),
        new Movement(EntryKind::Refunded, 're_1', 10000),
    ]);
    $ledger->start(
        $order,
        'fake',
        new PaymentRedirect('tr_2', 'https://pay.example/tr_2')
    );

    expect($order->isPaidFor())->toBeFalse();
    expect($order->getPaymentStatus())->toBe(PaymentStatus::Pending);
    expect($order->hasPaymentUnderWay())->toBeTrue();

    reportOn($ledger, $order, PaymentStatus::Expired);

    expect($order->getPaymentStatus())->toBe(PaymentStatus::Expired);
});

it('tells a payment under way', function (
    Closure $arrange,
    bool $underWay
): void {
    [$order, $ledger] = paidAroundOrder();

    $arrange($ledger, $order);

    expect($order->hasPaymentUnderWay())->toBe($underWay);
})->with([
    'a fresh attempt' => [fn() => null, true],
    'a pending report' => [
        fn($ledger, $order) => reportOn(
            $ledger,
            $order,
            PaymentStatus::Pending
        ),
        true,
    ],
    'expired' => [
        fn($ledger, $order) => reportOn(
            $ledger,
            $order,
            PaymentStatus::Expired
        ),
        false,
    ],
    'failed' => [
        fn($ledger, $order) => reportOn($ledger, $order, PaymentStatus::Failed),
        false,
    ],
    'abandoned' => [fn($ledger, $order) => $ledger->abandon($order), false],
    'abandoned, then reported pending' => [
        function ($ledger, $order): void {
            $ledger->abandon($order);
            reportOn($ledger, $order, PaymentStatus::Pending);
        },
        false,
    ],
    'captured, still reported pending' => [
        fn($ledger, $order) => reportOn(
            $ledger,
            $order,
            PaymentStatus::Pending,
            [new Movement(EntryKind::Captured, 'cap_1', 5000)]
        ),
        false,
    ],
    'no current attempt' => [
        function ($ledger, $order): void {
            $order->payment_id = null;
        },
        false,
    ],
]);
