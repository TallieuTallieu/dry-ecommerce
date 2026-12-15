<?php

declare(strict_types=1);

/*
 * PaymentMethodLabel — how a provider's method code reads to a person: the
 * code as stored unless the provider registered its own words.
 */

use Tnt\Ecommerce\Payment\PaymentMethodLabel;

afterEach(function (): void {
    PaymentMethodLabel::forget('mollie');
});

it('reads the plain code, card after a dot, without a hook', function (): void {
    expect(
        PaymentMethodLabel::for('mollie', 'pointofsale', 'Mastercard')
    )->toBe('pointofsale · Mastercard');
    expect(PaymentMethodLabel::for('mollie', 'bank_transfer', null))->toBe(
        'bank_transfer'
    );
    expect(PaymentMethodLabel::for('mollie', 'creditcard', ''))->toBe(
        'creditcard'
    );
});

it('hands the whole text to a registered hook', function (): void {
    PaymentMethodLabel::register(
        'mollie',
        static fn(string $method, ?string $card): string => strtoupper(
            $method
        ) . ($card === null ? '' : ' / ' . $card)
    );

    expect(PaymentMethodLabel::for('mollie', 'creditcard', 'Visa'))->toBe(
        'CREDITCARD / Visa'
    );
    expect(PaymentMethodLabel::for('mollie', 'ideal', null))->toBe('IDEAL');

    // Another provider keeps the stored words.
    expect(PaymentMethodLabel::for('stripe', 'card', 'Visa'))->toBe(
        'card · Visa'
    );
});

it('lets the last registration for a provider win', function (): void {
    PaymentMethodLabel::register(
        'mollie',
        static fn(string $method, ?string $card): string => 'first'
    );
    PaymentMethodLabel::register(
        'mollie',
        static fn(string $method, ?string $card): string => 'last'
    );

    expect(PaymentMethodLabel::for('mollie', 'ideal', null))->toBe('last');
});

it('goes back to the stored words once forgotten', function (): void {
    PaymentMethodLabel::register(
        'mollie',
        static fn(string $method, ?string $card): string => 'Bancontact'
    );
    PaymentMethodLabel::forget('mollie');

    expect(PaymentMethodLabel::for('mollie', 'bancontact', null))->toBe(
        'bancontact'
    );
});
