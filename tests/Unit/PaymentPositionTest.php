<?php

declare(strict_types=1);

/*
 * sc-12662: where an order's money stands for staff. The payment status says
 * what happened to the payment and stays paid when a total changes, so a paid
 * order also reads its balance. A partially refunded one does not: a refund
 * on an unchanged total raises the balance, so it would read as owing.
 */

use dry\admin\component\EnumView;
use Tests\Support\InMemoryOrder;
use Tnt\Ecommerce\Payment\PaymentPosition;
use Tnt\Ecommerce\Payment\PaymentStatus;

it('places each status, a paid one by its balance', function (
    PaymentStatus $status,
    ?int $balance,
    PaymentPosition $position
): void {
    expect(PaymentPosition::of($status, $balance))->toBe($position);
})->with([
    'pending, owing its total' => [
        PaymentStatus::Pending,
        12000,
        PaymentPosition::Open,
    ],
    'paid, settled' => [PaymentStatus::Paid, 0, PaymentPosition::Paid],
    'paid, never balanced' => [
        PaymentStatus::Paid,
        null,
        PaymentPosition::Paid,
    ],
    'paid, total raised' => [
        PaymentStatus::Paid,
        2000,
        PaymentPosition::BalanceDue,
    ],
    'paid, total lowered' => [
        PaymentStatus::Paid,
        -2000,
        PaymentPosition::ToGiveBack,
    ],
    'partially refunded, raised by the refund' => [
        PaymentStatus::PartiallyRefunded,
        2000,
        PaymentPosition::PartiallyRefunded,
    ],
    'partially refunded, total lowered' => [
        PaymentStatus::PartiallyRefunded,
        -2000,
        PaymentPosition::PartiallyRefunded,
    ],
    'refunded' => [PaymentStatus::Refunded, 12000, PaymentPosition::Refunded],
    'failed' => [PaymentStatus::Failed, 12000, PaymentPosition::NotPaid],
    'canceled' => [PaymentStatus::Canceled, 12000, PaymentPosition::NotPaid],
    'expired' => [PaymentStatus::Expired, null, PaymentPosition::NotPaid],
]);

it('words every position for the backend, never as owing', function (): void {
    expect(
        array_map(
            static fn(PaymentPosition $position): string => $position->label(),
            PaymentPosition::cases()
        )
    )->toBe([
        'Open',
        'Paid',
        'Balance due',
        'To give back',
        'Refunded',
        'Partially refunded',
        'Not paid',
    ]);
});

it(
    'colours a position settled, waiting on someone, or gone',
    function (): void {
        expect(PaymentPosition::Paid->style())->toBe(
            EnumView::STYLE_LABEL_SUCCESS
        );

        foreach (
            [
                PaymentPosition::Open,
                PaymentPosition::BalanceDue,
                PaymentPosition::ToGiveBack,
            ]
            as $waiting
        ) {
            expect($waiting->style())->toBe(EnumView::STYLE_LABEL_WARNING);
        }

        expect(PaymentPosition::NotPaid->style())->toBe(
            EnumView::STYLE_LABEL_DISABLED
        );
    }
);

it('offers every position as an EnumView option', function (): void {
    $options = PaymentPosition::options();

    expect($options)->toHaveCount(count(PaymentPosition::cases()));
    expect($options[2])->toBe([
        'balance_due',
        'Balance due',
        EnumView::STYLE_LABEL_WARNING,
    ]);
});

it('reads an order\'s position from its status and stored balance', function (
    string $status,
    ?int $balance,
    PaymentPosition $position
): void {
    $order = new InMemoryOrder();
    $order->payment_status = $status;
    $order->balance = $balance;

    expect($order->getPaymentPosition())->toBe($position);
})->with([
    'paid, total raised' => ['paid', 2000, PaymentPosition::BalanceDue],
    'paid, never balanced' => ['paid', null, PaymentPosition::Paid],
    'a legacy empty status' => ['', 12000, PaymentPosition::Open],
]);
