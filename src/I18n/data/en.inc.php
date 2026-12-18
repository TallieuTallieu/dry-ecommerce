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
    'ecommerce_provider_voucher' => 'Voucher',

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
    'ecommerce_entry_kind_capture_reversed' => 'Receipt reversed',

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
    'ecommerce_payment_method_store_voucher' => 'Store voucher',

    // The ledger screen: its title, intro and column headers.
    'ecommerce_ledger_title' => 'Ledger',
    'ecommerce_ledger_singular' => 'payment',
    'ecommerce_ledger_plural' => 'payments',
    'ecommerce_ledger_intro' =>
        'Every payment, newest first, as the shop recorded it.',
    'ecommerce_ledger_column_started' => 'Started',
    'ecommerce_ledger_column_order' => 'Order',
    'ecommerce_ledger_column_payment' => 'Payment',
    'ecommerce_ledger_column_outcome' => 'Outcome',
    'ecommerce_ledger_column_received' => 'Received',
    'ecommerce_ledger_column_provider' => 'Provider',

    // A payment's outcome on the ledger: the status it was reported last
    // (by PaymentStatus), else received, credited or open.
    'ecommerce_payment_outcome_pending' => 'Waiting',
    'ecommerce_payment_outcome_paid' => 'Paid',
    'ecommerce_payment_outcome_failed' => 'Failed',
    'ecommerce_payment_outcome_canceled' => 'Canceled',
    'ecommerce_payment_outcome_expired' => 'Expired',
    'ecommerce_payment_outcome_refunded' => 'Refunded',
    'ecommerce_payment_outcome_partially_refunded' => 'Partly refunded',
    'ecommerce_payment_outcome_received' => 'Received',
    'ecommerce_payment_outcome_credited' => 'Credited',
    'ecommerce_payment_outcome_open' => 'Open',

    // A ledger entry as a step of a payment's timeline, by EntryKind; a
    // reported status reads as the provider and the status.
    'ecommerce_ledger_step_attempt_started' => 'started',
    'ecommerce_ledger_step_captured' => 'received',
    'ecommerce_ledger_step_refunded' => 'refunded',
    'ecommerce_ledger_step_refund_reversed' => 'refund reversed',
    'ecommerce_ledger_step_chargeback' => 'charged back',
    'ecommerce_ledger_step_chargeback_reversed' => 'chargeback reversed',
    'ecommerce_ledger_step_unknown_payment' => 'unknown payment id',
    'ecommerce_ledger_step_credited' => 'credited',
    'ecommerce_ledger_step_attempt_abandoned' => 'abandoned',
    'ecommerce_ledger_step_capture_reversed' => 'given back',

    // The coupon screen's voucher type, and a voucher's History page: its
    // title, intro, column headers and the entries that move its balance,
    // by EntryKind.
    'ecommerce_coupon_type_voucher' => 'Voucher',
    'ecommerce_coupon_voucher_description' =>
        'Money: it pays the order from its balance and takes nothing off the total.',
    'ecommerce_voucher_history_title' => 'History',
    'ecommerce_voucher_history_singular' => 'entry',
    'ecommerce_voucher_history_plural' => 'entries',
    'ecommerce_voucher_history_intro' =>
        'Every take, give-back and credit, newest first. The amount is what it did to the balance.',
    'ecommerce_voucher_history_column_date' => 'Date',
    'ecommerce_voucher_history_column_order' => 'Order',
    'ecommerce_voucher_history_column_kind' => 'Movement',
    'ecommerce_voucher_history_column_amount' => 'Amount',
    'ecommerce_voucher_history_kind_captured' => 'Taken',
    'ecommerce_voucher_history_kind_capture_reversed' => 'Given back',
    'ecommerce_voucher_history_kind_credited' => 'Credited back',

    // The order log: a package line by OrderLogKind, %s an amount; then
    // its screen's title and column headers.
    'ecommerce_order_log_placed' => 'Placed, total %s',
    'ecommerce_order_log_re_placed' => 'Placed again, total %s',
    'ecommerce_order_log_money_received' => 'Received %s',
    'ecommerce_order_log_credited' => 'Credited %s',
    'ecommerce_order_log_balance_changed' => 'Balance %s → %s',
    'ecommerce_order_log_paid' => 'Paid',
    'ecommerce_order_log_payment_failed' => 'Payment failed',
    'ecommerce_order_log_payment_canceled' => 'Payment canceled',
    'ecommerce_order_log_payment_expired' => 'Payment expired',
    'ecommerce_order_log_payment_refunded' => 'Refunded',
    'ecommerce_order_log_payment_partially_refunded' => 'Partially refunded',
    'ecommerce_order_log_canceled' => 'Canceled by shop',
    'ecommerce_order_log_title' => 'Log',
    'ecommerce_order_log_singular' => 'line',
    'ecommerce_order_log_plural' => 'lines',
    'ecommerce_order_log_column_when' => 'When',
    'ecommerce_order_log_column_what' => 'What',
    'ecommerce_order_log_column_by' => 'By',
];
