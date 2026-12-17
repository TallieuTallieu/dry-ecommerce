<?php

/*
 * The package's own English words, under the keys a project overrides
 * in its app/i18n/en.inc.php. English is also the words of a language the
 * package has no file for. See
 * docs/payment.md#translating-the-packages-words.
 */

return [
    // Payment providers, by PaymentInterface::provider().
    'ecommerce_provider_manual' => 'Manual',
    'ecommerce_provider_mollie' => 'Mollie',
    'ecommerce_provider_coupon' => 'Coupon',
    'ecommerce_provider_null' => 'No payment provider',

    // Ledger entry kinds, by EntryKind. %s is the provider.
    'ecommerce_entry_kind_attempt_started' => 'Attempt started',
    'ecommerce_entry_kind_status_reported' => '%s reported',
    'ecommerce_entry_kind_captured' => 'Received',
    'ecommerce_entry_kind_refunded' => 'Refunded',
    'ecommerce_entry_kind_refund_reversed' => 'Refund reversed',
    'ecommerce_entry_kind_chargeback' => 'Charged back',
    'ecommerce_entry_kind_chargeback_reversed' => 'Chargeback reversed',
    'ecommerce_entry_kind_unknown_payment' => 'Unknown payment id',
    'ecommerce_entry_kind_credited' => 'Credited',
    'ecommerce_entry_kind_attempt_abandoned' => 'Attempt abandoned',

    // Payment statuses, by PaymentStatus.
    'ecommerce_payment_status_pending' => 'Pending',
    'ecommerce_payment_status_paid' => 'Paid',
    'ecommerce_payment_status_failed' => 'Failed',
    'ecommerce_payment_status_canceled' => 'Payment canceled',
    'ecommerce_payment_status_expired' => 'Expired',
    'ecommerce_payment_status_refunded' => 'Refunded',
    'ecommerce_payment_status_partially_refunded' => 'Partially refunded',

    // Payment positions, by PaymentPosition.
    'ecommerce_payment_position_open' => 'Open',
    'ecommerce_payment_position_paid' => 'Paid',
    'ecommerce_payment_position_balance_due' => 'Balance due',
    'ecommerce_payment_position_to_give_back' => 'To give back',
    'ecommerce_payment_position_refunded' => 'Refunded',
    'ecommerce_payment_position_partially_refunded' => 'Partially refunded',
    'ecommerce_payment_position_not_paid' => 'Not paid',
    'ecommerce_payment_position_canceled' => 'Canceled by shop',

    // Payment methods, by the provider's code; _card with %s for the card's
    // brand.
    'ecommerce_payment_method_applepay' => 'Apple Pay',
    'ecommerce_payment_method_bancontact' => 'Bancontact',
    'ecommerce_payment_method_banktransfer' => 'Bank transfer',
    'ecommerce_payment_method_belfius' => 'Belfius',
    'ecommerce_payment_method_cash' => 'Cash',
    'ecommerce_payment_method_creditcard' => 'Credit card',
    'ecommerce_payment_method_creditcard_card' => '%s',
    'ecommerce_payment_method_directdebit' => 'Direct debit',
    'ecommerce_payment_method_free' => 'Free',
    'ecommerce_payment_method_giftcard' => 'Gift card',
    'ecommerce_payment_method_googlepay' => 'Google Pay',
    'ecommerce_payment_method_ideal' => 'iDEAL',
    'ecommerce_payment_method_kbc' => 'KBC/CBC',
    'ecommerce_payment_method_klarna' => 'Klarna',
    'ecommerce_payment_method_payconiq' => 'Payconiq',
    'ecommerce_payment_method_paypal' => 'PayPal',
    'ecommerce_payment_method_pointofsale' => 'Terminal',
    'ecommerce_payment_method_pointofsale_card' => 'Terminal (%s)',
    'ecommerce_payment_method_voucher' => 'Voucher',
];
