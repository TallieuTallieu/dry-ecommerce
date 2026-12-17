<?php

declare(strict_types=1);

/*
 * sc-12707: what most shops ask an order, answered by the order — a fresh
 * draft, ids off the raw columns, the live attempt, when it was paid, and
 * the balance due or to give back as amounts that never disagree with the
 * payment position.
 */

use Tests\Support\InMemoryOrder;
use Tnt\Ecommerce\Model\Customer;
use Tnt\Ecommerce\Model\Order;
use Tnt\Ecommerce\Model\OrderItem;
use Tnt\Ecommerce\Model\PaymentEntry;
use Tnt\Ecommerce\Order\OrderState;
use Tnt\Ecommerce\Payment\EntryKind;
use Tnt\Ecommerce\Payment\PaymentPosition;
use Tnt\Ecommerce\Payment\PaymentStatus;

it('starts a draft with every placement column left NULL', function (): void {
    $before = time();
    $draft = Order::newDraft();

    expect($draft->getState())->toBe(OrderState::Draft);
    expect($draft->id)->toBeNull();
    expect($draft->created)->toBeGreaterThanOrEqual($before);
    expect($draft->updated)->toBe($draft->created);

    foreach (
        [
            'order_id',
            'payment_id',
            'total',
            'subtotal',
            'reduction',
            'fulfillment_cost',
            'tax',
            'balance',
            'payment_status',
            'fulfillment_method',
            'customer',
            'first_name',
            'email',
            'billing_street',
            'shipping_street',
        ]
        as $column
    ) {
        expect(isset($draft[Order::get_table() . '.' . $column]))->toBeFalse();
    }
});

it('starts a draft of the class it is asked on', function (): void {
    expect(InMemoryOrder::newDraft())->toBeInstanceOf(InMemoryOrder::class);
});

it('reads the customer id off the column, without the row', function (): void {
    // No connection here: loading the customer would fail.
    $order = new Order();
    expect($order->getCustomerId())->toBeNull();

    $order[Order::get_table() . '.customer'] = 7; // as a loaded row holds it
    expect($order->getCustomerId())->toBe(7);

    $order[Order::get_table() . '.customer'] = '8';
    expect($order->getCustomerId())->toBe(8);

    $customer = new Customer();
    $customer->id = 9;
    $order->customer = $customer;
    expect($order->getCustomerId())->toBe(9);
});

it(
    'reads a line\'s parent id off the column, without the row',
    function (): void {
        $line = new OrderItem();
        expect($line->getParentId())->toBeNull();

        $line[OrderItem::get_table() . '.parent'] = 3;
        expect($line->getParentId())->toBe(3);

        $parent = new OrderItem();
        $parent->id = 5;
        $line->parent = $parent;
        expect($line->getParentId())->toBe(5);
    }
);

it('reads the fulfillment cost frozen at placement', function (): void {
    $order = new Order();
    expect($order->getFulfillmentCost())->toBe(0);

    $order->fulfillment_cost = 495;
    expect($order->getFulfillmentCost())->toBe(495);
});

it('tells a live attempt from none', function (
    ?string $paymentId,
    ?string $status,
    bool $live
): void {
    $order = new Order();
    $order->payment_id = $paymentId;
    $order->payment_status = $status;

    expect($order->hasLiveAttempt())->toBe($live);
})->with([
    'attempt, pending' => ['tr_1', PaymentStatus::Pending->value, true],
    'attempt, paid' => ['tr_1', PaymentStatus::Paid->value, false],
    'attempt, failed' => ['tr_1', PaymentStatus::Failed->value, false],
    'no attempt' => [null, PaymentStatus::Pending->value, false],
    'cleared attempt' => ['', PaymentStatus::Pending->value, false],
]);

it('dates the payment by the oldest capture', function (): void {
    $order = new InMemoryOrder();

    expect($order->getFirstCapture())->toBeNull();
    expect($order->getPaidAt())->toBeNull();

    foreach (
        [
            [EntryKind::AttemptStarted, 100],
            [EntryKind::Captured, 200],
            [EntryKind::Captured, 300],
        ]
        as [$kind, $created]
    ) {
        $entry = new PaymentEntry();
        $entry->kind = $kind->value;
        $entry->created = $created;
        $entry->amount = 1000;
        $order->keepPaymentEntry($entry);
    }
    $order->forgetPaymentEntries();

    expect($order->getFirstCapture()?->created)->toBe(200);
    expect($order->getPaidAt())->toBe(200);
});

it('gives the balance due and to give back by the payment position', function (
    OrderState $state,
    PaymentStatus $status,
    ?int $balance,
    PaymentPosition $position,
    int $due,
    int $giveBack
): void {
    $order = new InMemoryOrder();
    $order->state = $state->value;
    $order->payment_status = $status->value;
    $order->total = 10000;
    $order->balance = $balance;

    expect($order->getPaymentPosition())->toBe($position);
    expect($order->getBalanceDue())->toBe($due);
    expect($order->getToGiveBack())->toBe($giveBack);
})->with([
    'paid, total raised' => [
        OrderState::Placed,
        PaymentStatus::Paid,
        2000,
        PaymentPosition::BalanceDue,
        2000,
        0,
    ],
    'paid, total lowered' => [
        OrderState::Placed,
        PaymentStatus::Paid,
        -2000,
        PaymentPosition::ToGiveBack,
        0,
        2000,
    ],
    'paid, settled' => [
        OrderState::Placed,
        PaymentStatus::Paid,
        0,
        PaymentPosition::Paid,
        0,
        0,
    ],
    'pending, owing its total' => [
        OrderState::Placed,
        PaymentStatus::Pending,
        10000,
        PaymentPosition::Open,
        0,
        0,
    ],
    'partially refunded, raised by the refund' => [
        OrderState::Placed,
        PaymentStatus::PartiallyRefunded,
        2000,
        PaymentPosition::PartiallyRefunded,
        0,
        0,
    ],
    'partially refunded, total lowered' => [
        OrderState::Placed,
        PaymentStatus::PartiallyRefunded,
        -2000,
        PaymentPosition::PartiallyRefunded,
        0,
        0,
    ],
    'canceled, holding money' => [
        OrderState::Canceled,
        PaymentStatus::Paid,
        -10000,
        PaymentPosition::Canceled,
        0,
        10000,
    ],
    'canceled, given back' => [
        OrderState::Canceled,
        PaymentStatus::Paid,
        0,
        PaymentPosition::Canceled,
        0,
        0,
    ],
]);

it(
    'reads the frozen delivery rate and coupon percentage back as numbers',
    function (): void {
        // MySQL hands a DECIMAL column back as a string; NULL is every order
        // placed before the columns existed, and a coupon that is no percentage.
        $order = new Order();
        $order->delivery_vat_percentage = '21.0000';
        $order->discount_percentage = '7.50';

        expect($order->getDeliveryVatPercentage())->toBe(21.0);
        expect($order->getDiscountPercentage())->toBe(7.5);

        $order->delivery_vat_percentage = null;
        $order->discount_percentage = null;

        expect($order->getDeliveryVatPercentage())->toBeNull();
        expect($order->getDiscountPercentage())->toBeNull();
    }
);
