<?php

declare(strict_types=1);

/*
 * The order's balance: its frozen total less the money kept, stored in
 * `ecommerce_order.balance` by the ledger.
 *
 * sc-12652: a shop that edits a paid order's lines changes its total after
 * payment. The status rightly stays paid, so only the balance can say what
 * is still owed or owed back, and a list of orders still owing needs it as a
 * column rather than a ledger sum per row. A give-back other than a refund
 * (a discount code worth the difference) is a `credited` entry, which lowers
 * the balance without ever reading as a refund.
 *
 * Everything keeps to memory through InMemoryOrder and InMemoryPaymentLedger,
 * whose `balances` stands in for the column.
 */

use Oak\Dispatcher\Dispatcher;
use Tests\Support\InMemoryOrder;
use Tests\Support\InMemoryPaymentLedger;
use Tnt\Ecommerce\Events\Order\Paid;
use Tnt\Ecommerce\Events\Order\PaymentPartiallyRefunded;
use Tnt\Ecommerce\Events\Order\PaymentRefunded;
use Tnt\Ecommerce\Order\OrderState;
use Tnt\Ecommerce\Payment\EntryKind;
use Tnt\Ecommerce\Payment\Movement;
use Tnt\Ecommerce\Payment\PaymentRedirect;
use Tnt\Ecommerce\Payment\PaymentRefused;
use Tnt\Ecommerce\Payment\PaymentStatus;

/**
 * A placed €100 order with one attempt started, and the ledger that holds
 * it. The status events are counted per class into $heard.
 *
 * @param array<string, int> $heard
 * @return array{InMemoryOrder, InMemoryPaymentLedger}
 */
function balancedOrder(array &$heard = []): array
{
    $dispatcher = new Dispatcher();

    foreach (
        [Paid::class, PaymentRefunded::class, PaymentPartiallyRefunded::class]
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

    return [$order, $ledger];
}

/**
 * The order's balance as the column holds it.
 *
 * @param InMemoryPaymentLedger $ledger
 * @param InMemoryOrder $order
 * @return int|null
 */
function storedBalance(
    InMemoryPaymentLedger $ledger,
    InMemoryOrder $order
): ?int {
    return $ledger->balances[(int) $order->id] ?? null;
}

it('owes the whole total once an attempt starts', function (): void {
    [$order, $ledger] = balancedOrder();

    expect(storedBalance($ledger, $order))->toBe(10000);
    expect($order->getBalance())->toBe(10000);
    expect($order->getOutstanding())->toBe(10000);
});

it('owes nothing once the total is paid', function (): void {
    [$order, $ledger] = balancedOrder();

    reportOn($ledger, $order, PaymentStatus::Paid, [
        new Movement(EntryKind::Captured, 'cap_1', 10000),
    ]);

    expect($order->getPaymentStatus())->toBe(PaymentStatus::Paid);
    expect(storedBalance($ledger, $order))->toBe(0);
    expect($order->getOutstanding())->toBe(0);
});

it('owes what a partial refund gave back', function (): void {
    [$order, $ledger] = balancedOrder();

    reportOn($ledger, $order, PaymentStatus::Paid, [
        new Movement(EntryKind::Captured, 'cap_1', 10000),
        new Movement(EntryKind::Refunded, 're_1', 100),
    ]);

    expect($order->getPaymentStatus())->toBe(PaymentStatus::PartiallyRefunded);
    expect(storedBalance($ledger, $order))->toBe(100);
    expect($order->getOutstanding())->toBe(100);
});

it('follows a chargeback and its reversal', function (): void {
    [$order, $ledger] = balancedOrder();

    reportOn($ledger, $order, PaymentStatus::Paid, [
        new Movement(EntryKind::Captured, 'cap_1', 10000),
        new Movement(EntryKind::Chargeback, 'chb_1', 10000),
    ]);

    expect(storedBalance($ledger, $order))->toBe(10000);

    reportOn($ledger, $order, PaymentStatus::Paid, [
        new Movement(EntryKind::Captured, 'cap_1', 10000),
        new Movement(EntryKind::Chargeback, 'chb_1', 10000),
        new Movement(EntryKind::ChargebackReversed, 'chb_1', 10000),
    ]);

    expect(storedBalance($ledger, $order))->toBe(0);
});

it('writes the balance when a refusal leaves no attempt', function (): void {
    // start()'s one path that writes no entry and settles directly.
    $ledger = new InMemoryPaymentLedger(new Dispatcher());
    $order = new InMemoryOrder();
    $order->state = OrderState::Placed->value;
    $order->total = 2500;
    $order->save();

    $ledger->start($order, 'fake', new PaymentRefused());

    expect($order->getPaymentStatus())->toBe(PaymentStatus::Failed);
    expect(storedBalance($ledger, $order))->toBe(2500);
});

it(
    'owes the difference when the total rises after payment, still paid',
    function (): void {
        $heard = [];
        [$order, $ledger] = balancedOrder($heard);

        reportOn($ledger, $order, PaymentStatus::Paid, [
            new Movement(EntryKind::Captured, 'cap_1', 10000),
        ]);

        $order->total = 12000;
        $ledger->rebalance($order);

        expect(storedBalance($ledger, $order))->toBe(2000);
        expect($order->getOutstanding())->toBe(2000);
        expect($order->getPaymentStatus())->toBe(PaymentStatus::Paid);

        // A later report re-derives, and money short of the total is still
        // no refund.
        $ledger->recompute($order);

        expect($order->getPaymentStatus())->toBe(PaymentStatus::Paid);
        expect($heard)->toBe([Paid::class => 1]);
    }
);

it(
    'owes money back when the total comes down after payment',
    function (): void {
        [$order, $ledger] = balancedOrder();

        reportOn($ledger, $order, PaymentStatus::Paid, [
            new Movement(EntryKind::Captured, 'cap_1', 10000),
        ]);

        $order->total = 8000;
        $ledger->rebalance($order);

        expect(storedBalance($ledger, $order))->toBe(-2000);
        expect($order->getBalance())->toBe(-2000);
        expect($order->getOutstanding())->toBe(0);
        expect($order->getPaymentStatus())->toBe(PaymentStatus::Paid);
    }
);

it('credits a give-back without reading it as a refund', function (): void {
    // The total came down by €20 and the shop gave a discount code worth it:
    // the balance is settled, the order still paid, nothing refunded.
    $heard = [];
    [$order, $ledger] = balancedOrder($heard);

    reportOn($ledger, $order, PaymentStatus::Paid, [
        new Movement(EntryKind::Captured, 'cap_1', 10000),
    ]);

    $order->total = 8000;
    $ledger->rebalance($order);
    $ledger->credit($order, 2000, 'coupon', 'GIVEBACK-1');

    expect(storedBalance($ledger, $order))->toBe(0);
    expect($order->getPaymentStatus())->toBe(PaymentStatus::Paid);
    expect($order->getCredited())->toBe(2000);
    expect($order->getReturned())->toBe(0);
    expect($order->getNet())->toBe(8000);
    expect($order->isRePlaceable())->toBeFalse();
    expect($heard)->toBe([Paid::class => 1]);

    $entry = $ledger->written[count($ledger->written) - 1];

    expect($entry->kind)->toBe(EntryKind::Credited->value);
    expect($entry->provider)->toBe('coupon');
    expect($entry->payment_id)->toBe('GIVEBACK-1');
    expect($entry->reference)->toBe('GIVEBACK-1');
    expect($entry->getAmount())->toBe(2000);
});

it('keeps an order paid when credited in full', function (): void {
    // Credited with no total come down: the balance owes it all again, but
    // the derivation reads refunds, and none happened.
    [$order, $ledger] = balancedOrder();

    reportOn($ledger, $order, PaymentStatus::Paid, [
        new Movement(EntryKind::Captured, 'cap_1', 10000),
    ]);

    $ledger->credit($order, 10000, 'coupon', 'GIVEBACK-1');

    expect($order->getPaymentStatus())->toBe(PaymentStatus::Paid);
    expect(storedBalance($ledger, $order))->toBe(10000);
});

it('writes a credit once per reference', function (): void {
    [$order, $ledger] = balancedOrder();

    reportOn($ledger, $order, PaymentStatus::Paid, [
        new Movement(EntryKind::Captured, 'cap_1', 10000),
    ]);

    $order->total = 8000;
    $ledger->credit($order, 2000, 'coupon', 'GIVEBACK-1');
    $ledger->credit($order, 2000, 'coupon', 'GIVEBACK-1');

    expect(
        array_count_values($ledger->kinds())[EntryKind::Credited->value]
    )->toBe(1);
    expect(storedBalance($ledger, $order))->toBe(0);
});

it('refuses a negative credit', function (): void {
    [$order, $ledger] = balancedOrder();

    $ledger->credit($order, -1, 'coupon', 'GIVEBACK-1');
})->throws(InvalidArgumentException::class);

it('rebalances without moving the status', function (): void {
    // €1 refunded, then the total comes down to the €99 kept. recompute()
    // would now read paid in full; rebalance() leaves the status alone and
    // dispatches nothing — the shop calls it after editing lines.
    $heard = [];
    [$order, $ledger] = balancedOrder($heard);

    reportOn($ledger, $order, PaymentStatus::Paid, [
        new Movement(EntryKind::Captured, 'cap_1', 10000),
        new Movement(EntryKind::Refunded, 're_1', 100),
    ]);

    $order->total = 9900;
    $saves = $order->saveCount;
    $ledger->rebalance($order);

    expect(storedBalance($ledger, $order))->toBe(0);
    expect($order->getPaymentStatus())->toBe(PaymentStatus::PartiallyRefunded);
    expect($order->saveCount)->toBe($saves);
    expect($heard)->toBe([PaymentPartiallyRefunded::class => 1]);
});

it('reads the column alone, never the entries', function (): void {
    // A stored balance is what a list filtered on, so a label reads it too:
    // an empty column is 0, not worked out from the total and the entries.
    $order = new InMemoryOrder();
    $order->total = 10000;

    expect($order->getBalance())->toBe(0);
    expect($order->balanceFromEntries())->toBe(10000);

    $order->balance = 2500;

    expect($order->getBalance())->toBe(2500);
    expect($order->getOutstanding())->toBe(2500);

    $order->balance = -500;

    expect($order->getOutstanding())->toBe(0);
});
