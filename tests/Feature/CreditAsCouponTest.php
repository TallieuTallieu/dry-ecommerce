<?php

declare(strict_types=1);

/*
 * sc-12710: money to give back, given as a new voucher. creditAsCoupon()
 * issues the voucher and writes one `credited` entry under the provider
 * `coupon`, its reference the voucher's code, so the order's balance moves
 * and the voucher's own History stays empty until it is spent.
 *
 * Everything keeps to memory through InMemoryOrder, InMemoryPaymentLedger
 * and the coupon store behind it.
 */

use dry\db\DuplicateEntryException;
use Oak\Contracts\Dispatcher\EventInterface;
use Oak\Dispatcher\Dispatcher;
use Tests\Support\InMemoryCoupon;
use Tests\Support\InMemoryOrder;
use Tests\Support\InMemoryPaymentLedger;
use Tnt\Ecommerce\Events\Order\BalanceChanged;
use Tnt\Ecommerce\Events\Order\Credited;
use Tnt\Ecommerce\NotCreditable;
use Tnt\Ecommerce\NotPlaced;
use Tnt\Ecommerce\Order\OrderState;
use Tnt\Ecommerce\Payment\EntryKind;
use Tnt\Ecommerce\Payment\Movement;
use Tnt\Ecommerce\Payment\PaymentLedger;
use Tnt\Ecommerce\Payment\PaymentPosition;
use Tnt\Ecommerce\Payment\PaymentRedirect;
use Tnt\Ecommerce\Payment\PaymentStatus;

/**
 * A placed €100 order paid on `tr_1` under `fake`, and the ledger. The class
 * of every Credited and BalanceChanged is kept in $heard, in order.
 *
 * @param list<class-string> $heard
 * @return array{InMemoryOrder, InMemoryPaymentLedger}
 */
function paidOrder(array &$heard = []): array
{
    $dispatcher = new Dispatcher();

    foreach ([Credited::class, BalanceChanged::class] as $event) {
        $dispatcher->addListener($event, function (EventInterface $sent) use (
            &$heard
        ): void {
            $heard[] = $sent::class;
        });
    }

    $ledger = new InMemoryPaymentLedger($dispatcher);
    $ledger->voucherCodes = ['CREDIT-1', 'CREDIT-2'];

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

    return [$order, $ledger];
}

it(
    'gives what is to give back on a lowered total as a new voucher',
    function (): void {
        $heard = [];
        [$order, $ledger] = paidOrder($heard);
        $order->total = 8000;
        $ledger->rebalance($order);
        $heard = [];

        $voucher = $ledger->creditAsCoupon($order, 2000, 'Line removed');

        expect($voucher)->toBeInstanceOf(InMemoryCoupon::class);
        expect($voucher->isVoucher())->toBeTrue();
        expect($voucher->getValue())->toBe(2000);
        expect($voucher->getBalance())->toBe(2000);
        expect($voucher->getNote())->toBe('Line removed');
        expect($voucher->get_code())->toBe('CREDIT-1');

        $entry = $ledger->written[count($ledger->written) - 1];
        expect($entry->kind)->toBe(EntryKind::Credited->value);
        expect($entry->provider)->toBe(PaymentLedger::PROVIDER_COUPON);
        expect($entry->provider)->toBe('coupon');
        expect($entry->reference)->toBe('CREDIT-1');
        expect($entry->payment_id)->toBe('CREDIT-1');
        expect($entry->getAmount())->toBe(2000);
        expect($entry->coupon)->toBeNull();

        expect($order->getBalance())->toBe(0);
        expect($order->getPaymentStatus())->toBe(PaymentStatus::Paid);
        expect($order->getPaymentPosition())->toBe(PaymentPosition::Paid);
        expect($heard)->toBe([Credited::class, BalanceChanged::class]);
    }
);

it('gives a part of it, and refuses more than is left', function (): void {
    [$order, $ledger] = paidOrder();
    $order->total = 8000;
    $ledger->rebalance($order);

    $ledger->creditAsCoupon($order, 500, 'Part');

    expect($order->getBalance())->toBe(-1500);
    expect(fn() => $ledger->creditAsCoupon($order, 1501, 'More'))->toThrow(
        NotCreditable::class,
        'only 1500 cents are to give back'
    );

    $ledger->creditAsCoupon($order, 1500, 'Rest');

    expect($order->getBalance())->toBe(0);
    expect(fn() => $ledger->creditAsCoupon($order, 1, 'Again'))->toThrow(
        NotCreditable::class,
        'nothing to give back'
    );
});

it('gives a canceled order its money back as a voucher', function (): void {
    [$order, $ledger] = paidOrder();
    $ledger->cancel($order);

    $voucher = $ledger->creditAsCoupon($order, 10000, 'Order canceled');

    expect($voucher->getBalance())->toBe(10000);
    expect($order->getBalance())->toBe(0);
    expect($order->getPaymentPosition())->toBe(PaymentPosition::Canceled);
    expect($order->getToGiveBack())->toBe(0);
});

it('refuses what it cannot give', function (
    Closure $arrange,
    int $cents,
    string $refusal,
    string $message
): void {
    [$order, $ledger] = paidOrder();
    $arrange($ledger, $order);
    $written = count($ledger->written);

    expect(fn() => $ledger->creditAsCoupon($order, $cents, 'No'))->toThrow(
        $refusal,
        $message
    );
    expect($ledger->written)->toHaveCount($written);
    expect($ledger->coupons->coupons ?? [])->toBe([]);
})->with([
    'a draft' => [
        function (InMemoryPaymentLedger $ledger, InMemoryOrder $order): void {
            $order->state = OrderState::Draft->value;
        },
        100,
        NotPlaced::class,
        'cannot be credited',
    ],
    'no cents' => [
        fn(
            InMemoryPaymentLedger $ledger,
            InMemoryOrder $order
        ) => $ledger->cancel($order),
        0,
        NotCreditable::class,
        'above 0 cents',
    ],
    'fewer than no cents' => [
        fn(
            InMemoryPaymentLedger $ledger,
            InMemoryOrder $order
        ) => $ledger->cancel($order),
        -100,
        NotCreditable::class,
        'above 0 cents',
    ],
    'more than is to give back' => [
        fn(
            InMemoryPaymentLedger $ledger,
            InMemoryOrder $order
        ) => $ledger->cancel($order),
        10001,
        NotCreditable::class,
        'only 10000 cents are to give back',
    ],
    'an order paid exactly' => [
        fn() => null,
        100,
        NotCreditable::class,
        'nothing to give back',
    ],
    'an order still owing' => [
        function (InMemoryPaymentLedger $ledger, InMemoryOrder $order): void {
            $order->total = 12000;
            $ledger->rebalance($order);
        },
        100,
        NotCreditable::class,
        'nothing to give back',
    ],
]);

it('withdraws the voucher when the entry cannot be written', function (): void {
    $heard = [];
    [$order, $ledger] = paidOrder($heard);
    $ledger->cancel($order);
    // An entry already holds the reference the new code will be: UNIQUE
    // (provider, kind, reference) refuses the credit's.
    $ledger->credit($order, 0, 'coupon', 'CREDIT-1');
    $heard = [];

    expect(
        fn() => $ledger->creditAsCoupon($order, 10000, 'Order canceled')
    )->toThrow(DuplicateEntryException::class);
    expect($ledger->coupons?->coupons)->toBe([]);
    expect($ledger->coupons?->codes)->toBe([]);
    expect($order->getBalance())->toBe(-10000);
    expect($heard)->toBe([]);
});

it(
    "leaves the new voucher's History empty and its balance whole",
    function (): void {
        [$order, $ledger] = paidOrder();
        $ledger->cancel($order);

        $voucher = $ledger->creditAsCoupon($order, 10000, 'Order canceled');

        // The History page lists entries by their `coupon` column.
        $history = array_filter(
            $ledger->written,
            static fn($entry): bool => $entry->getCouponId() ===
                (int) $voucher->id
        );
        expect($history)->toBe([]);
        expect($ledger->coupons?->coupons[(int) $voucher->id]['balance'])->toBe(
            10000
        );
    }
);
