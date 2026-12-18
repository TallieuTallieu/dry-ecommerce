<?php

/*
 * The package's own French words, under the keys a project overrides in
 * its app/i18n/fr.inc.php. Not yet checked by a French speaker. See
 * docs/payment.md#translating-the-packages-words.
 */

return [
    // Payment providers, by PaymentInterface::provider().
    'ecommerce_provider_manual' => 'Manuel',
    'ecommerce_provider_mollie' => 'Mollie',
    'ecommerce_provider_coupon' => 'Bon de réduction',
    'ecommerce_provider_null' => 'Aucun prestataire de paiement',
    'ecommerce_provider_voucher' => 'Bon d’achat',

    // Ledger entry kinds, by EntryKind. %s is the provider.
    'ecommerce_entry_kind_attempt_started' => 'Tentative commencée',
    'ecommerce_entry_kind_status_reported' => '%s a signalé',
    'ecommerce_entry_kind_captured' => 'Reçu',
    'ecommerce_entry_kind_refunded' => 'Remboursé',
    'ecommerce_entry_kind_refund_reversed' => 'Remboursement annulé',
    'ecommerce_entry_kind_chargeback' => 'Rétrofacturé',
    'ecommerce_entry_kind_chargeback_reversed' => 'Rétrofacturation annulée',
    'ecommerce_entry_kind_unknown_payment' => 'Identifiant de paiement inconnu',
    'ecommerce_entry_kind_credited' => 'Crédité',
    'ecommerce_entry_kind_attempt_abandoned' => 'Tentative abandonnée',
    'ecommerce_entry_kind_capture_reversed' => 'Réception annulée',

    // Payment statuses, by PaymentStatus.
    'ecommerce_payment_status_pending' => 'En attente',
    'ecommerce_payment_status_paid' => 'Payé',
    'ecommerce_payment_status_failed' => 'Échoué',
    'ecommerce_payment_status_canceled' => 'Paiement annulé',
    'ecommerce_payment_status_expired' => 'Expiré',
    'ecommerce_payment_status_refunded' => 'Remboursé',
    'ecommerce_payment_status_partially_refunded' => 'Partiellement remboursé',

    // Payment positions, by PaymentPosition.
    'ecommerce_payment_position_open' => 'Ouvert',
    'ecommerce_payment_position_paid' => 'Payé',
    'ecommerce_payment_position_balance_due' => 'Solde à recevoir',
    'ecommerce_payment_position_to_give_back' => 'À restituer',
    'ecommerce_payment_position_refunded' => 'Remboursé',
    'ecommerce_payment_position_partially_refunded' =>
        'Partiellement remboursé',
    'ecommerce_payment_position_not_paid' => 'Non payé',
    'ecommerce_payment_position_canceled' => 'Annulé par la boutique',

    // Payment methods, by the provider's code; _card with %s for the card's
    // brand.
    'ecommerce_payment_method_applepay' => 'Apple Pay',
    'ecommerce_payment_method_bancontact' => 'Bancontact',
    'ecommerce_payment_method_banktransfer' => 'Virement bancaire',
    'ecommerce_payment_method_belfius' => 'Belfius',
    'ecommerce_payment_method_cash' => 'Espèces',
    'ecommerce_payment_method_creditcard' => 'Carte de crédit',
    'ecommerce_payment_method_creditcard_card' => '%s',
    'ecommerce_payment_method_directdebit' => 'Domiciliation',
    'ecommerce_payment_method_free' => 'Gratuit',
    'ecommerce_payment_method_giftcard' => 'Carte cadeau',
    'ecommerce_payment_method_googlepay' => 'Google Pay',
    'ecommerce_payment_method_ideal' => 'iDEAL',
    'ecommerce_payment_method_kbc' => 'KBC/CBC',
    'ecommerce_payment_method_klarna' => 'Klarna',
    'ecommerce_payment_method_payconiq' => 'Payconiq',
    'ecommerce_payment_method_paypal' => 'PayPal',
    'ecommerce_payment_method_pointofsale' => 'Terminal de paiement',
    'ecommerce_payment_method_pointofsale_card' => 'Terminal de paiement (%s)',
    'ecommerce_payment_method_voucher' => 'Voucher',
    'ecommerce_payment_method_store_voucher' => 'Bon d’achat',

    // The ledger screen: its title, intro and column headers.
    'ecommerce_ledger_title' => 'Journal des paiements',
    'ecommerce_ledger_singular' => 'paiement',
    'ecommerce_ledger_plural' => 'paiements',
    'ecommerce_ledger_intro' =>
        'Chaque paiement, le plus récent d\'abord, tel que la boutique l\'a enregistré.',
    'ecommerce_ledger_column_started' => 'Commencé',
    'ecommerce_ledger_column_order' => 'Commande',
    'ecommerce_ledger_column_payment' => 'Paiement',
    'ecommerce_ledger_column_outcome' => 'Résultat',
    'ecommerce_ledger_column_received' => 'Reçu',
    'ecommerce_ledger_column_provider' => 'Prestataire',

    // A payment's outcome on the ledger: the status it was reported last
    // (by PaymentStatus), else received, credited or open.
    'ecommerce_payment_outcome_pending' => 'En attente',
    'ecommerce_payment_outcome_paid' => 'Payé',
    'ecommerce_payment_outcome_failed' => 'Échoué',
    'ecommerce_payment_outcome_canceled' => 'Annulé',
    'ecommerce_payment_outcome_expired' => 'Expiré',
    'ecommerce_payment_outcome_refunded' => 'Remboursé',
    'ecommerce_payment_outcome_partially_refunded' => 'Partiellement remboursé',
    'ecommerce_payment_outcome_received' => 'Reçu',
    'ecommerce_payment_outcome_credited' => 'Crédité',
    'ecommerce_payment_outcome_open' => 'Ouvert',

    // A ledger entry as a step of a payment's timeline, by EntryKind; a
    // reported status reads as the provider and the status.
    'ecommerce_ledger_step_attempt_started' => 'commencé',
    'ecommerce_ledger_step_captured' => 'reçu',
    'ecommerce_ledger_step_refunded' => 'remboursé',
    'ecommerce_ledger_step_refund_reversed' => 'remboursement annulé',
    'ecommerce_ledger_step_chargeback' => 'rétrofacturé',
    'ecommerce_ledger_step_chargeback_reversed' => 'rétrofacturation annulée',
    'ecommerce_ledger_step_unknown_payment' =>
        'identifiant de paiement inconnu',
    'ecommerce_ledger_step_credited' => 'crédité',
    'ecommerce_ledger_step_attempt_abandoned' => 'abandonné',
    'ecommerce_ledger_step_capture_reversed' => 'rendu',

    // The coupon screen's voucher type, and a voucher's History page: its
    // title, intro, column headers and the entries that move its balance,
    // by EntryKind.
    'ecommerce_coupon_type_voucher' => 'Bon d’achat',
    'ecommerce_coupon_voucher_description' =>
        'De l’argent : il paie la commande sur son solde et ne déduit rien du total.',
    'ecommerce_voucher_history_title' => 'Historique',
    'ecommerce_voucher_history_singular' => 'écriture',
    'ecommerce_voucher_history_plural' => 'écritures',
    'ecommerce_voucher_history_intro' =>
        'Chaque utilisation, restitution et crédit, le plus récent d’abord. Le montant est son effet sur le solde.',
    'ecommerce_voucher_history_column_date' => 'Date',
    'ecommerce_voucher_history_column_order' => 'Commande',
    'ecommerce_voucher_history_column_kind' => 'Mouvement',
    'ecommerce_voucher_history_column_amount' => 'Montant',
    'ecommerce_voucher_history_kind_captured' => 'Utilisé',
    'ecommerce_voucher_history_kind_capture_reversed' => 'Rendu',
    'ecommerce_voucher_history_kind_credited' => 'Recrédité',

    // The order log: a package line by OrderLogKind, %s an amount; then
    // its screen's title and column headers.
    'ecommerce_order_log_placed' => 'Passée, total %s',
    'ecommerce_order_log_re_placed' => 'Repassée, total %s',
    'ecommerce_order_log_money_received' => 'Reçu %s',
    'ecommerce_order_log_credited' => 'Crédité %s',
    'ecommerce_order_log_balance_changed' => 'Solde %s → %s',
    'ecommerce_order_log_paid' => 'Payée',
    'ecommerce_order_log_payment_failed' => 'Paiement échoué',
    'ecommerce_order_log_payment_canceled' => 'Paiement annulé',
    'ecommerce_order_log_payment_expired' => 'Paiement expiré',
    'ecommerce_order_log_payment_refunded' => 'Remboursée',
    'ecommerce_order_log_payment_partially_refunded' =>
        'Partiellement remboursée',
    'ecommerce_order_log_canceled' => 'Annulée par la boutique',
    'ecommerce_order_log_title' => 'Historique',
    'ecommerce_order_log_singular' => 'ligne',
    'ecommerce_order_log_plural' => 'lignes',
    'ecommerce_order_log_column_when' => 'Quand',
    'ecommerce_order_log_column_what' => 'Quoi',
    'ecommerce_order_log_column_by' => 'Par',
];
