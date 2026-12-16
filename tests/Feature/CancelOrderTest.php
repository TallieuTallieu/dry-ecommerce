<?php

declare(strict_types=1);

/*
 * sc-12664: a shop cancels a placed order, and a canceled order owes
 * nothing. Its balance is 0 − net: with money kept it reads as to give back
 * until a refund or a credit (a discount code worth the money kept) brings
 * net to 0. Canceling writes the state and the balance in one
 * compare-and-set and dispatches Canceled once; it moves no status and
 * writes no money. Money that arrives afterwards dispatches no Paid: a
 * canceled order is never bought. Without it a paid order canceled for a
 * code would keep owing its whole total once credited.
 *
 * Everything keeps to memory through InMemoryOrder and InMemoryPaymentLedger,
 * whose `balances` and `states` stand in for the columns.
 */

use Oak\Dispatcher\Dispatcher;
use Tests\Support\FakeBuyable;
use Tests\Support\InMemoryOrder;
use Tests\Support\InMemoryPaymentLedger;
use Tnt\Ecommerce\AlreadyCanceled;
use Tnt\Ecommerce\Events\Order\Canceled;
use Tnt\Ecommerce\Events\Order\Paid;
use Tnt\Ecommerce\Events\Order\PaymentCanceled;
use Tnt\Ecommerce\Events\Order\PaymentRefunded;
use Tnt\Ecommerce\NotPlaced;
use Tnt\Ecommerce\Order\OrderState;
use Tnt\Ecommerce\Payment\EntryKind;
use Tnt\Ecommerce\Payment\Movement;
use Tnt\Ecommerce\Payment\PaymentPosition;
use Tnt\Ecommerce\Payment\PaymentRedirect;
use Tnt\Ecommerce\Payment\PaymentStatus;

/**
 * A placed €100 order with one attempt started, and the ledger that holds
 * it; paid in full when asked. Every event a cancel touches is counted into
 * $heard.
 *
 * @param array<string, int> $heard
 * @return array{InMemoryOrder, InMemoryPaymentLedger}
 */
function orderToCancel(bool $paid, array &$heard = []): array
{
    $dispatcher = new Dispatcher();

    foreach (
        [
            Paid::class,
            PaymentRefunded::class,
            PaymentCanceled::class,
            Canceled::class,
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

    $ledger = new InMemoryPaymentLedger($dispatcher);

    $order = new InMemoryOrder();
    $order->state = OrderState::Placed->value;
    $order->total = 10000;
    $order->save();

    $ledger->start(
        $order,
        'fake',
        new PaymentRedirect('tr_1', 'https://pay.example/tr_1')
    );

    if ($paid) {
        reportOn($ledger, $order, PaymentStatus::Paid, [
            new Movement(EntryKind::Captured, 'cap_1', 10000),
        ]);
    }

    return [$order, $ledger];
}

it(
    'cancels a placed order: state, balance and Canceled, nothing else',
    function (): void {
        $heard = [];
        [$order, $ledger] = orderToCancel(true, $heard);
        $written = $ledger->kinds();
        $heard = [];

        $ledger->cancel($order);

        expect($order->getState())->toBe(OrderState::Canceled);
        expect($ledger->states[(int) $order->id])->toBe('canceled');
        expect($order->getPaymentStatus())->toBe(PaymentStatus::Paid);
        expect($ledger->statuses[(int) $order->id])->toBe('paid');
        expect($ledger->kinds())->toBe($written);
        expect($heard)->toBe([Canceled::class => 1]);
    }
);

it('cancels an order in a state word of the project\'s own', function (): void {
    // A word the package does not know reads as placed.
    [$order, $ledger] = orderToCancel(false);
    $order->state = 'shipped';

    $ledger->cancel($order);

    expect($order->getState())->toBe(OrderState::Canceled);
});

it('refuses to cancel an order with an empty state', function (): void {
    // An empty state reads as a draft, as the column's default says.
    [$order, $ledger] = orderToCancel(false);
    $order->state = '';

    expect(fn() => $ledger->cancel($order))->toThrow(NotPlaced::class);
    expect($order->state)->toBe('');
});

it('refuses to cancel a draft', function (): void {
    $ledger = new InMemoryPaymentLedger(new Dispatcher());
    $draft = new InMemoryOrder();
    $draft->state = OrderState::Draft->value;
    $draft->save();

    expect(fn() => $ledger->cancel($draft))->toThrow(
        NotPlaced::class,
        'Order #1 cannot be canceled: it is a draft, never placed.'
    );
    expect($draft->getState())->toBe(OrderState::Draft);
    expect($ledger->states)->toBe([]);
    expect($ledger->balances)->toBe([]);
});

it('cancels once however often it is asked', function (): void {
    $heard = [];
    [$order, $ledger] = orderToCancel(true, $heard);

    $ledger->cancel($order);
    $ledger->cancel($order);

    expect($order->getState())->toBe(OrderState::Canceled);
    expect($ledger->balances[(int) $order->id])->toBe(-10000);
    expect($heard)->toBe([Paid::class => 1, Canceled::class => 1]);
});

it('cancels once when two requests cancel the same order', function (): void {
    // Staff in the admin and at the desk, or one double click: each
    // request holds its own copy, read as placed.
    $heard = [];
    [$order, $ledger] = orderToCancel(true, $heard);
    $other = new InMemoryOrder();
    $other->id = $order->id;
    $other->state = OrderState::Placed->value;
    $other->total = 10000;
    foreach ($order->entries as $entry) {
        $other->keepPaymentEntry($entry);
    }

    $ledger->cancel($order);
    $ledger->cancel($other);

    expect($other->getState())->toBe(OrderState::Canceled);
    expect($ledger->balances[(int) $order->id])->toBe(-10000);
    expect($heard[Canceled::class])->toBe(1);
});

it('gives back all the money a canceled order kept', function (): void {
    [$order, $ledger] = orderToCancel(true);

    $ledger->cancel($order);

    expect($ledger->balances[(int) $order->id])->toBe(-10000);
    expect($order->getBalance())->toBe(-10000);
    expect($order->getOutstanding())->toBe(0);
    expect($order->getPaymentPosition())->toBe(PaymentPosition::Canceled);
});

it('owes nothing once a canceled order is credited', function (): void {
    // The shop's case: canceled, and a discount code worth the money kept.
    [$order, $ledger] = orderToCancel(true);

    $ledger->cancel($order);
    $ledger->credit($order, 10000, 'coupon', 'CODE-1');

    expect($ledger->balances[(int) $order->id])->toBe(0);
    expect($order->getPaymentStatus())->toBe(PaymentStatus::Paid);
    expect($order->getPaymentPosition())->toBe(PaymentPosition::Canceled);
});

it('owes nothing once a canceled order is refunded', function (): void {
    [$order, $ledger] = orderToCancel(true);

    $ledger->cancel($order);
    reportOn($ledger, $order, PaymentStatus::Paid, [
        new Movement(EntryKind::Captured, 'cap_1', 10000),
        new Movement(EntryKind::Refunded, 're_1', 10000),
    ]);

    expect($ledger->balances[(int) $order->id])->toBe(0);
    expect($order->getPaymentStatus())->toBe(PaymentStatus::Refunded);
    expect($order->getPaymentPosition())->toBe(PaymentPosition::Canceled);
});

it('keeps what a partial give-back left to give back', function (): void {
    [$order, $ledger] = orderToCancel(true);

    $ledger->cancel($order);
    $ledger->credit($order, 4000, 'coupon', 'CODE-1');

    expect($ledger->balances[(int) $order->id])->toBe(-6000);
});

it('owes nothing for a canceled order nobody paid', function (): void {
    [$order, $ledger] = orderToCancel(false);

    expect($ledger->balances[(int) $order->id])->toBe(10000);

    $ledger->cancel($order);

    expect($ledger->balances[(int) $order->id])->toBe(0);
    expect($order->getPaymentStatus())->toBe(PaymentStatus::Pending);
    expect($order->getPaymentPosition())->toBe(PaymentPosition::Canceled);
});

it(
    'takes money that arrives after the cancel as to give back, not as bought',
    function (): void {
        // A customer who pays an old checkout link after the shop canceled:
        // the status says paid, but nothing must fulfil it.
        $heard = [];
        [$order, $ledger] = orderToCancel(false, $heard);

        $ledger->cancel($order);
        reportOn($ledger, $order, PaymentStatus::Paid, [
            new Movement(EntryKind::Captured, 'cap_1', 10000),
        ]);

        expect($ledger->balances[(int) $order->id])->toBe(-10000);
        expect($order->getPaymentStatus())->toBe(PaymentStatus::Paid);
        expect($heard)->toBe([Canceled::class => 1]);
    }
);

it('still reports a canceled order refunded', function (): void {
    $heard = [];
    [$order, $ledger] = orderToCancel(true, $heard);

    $ledger->cancel($order);
    reportOn($ledger, $order, PaymentStatus::Paid, [
        new Movement(EntryKind::Captured, 'cap_1', 10000),
        new Movement(EntryKind::Refunded, 're_1', 10000),
    ]);

    expect($heard[PaymentRefunded::class])->toBe(1);
});

it('works out a canceled order\'s balance from its entries', function (): void {
    $order = new InMemoryOrder();
    $order->state = OrderState::Canceled->value;
    $order->total = 10000;

    $entry = new Tnt\Ecommerce\Model\PaymentEntry();
    $entry->kind = EntryKind::Captured->value;
    $entry->amount = 2500;
    $order->keepPaymentEntry($entry);

    expect($order->balanceFromEntries())->toBe(-2500);
});

it('never re-places a canceled order', function (): void {
    $app = new Oak\Container\Container();
    Oak\Facade::setContainer($app);
    $app->singleton(
        Oak\Contracts\Dispatcher\DispatcherInterface::class,
        Oak\Dispatcher\Dispatcher::class
    );

    [$cart, , , , $ledger] = makeCheckoutCart();
    $order = new InMemoryOrder();
    $order->created = time();
    $order->updated = time();
    $order->state = OrderState::Draft->value;

    $cart->add(new FakeBuyable('1', 2000));
    $cart->place($order);

    // Placed and unpaid: re-placeable until the shop cancels it.
    expect($order->isRePlaceable())->toBeTrue();

    $ledger->cancel($order);

    expect($order->isRePlaceable())->toBeFalse();
    expect(fn() => $cart->place($order))->toThrow(
        AlreadyCanceled::class,
        'the shop canceled it'
    );
});
