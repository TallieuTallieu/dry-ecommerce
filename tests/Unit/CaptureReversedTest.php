<?php

declare(strict_types=1);

/*
 * `capture_reversed` undoes a capture: every reader takes the capture as
 * never made. A voucher's take given back is one.
 */

use Tests\Support\InMemoryOrder;
use Tnt\Ecommerce\Admin\LedgerManager;
use Tnt\Ecommerce\Admin\LedgerPayment;
use Tnt\Ecommerce\Model\PaymentEntry;
use Tnt\Ecommerce\Payment\EntryKind;

/**
 * @param EntryKind $kind
 * @param string $provider
 * @param string $reference
 * @param int $amount
 * @param int $created
 * @return PaymentEntry
 */
function reversalEntry(
    EntryKind $kind,
    string $provider,
    string $reference,
    int $amount,
    int $created = 100
): PaymentEntry {
    $entry = new PaymentEntry();
    $entry->kind = $kind->value;
    $entry->provider = $provider;
    $entry->payment_id = $reference;
    $entry->reference = $reference;
    $entry->amount = $amount;
    $entry->created = $created;

    return $entry;
}

it('is a money movement that undoes a capture', function (): void {
    expect(EntryKind::CaptureReversed->value)->toBe('capture_reversed');
    expect(EntryKind::CaptureReversed->movesMoney())->toBeTrue();
    expect(EntryKind::CaptureReversed->reverses())->toBe(EntryKind::Captured);
});

it('reads a reversed capture as never captured', function (): void {
    $take = reversalEntry(
        EntryKind::Captured,
        'voucher',
        'voucher_1',
        3000,
        100
    );
    $take->method = 'store_voucher';
    $card = reversalEntry(EntryKind::Captured, 'mollie', 'tr_1', 7000, 200);
    $card->method = 'creditcard';
    $card->card_label = 'Mastercard';
    $late = reversalEntry(
        EntryKind::Captured,
        'voucher',
        'voucher_2',
        1000,
        300
    );
    $late->method = 'store_voucher';

    $order = new InMemoryOrder();
    $order->entries = [
        $take,
        $card,
        $late,
        reversalEntry(EntryKind::CaptureReversed, 'voucher', 'voucher_1', 3000),
        reversalEntry(EntryKind::CaptureReversed, 'voucher', 'voucher_2', 1000),
    ];

    expect($order->getCaptures())->toBe([$card]);
    expect($order->hasCapture())->toBeTrue();
    expect($order->getPaid())->toBe(7000);
    expect($order->getFirstCapture())->toBe($card);
    expect($order->getPaidAt())->toBe(200);
    expect($order->getPaymentMethod())->toBe('creditcard');
    expect($order->getPaymentCardLabel())->toBe('Mastercard');
});

it('leaves an order whose only capture was reversed unpaid', function (): void {
    $order = new InMemoryOrder();
    $order->entries = [
        reversalEntry(EntryKind::Captured, 'voucher', 'voucher_1', 3000),
        reversalEntry(EntryKind::CaptureReversed, 'voucher', 'voucher_1', 3000),
    ];

    expect($order->hasCapture())->toBeFalse();
    expect($order->getPaid())->toBe(0);
    expect($order->getFirstCapture())->toBeNull();
    expect($order->getPaidAt())->toBeNull();
    expect($order->getPaymentMethod())->toBeNull();
    expect($order->isPaidFor())->toBeFalse();
});

it(
    'reverses only the capture of its own provider and reference',
    function (): void {
        $order = new InMemoryOrder();
        $order->entries = [
            reversalEntry(EntryKind::Captured, 'mollie', 'voucher_1', 3000),
            reversalEntry(
                EntryKind::CaptureReversed,
                'voucher',
                'voucher_1',
                3000
            ),
        ];

        expect($order->getPaid())->toBe(3000);
    }
);

it(
    'signs a reversal as money going back on the ledger screen',
    function (): void {
        $reversal = reversalEntry(
            EntryKind::CaptureReversed,
            'voucher',
            'voucher_1',
            3000
        );

        expect(LedgerManager::signed($reversal))->toBe(-3000);
    }
);

it(
    'reads a payment whose capture was reversed as never received',
    function (): void {
        $payment = new LedgerPayment();
        $payment->provider = 'voucher';
        $payment->payment_id = 'voucher_1';
        $payment->kind = EntryKind::Captured->value;
        $payment->reference = 'voucher_1';
        $payment->amount = 3000;

        LedgerPayment::remember([$payment]);

        expect($payment->hasCapture())->toBeTrue();
        expect($payment->received())->toBe(3000);

        $reversal = new LedgerPayment();
        $reversal->provider = 'voucher';
        $reversal->payment_id = 'voucher_1';
        $reversal->kind = EntryKind::CaptureReversed->value;
        $reversal->reference = 'voucher_1';
        $reversal->amount = 3000;

        LedgerPayment::remember([$payment, $reversal]);

        expect($payment->hasCapture())->toBeFalse();
        expect($payment->received())->toBe(0);
    }
);

it('keeps the voucher on its entries', function (): void {
    $entry = new PaymentEntry();

    expect($entry->getCouponId())->toBeNull();

    $entry->coupon = 12;

    expect($entry->getCouponId())->toBe(12);
});
