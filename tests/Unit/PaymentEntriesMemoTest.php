<?php

declare(strict_types=1);

/*
 * sc-12707: an order reads its payment entries once and remembers them, so
 * its money figures cost one query, not one per figure. The ledger forgets
 * them at each entry point, so rows another request wrote still count.
 */

use Oak\Dispatcher\Dispatcher;
use Tests\Support\InMemoryOrder;
use Tests\Support\InMemoryPaymentLedger;
use Tnt\Ecommerce\Model\PaymentEntry;
use Tnt\Ecommerce\Order\OrderState;
use Tnt\Ecommerce\Payment\EntryKind;
use Tnt\Ecommerce\Payment\Movement;
use Tnt\Ecommerce\Payment\PaymentReport;
use Tnt\Ecommerce\Payment\PaymentStatus;

/**
 * A saved placed order of €100 whose table holds one capture of $paid cents.
 *
 * @param int $paid
 * @return InMemoryOrder
 */
function orderHoldingCapture(int $paid): InMemoryOrder
{
    $order = new InMemoryOrder();
    $order->id = 1;
    $order->state = OrderState::Placed->value;
    $order->total = 10000;
    $order->payment_id = 'tr_1';
    $order->payment_status = PaymentStatus::Pending->value;
    $order->keepPaymentEntry(memoCapture($paid));

    return $order;
}

/**
 * @param int $amount
 * @return PaymentEntry
 */
function memoCapture(int $amount): PaymentEntry
{
    $entry = new PaymentEntry();
    $entry->provider = 'fake';
    $entry->payment_id = 'tr_1';
    $entry->kind = EntryKind::Captured->value;
    $entry->amount = $amount;
    $entry->reference = 'cap_' . $amount;

    return $entry;
}

it('reads the entries once for every money figure', function (): void {
    $order = orderHoldingCapture(10000);

    expect($order->getNet())->toBe(10000);
    expect($order->fetches)->toBe(1);

    $order->getNet();
    $order->hasCapture();
    $order->getBalance();
    $order->getFirstCapture();
    (new InMemoryPaymentLedger(new Dispatcher()))->derive($order);

    expect($order->fetches)->toBe(1);
});

it('reads the entries again once forgotten', function (): void {
    $order = orderHoldingCapture(4000);
    $order->getNet();

    $order->keepPaymentEntry(memoCapture(6000));
    expect($order->getNet())->toBe(4000);

    $order->forgetPaymentEntries();
    expect($order->getNet())->toBe(10000);
    expect($order->fetches)->toBe(2);
});

it(
    'sees the rows another request wrote at each entry point',
    function (): void {
        $ledger = new InMemoryPaymentLedger(new Dispatcher());
        $order = orderHoldingCapture(4000);
        expect($order->getNet())->toBe(4000);

        // A webhook in another request captured the rest meanwhile.
        $order->keepPaymentEntry(memoCapture(6000));
        $ledger->recompute($order);

        expect($order->getPaymentStatus())->toBe(PaymentStatus::Paid);
        expect($ledger->balances[1])->toBe(0);
    }
);

it(
    'does not write again a capture another request applied meanwhile',
    function (): void {
        $ledger = new InMemoryPaymentLedger(new Dispatcher());
        $order = orderHoldingCapture(4000);
        expect($order->getNet())->toBe(4000);

        // A webhook in another request wrote cap_1 behind this order's back:
        // in the table, so writing it again breaks the unique key.
        $capture = memoCapture(6000);
        $capture->reference = 'cap_1';
        $ledger->written[] = $capture;
        $order->keepPaymentEntry($capture);

        $ledger->apply(
            $order,
            'fake',
            new PaymentReport('tr_1', PaymentStatus::Paid, [
                new Movement(EntryKind::Captured, 'cap_1', 6000),
            ])
        );

        expect($ledger->kinds())->toBe([
            EntryKind::Captured->value,
            EntryKind::StatusReported->value,
        ]);
        expect($order->getNet())->toBe(10000);
    }
);

it(
    'does not write again a credit another request gave meanwhile',
    function (): void {
        $ledger = new InMemoryPaymentLedger(new Dispatcher());
        $order = orderHoldingCapture(10000);
        expect($order->getNet())->toBe(10000);

        // Another request credited code_1 behind this order's back: in the
        // table, so writing it again breaks the unique key.
        $credit = new PaymentEntry();
        $credit->provider = 'coupon';
        $credit->payment_id = 'code_1';
        $credit->kind = EntryKind::Credited->value;
        $credit->amount = 1000;
        $credit->reference = 'code_1';
        $ledger->written[] = $credit;
        $order->keepPaymentEntry($credit);

        $ledger->credit($order, 1000, 'coupon', 'code_1');

        expect($ledger->kinds())->toBe([EntryKind::Credited->value]);
        expect($order->getCredited())->toBe(1000);
    }
);

it('keeps what it wrote on the order it holds', function (): void {
    $ledger = new InMemoryPaymentLedger(new Dispatcher());
    $order = orderHoldingCapture(4000);

    $ledger->credit($order, 1000, 'coupon', 'code_1');

    expect($order->getCredited())->toBe(1000);
    expect($order->getPaymentEntries())->toHaveCount(2);
});
