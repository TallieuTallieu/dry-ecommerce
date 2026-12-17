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
];
