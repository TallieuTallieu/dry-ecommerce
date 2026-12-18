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
    'ecommerce_provider_voucher' => 'Waardebon',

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
    'ecommerce_entry_kind_capture_reversed' => 'Ontvangst teruggedraaid',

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
    'ecommerce_payment_method_store_voucher' => 'Waardebon',

    // The ledger screen: its title, intro and column headers.
    'ecommerce_ledger_title' => 'Betalingsjournaal',
    'ecommerce_ledger_singular' => 'betaling',
    'ecommerce_ledger_plural' => 'betalingen',
    'ecommerce_ledger_intro' =>
        'Elke betaling, de nieuwste eerst, zoals de winkel ze vastlegde.',
    'ecommerce_ledger_column_started' => 'Gestart',
    'ecommerce_ledger_column_order' => 'Bestelling',
    'ecommerce_ledger_column_payment' => 'Betaling',
    'ecommerce_ledger_column_outcome' => 'Uitkomst',
    'ecommerce_ledger_column_received' => 'Ontvangen',
    'ecommerce_ledger_column_provider' => 'Provider',

    // A payment's outcome on the ledger: the status it was reported last
    // (by PaymentStatus), else received, credited or open.
    'ecommerce_payment_outcome_pending' => 'Wacht',
    'ecommerce_payment_outcome_paid' => 'Betaald',
    'ecommerce_payment_outcome_failed' => 'Mislukt',
    'ecommerce_payment_outcome_canceled' => 'Geannuleerd',
    'ecommerce_payment_outcome_expired' => 'Verlopen',
    'ecommerce_payment_outcome_refunded' => 'Terugbetaald',
    'ecommerce_payment_outcome_partially_refunded' => 'Deels terugbetaald',
    'ecommerce_payment_outcome_received' => 'Ontvangen',
    'ecommerce_payment_outcome_credited' => 'Gecrediteerd',
    'ecommerce_payment_outcome_open' => 'Open',

    // A ledger entry as a step of a payment's timeline, by EntryKind; a
    // reported status reads as the provider and the status.
    'ecommerce_ledger_step_attempt_started' => 'gestart',
    'ecommerce_ledger_step_captured' => 'ontvangen',
    'ecommerce_ledger_step_refunded' => 'terugbetaald',
    'ecommerce_ledger_step_refund_reversed' => 'terugbetaling teruggedraaid',
    'ecommerce_ledger_step_chargeback' => 'teruggevorderd',
    'ecommerce_ledger_step_chargeback_reversed' =>
        'terugvordering teruggedraaid',
    'ecommerce_ledger_step_unknown_payment' => 'onbekende betalings-id',
    'ecommerce_ledger_step_credited' => 'gecrediteerd',
    'ecommerce_ledger_step_attempt_abandoned' => 'stopgezet',
    'ecommerce_ledger_step_capture_reversed' => 'teruggegeven',

    // The coupon screen's voucher type, and a voucher's History page: its
    // title, intro, column headers and the entries that move its balance,
    // by EntryKind.
    'ecommerce_coupon_type_voucher' => 'Waardebon',
    'ecommerce_coupon_voucher_description' =>
        'Geld: hij betaalt de bestelling vanuit zijn saldo en trekt niets van het totaal af.',
    'ecommerce_voucher_history_title' => 'Geschiedenis',
    'ecommerce_voucher_history_singular' => 'boeking',
    'ecommerce_voucher_history_plural' => 'boekingen',
    'ecommerce_voucher_history_intro' =>
        'Elke opname, teruggave en creditering, de nieuwste eerst. Het bedrag is wat ze met het saldo deed.',
    'ecommerce_voucher_history_column_date' => 'Datum',
    'ecommerce_voucher_history_column_order' => 'Bestelling',
    'ecommerce_voucher_history_column_kind' => 'Beweging',
    'ecommerce_voucher_history_column_amount' => 'Bedrag',
    'ecommerce_voucher_history_kind_captured' => 'Opgenomen',
    'ecommerce_voucher_history_kind_capture_reversed' => 'Teruggegeven',
    'ecommerce_voucher_history_kind_credited' => 'Teruggestort',

    // The order log: a package line by OrderLogKind, %s an amount; then
    // its screen's title and column headers.
    'ecommerce_order_log_placed' => 'Geplaatst, totaal %s',
    'ecommerce_order_log_re_placed' => 'Opnieuw geplaatst, totaal %s',
    'ecommerce_order_log_money_received' => 'Ontvangen %s',
    'ecommerce_order_log_credited' => 'Gecrediteerd %s',
    'ecommerce_order_log_balance_changed' => 'Saldo %s → %s',
    'ecommerce_order_log_paid' => 'Betaald',
    'ecommerce_order_log_payment_failed' => 'Betaling mislukt',
    'ecommerce_order_log_payment_canceled' => 'Betaling geannuleerd',
    'ecommerce_order_log_payment_expired' => 'Betaling verlopen',
    'ecommerce_order_log_payment_refunded' => 'Terugbetaald',
    'ecommerce_order_log_payment_partially_refunded' => 'Deels terugbetaald',
    'ecommerce_order_log_canceled' => 'Geannuleerd door winkel',
    'ecommerce_order_log_title' => 'Logboek',
    'ecommerce_order_log_singular' => 'regel',
    'ecommerce_order_log_plural' => 'regels',
    'ecommerce_order_log_column_when' => 'Wanneer',
    'ecommerce_order_log_column_what' => 'Wat',
    'ecommerce_order_log_column_by' => 'Door',
];
