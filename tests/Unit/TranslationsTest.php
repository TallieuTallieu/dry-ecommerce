<?php

declare(strict_types=1);

/*
 * sc-12779: every payment word reads through one chain — the project's lang
 * file, the package's own, dry's — in Response::$language. A language the
 * package has no file for reads English; a key nobody has reads as its plain
 * code.
 */

use dry\Dry;
use dry\http\Response;
use Tests\Support\FakeTranslator;
use Tnt\Ecommerce\I18n\Translations;
use Tnt\Ecommerce\Order\OrderLogKind;
use Tnt\Ecommerce\Payment\EntryKind;
use Tnt\Ecommerce\Payment\PaymentPosition;
use Tnt\Ecommerce\Payment\PaymentStatus;

/**
 * The keys of one of the package's own files.
 *
 * @return list<string>
 */
function packageKeys(string $language): array
{
    /** @var array<string, string> $words */
    $words = require dirname(__DIR__, 2) .
        '/src/I18n/data/' .
        $language .
        '.inc.php';

    return array_keys($words);
}

it('words the payment in the request\'s language', function (): void {
    Response::$language = 'nl';

    expect(PaymentStatus::Paid->label())->toBe('Betaald');
    expect(PaymentPosition::BalanceDue->label())->toBe('Saldo te ontvangen');

    Response::$language = 'fr';

    expect(PaymentStatus::Canceled->label())->toBe('Paiement annulé');
    expect(PaymentPosition::options()[7][1])->toBe('Annulé par la boutique');
});

it('reads English in a language the package has no file for', function (
    string $language
): void {
    Response::$language = $language;

    expect(PaymentStatus::Canceled->label())->toBe('Payment canceled');
})->with([
    'one dry has' => ['de'],
    'one dry lacks too' => ['pt'],
]);

it('reads a key nobody has as its plain code', function (): void {
    expect(Translations::word('ecommerce_provider_stripe', 'stripe'))->toBe(
        'stripe'
    );
});

it('lets an explicit translator win over the chain', function (): void {
    Response::$language = 'fr';

    expect(
        PaymentStatus::Paid->label(
            new FakeTranslator(['ecommerce_payment_status_paid' => 'Betaald'])
        )
    )->toBe('Betaald');
});

it(
    'lets the project\'s lang file override a word, and keeps the rest',
    function (): void {
        // Dry::$root cannot be unset again; the fixture holds only fr.
        Dry::$root = dirname(__DIR__) . '/Support/i18n';
        Response::$language = 'fr';

        expect(PaymentStatus::Paid->label())->toBe('Réglé');
        expect(PaymentStatus::Failed->label())->toBe('Échoué');
        expect(
            Translations::word(
                'ecommerce_payment_method_pointofsale_card',
                '',
                null,
                'Maestro'
            )
        )->toBe('Accueil (Maestro)');
        // dry's own words are last in the chain.
        expect(Translations::forCurrentLanguage()->get('date_F1'))->toBe(
            'janvier'
        );
    }
);

it('ships the same words in English, Dutch and French', function (): void {
    expect(packageKeys('nl'))->toBe(packageKeys('en'));
    expect(packageKeys('fr'))->toBe(packageKeys('en'));
});

it('words every status, position, entry kind and ledger outcome', function (
    string $language
): void {
    $keys = packageKeys($language);

    foreach (PaymentStatus::cases() as $status) {
        expect($keys)->toContain($status->translationKey());
    }

    foreach (PaymentPosition::cases() as $position) {
        expect($keys)->toContain($position->translationKey());
    }

    foreach (EntryKind::cases() as $kind) {
        expect($keys)->toContain('ecommerce_entry_kind_' . $kind->value);

        // The ledger's timeline words a reported status from the provider
        // and the status.
        if ($kind !== EntryKind::StatusReported) {
            expect($keys)->toContain('ecommerce_ledger_step_' . $kind->value);
        }
    }

    foreach (
        [
            ...array_map(
                static fn(PaymentStatus $status): string => $status->value,
                PaymentStatus::cases()
            ),
            'received',
            'credited',
            'open',
        ]
        as $outcome
    ) {
        expect($keys)->toContain('ecommerce_payment_outcome_' . $outcome);
    }
})->with(['en', 'nl', 'fr']);

it('words every line of the order log', function (string $language): void {
    $keys = packageKeys($language);

    foreach (OrderLogKind::cases() as $kind) {
        expect($keys)->toContain('ecommerce_order_log_' . $kind->value);
    }
})->with(['en', 'nl', 'fr']);
