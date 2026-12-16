<?php

declare(strict_types=1);

/*
 * sc-12708: the payment status's own words and colours for the backend, and
 * the two groups shops ask about: the payment came to nothing, or the money
 * arrived. Its Canceled is the payment's ("Payment canceled"), never the
 * shop's ("Canceled by shop", a payment position).
 */

use dry\admin\component\EnumView;
use Tnt\Ecommerce\Payment\PaymentPosition;
use Tnt\Ecommerce\Payment\PaymentStatus;

it('words every status for the backend', function (): void {
    expect(
        array_map(
            static fn(PaymentStatus $status): string => $status->label(),
            PaymentStatus::cases()
        )
    )->toBe([
        'Pending',
        'Paid',
        'Failed',
        'Payment canceled',
        'Expired',
        'Refunded',
        'Partially refunded',
    ]);
});

it(
    'tells a canceled payment from an order the shop canceled',
    function (): void {
        expect(PaymentStatus::Canceled->label())->toBe('Payment canceled');
        expect(PaymentPosition::Canceled->label())->toBe('Canceled by shop');
    }
);

it('colours every status', function (): void {
    expect(
        array_map(
            static fn(PaymentStatus $status): string => $status->style(),
            PaymentStatus::cases()
        )
    )->toBe([
        EnumView::STYLE_LABEL_WARNING,
        EnumView::STYLE_LABEL_SUCCESS,
        EnumView::STYLE_LABEL_ERROR,
        EnumView::STYLE_LABEL_DISABLED,
        EnumView::STYLE_LABEL_DISABLED,
        EnumView::STYLE_LABEL_DEFAULT,
        EnumView::STYLE_LABEL_DEFAULT,
    ]);
});

it('offers every status as an EnumView option', function (): void {
    $options = PaymentStatus::options();

    expect($options)->toHaveCount(count(PaymentStatus::cases()));
    expect($options[3])->toBe([
        'canceled',
        'Payment canceled',
        EnumView::STYLE_LABEL_DISABLED,
    ]);
});

it(
    'groups the statuses that came to nothing and those money arrived on',
    function (): void {
        $cameToNothing = array_values(
            array_filter(
                PaymentStatus::cases(),
                static fn(
                    PaymentStatus $status
                ): bool => $status->cameToNothing()
            )
        );
        $moneyArrived = array_values(
            array_filter(
                PaymentStatus::cases(),
                static fn(
                    PaymentStatus $status
                ): bool => $status->moneyArrived()
            )
        );

        expect($cameToNothing)->toBe([
            PaymentStatus::Failed,
            PaymentStatus::Canceled,
            PaymentStatus::Expired,
        ]);
        expect($moneyArrived)->toBe([
            PaymentStatus::Paid,
            PaymentStatus::Refunded,
            PaymentStatus::PartiallyRefunded,
        ]);
        // Pending is neither: the money may still come.
        expect(PaymentStatus::Pending->cameToNothing())->toBeFalse();
        expect(PaymentStatus::Pending->moneyArrived())->toBeFalse();
    }
);
