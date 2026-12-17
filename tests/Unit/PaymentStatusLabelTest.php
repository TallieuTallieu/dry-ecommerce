<?php

declare(strict_types=1);

/*
 * sc-12708: the payment status's own words and colours for the backend, and
 * the two groups shops ask about: the payment came to nothing, or the money
 * arrived. Its Canceled is the payment's ("Payment canceled"), never the
 * shop's ("Canceled by shop", a payment position).
 *
 * sc-12742: both enums word themselves through a project's translator when
 * it has their key. sc-12779: else through the package's own words.
 */

use dry\admin\component\EnumView;
use Tests\Support\FakeTranslator;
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

it('keys every status and position under ecommerce_', function (): void {
    expect(PaymentStatus::Paid->translationKey())->toBe(
        'ecommerce_payment_status_paid'
    );
    expect(PaymentStatus::PartiallyRefunded->translationKey())->toBe(
        'ecommerce_payment_status_partially_refunded'
    );
    expect(PaymentPosition::BalanceDue->translationKey())->toBe(
        'ecommerce_payment_position_balance_due'
    );
    expect(PaymentPosition::Canceled->translationKey())->toBe(
        'ecommerce_payment_position_canceled'
    );
});

it('words a label through a translator that has its key', function (): void {
    $translator = new FakeTranslator([
        'ecommerce_payment_status_paid' => 'Betaald',
        'ecommerce_payment_position_balance_due' => 'Saldo te ontvangen',
    ]);

    expect(PaymentStatus::Paid->label($translator))->toBe('Betaald');
    expect(PaymentPosition::BalanceDue->label($translator))->toBe(
        'Saldo te ontvangen'
    );
});

it(
    'falls back to the package\'s words for a key the translator lacks',
    function (): void {
        $translator = new FakeTranslator([
            'ecommerce_payment_status_paid' => 'Betaald',
        ]);

        expect(PaymentStatus::Canceled->label($translator))->toBe(
            'Payment canceled'
        );
        expect(PaymentPosition::Canceled->label($translator))->toBe(
            'Canceled by shop'
        );
        expect(PaymentStatus::Paid->label())->toBe('Paid');
    }
);

it('translates the options it offers', function (): void {
    $translator = new FakeTranslator([
        'ecommerce_payment_status_canceled' => 'Betaling geannuleerd',
        'ecommerce_payment_position_canceled' => 'Geannuleerd door winkel',
    ]);

    expect(PaymentStatus::options($translator)[3])->toBe([
        'canceled',
        'Betaling geannuleerd',
        EnumView::STYLE_LABEL_DISABLED,
    ]);
    expect(PaymentStatus::options($translator)[1][1])->toBe('Paid');
    expect(PaymentPosition::options($translator)[7])->toBe([
        'canceled',
        'Geannuleerd door winkel',
        EnumView::STYLE_LABEL_ERROR,
    ]);
});
