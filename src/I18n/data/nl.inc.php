<?php

/*
 * The package's own Dutch words, under the keys a project overrides in
 * its app/i18n/nl.inc.php. See
 * docs/payment.md#translating-the-packages-words.
 */

return [
    // Payment providers, by PaymentInterface::provider().
    'ecommerce_provider_manual' => 'Handmatig',
    'ecommerce_provider_mollie' => 'Mollie',
    'ecommerce_provider_coupon' => 'Kortingsbon',
    'ecommerce_provider_null' => 'Geen betaalprovider',

    // Ledger entry kinds, by EntryKind. %s is the provider.
    'ecommerce_entry_kind_attempt_started' => 'Poging gestart',
    'ecommerce_entry_kind_status_reported' => '%s meldde',
    'ecommerce_entry_kind_captured' => 'Ontvangen',
    'ecommerce_entry_kind_refunded' => 'Terugbetaald',
    'ecommerce_entry_kind_refund_reversed' => 'Terugbetaling teruggedraaid',
    'ecommerce_entry_kind_chargeback' => 'Teruggevorderd',
    'ecommerce_entry_kind_chargeback_reversed' =>
        'Terugvordering teruggedraaid',
    'ecommerce_entry_kind_unknown_payment' => 'Onbekende betalings-id',
    'ecommerce_entry_kind_credited' => 'Gecrediteerd',
    'ecommerce_entry_kind_attempt_abandoned' => 'Poging stopgezet',

    // Payment statuses, by PaymentStatus.
    'ecommerce_payment_status_pending' => 'In afwachting',
    'ecommerce_payment_status_paid' => 'Betaald',
    'ecommerce_payment_status_failed' => 'Mislukt',
    'ecommerce_payment_status_canceled' => 'Betaling geannuleerd',
    'ecommerce_payment_status_expired' => 'Verlopen',
    'ecommerce_payment_status_refunded' => 'Terugbetaald',
    'ecommerce_payment_status_partially_refunded' =>
        'Gedeeltelijk terugbetaald',

    // Payment positions, by PaymentPosition.
    'ecommerce_payment_position_open' => 'Open',
    'ecommerce_payment_position_paid' => 'Betaald',
    'ecommerce_payment_position_balance_due' => 'Saldo te ontvangen',
    'ecommerce_payment_position_to_give_back' => 'Terug te geven',
    'ecommerce_payment_position_refunded' => 'Terugbetaald',
    'ecommerce_payment_position_partially_refunded' =>
        'Gedeeltelijk terugbetaald',
    'ecommerce_payment_position_not_paid' => 'Niet betaald',
    'ecommerce_payment_position_canceled' => 'Geannuleerd door winkel',

    // Payment methods, by the provider's code; _card with %s for the card's
    // brand.
    'ecommerce_payment_method_applepay' => 'Apple Pay',
    'ecommerce_payment_method_bancontact' => 'Bancontact',
    'ecommerce_payment_method_banktransfer' => 'Overschrijving',
    'ecommerce_payment_method_belfius' => 'Belfius',
    'ecommerce_payment_method_cash' => 'Contant',
    'ecommerce_payment_method_creditcard' => 'Kredietkaart',
    'ecommerce_payment_method_creditcard_card' => '%s',
    'ecommerce_payment_method_directdebit' => 'Domiciliëring',
    'ecommerce_payment_method_free' => 'Gratis',
    'ecommerce_payment_method_giftcard' => 'Cadeaukaart',
    'ecommerce_payment_method_googlepay' => 'Google Pay',
    'ecommerce_payment_method_ideal' => 'iDEAL',
    'ecommerce_payment_method_kbc' => 'KBC/CBC',
    'ecommerce_payment_method_klarna' => 'Klarna',
    'ecommerce_payment_method_payconiq' => 'Payconiq',
    'ecommerce_payment_method_paypal' => 'PayPal',
    'ecommerce_payment_method_pointofsale' => 'Betaalterminal',
    'ecommerce_payment_method_pointofsale_card' => 'Betaalterminal (%s)',
    'ecommerce_payment_method_voucher' => 'Voucher',
];
