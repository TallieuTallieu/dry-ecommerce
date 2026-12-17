<?php

/*
 * A project's own fr words, overriding two of the package's. Dry::$root
 * points at tests/Support/i18n in TranslationsTest; no other test reads fr
 * words these override.
 */

return [
    'ecommerce_payment_status_paid' => 'Réglé',
    'ecommerce_payment_method_pointofsale_card' => 'Accueil (%s)',
];
