<?php

declare(strict_types=1);

/*
 * The read-only ledger screen: bound, never registered, unable to write, and
 * what its rows say.
 *
 * Runs without a booted dry admin, so it checks what the provider binds and
 * what the manager is made of — not how the admin renders it. That nothing
 * lands in admin\Router::$modules is not asserted: loading Router requires
 * the host's app/configuration/admin.inc.php.
 */

use dry\admin\component\Group;
use dry\admin\component\StringView;
use dry\admin\component\Summary;
use dry\admin\Portal;
use dry\http\Response;
use dry\orm\component\InlineManager;
use dry\orm\component\Pagination;
use dry\orm\component\Search;
use dry\orm\sort\StaticSorter;
use Oak\Config\Repository;
use Oak\Contracts\Config\RepositoryInterface;
use Tests\Support\InMemoryOrder;
use Tests\Support\WebContainer;
use Tnt\Ecommerce\Admin\LedgerManager;
use Tnt\Ecommerce\Admin\LedgerPayment;
use Tnt\Ecommerce\Admin\OrderPage;
use Tnt\Ecommerce\Admin\PaymentSearcher;
use Tnt\Ecommerce\Contracts\LedgerPortalInterface;
use Tnt\Ecommerce\EcommerceServiceProvider;
use Tnt\Ecommerce\Model\Order;
use Tnt\Ecommerce\Model\PaymentEntry;
use Tnt\Ecommerce\Money;
use Tnt\Ecommerce\Order\OrderState;
use Tnt\Ecommerce\Payment\EntryKind;
use Tnt\Ecommerce\Payment\PaymentDashboard;
use Tnt\Ecommerce\Payment\PaymentStatus;

it(
    'binds the ledger portal to a portal holding the ledger manager',
    function (): void {
        $app = new WebContainer();
        $app->instance(RepositoryInterface::class, new Repository([]));

        (new EcommerceServiceProvider())->register($app);

        $portal = $app->get(LedgerPortalInterface::class);

        expect($portal)->toBeInstanceOf(Portal::class);

        /** @var Portal $portal */
        expect($portal->modules)->toHaveCount(1);
        expect($portal->modules[0])->toBeInstanceOf(LedgerManager::class);
    }
);

it('offers nothing that writes, nor a popup to view', function (): void {
    $manager = new LedgerManager();

    // No create, edit, delete or view: a row opens nothing.
    expect($manager->actions)->toBe([]);
    expect($manager->index->row_action)->toBeNull();
});

/**
 * An unsaved ledger entry; Mollie's, on its payment `tr_1`, unless told
 * otherwise.
 *
 * @param array<string, mixed> $fields
 */
function ledgerEntry(EntryKind $kind, array $fields = []): PaymentEntry
{
    $entry = new PaymentEntry();
    $entry->provider = 'mollie';
    $entry->payment_id = 'tr_1';
    $entry->kind = $kind->value;

    foreach ($fields as $field => $value) {
        $entry->$field = $value;
    }

    return $entry;
}

/**
 * The fields of the manager's StringView columns, in order.
 *
 * @return list<string>
 */
function ledgerColumns(LedgerManager $manager): array
{
    $fields = [];

    foreach ($manager->index->components as $component) {
        if ($component instanceof StringView) {
            $fields[] = $component->field;
        }
    }

    return $fields;
}

afterEach(function (): void {
    PaymentDashboard::forget('mollie');
    OrderPage::forget();
});

it(
    'keeps euros() as the deprecated alias of Money::format()',
    function (): void {
        foreach ([21199, 0, -2000, PHP_INT_MIN] as $cents) {
            expect(LedgerManager::euros($cents))->toBe(Money::format($cents));
        }
    }
);

it(
    'keeps the deprecated entry() reading a money entry as a sentence, signed the way the money went',
    function (): void {
        expect(
            LedgerManager::entry(
                ledgerEntry(EntryKind::Captured, [
                    'amount' => 21199,
                    'method' => 'bancontact',
                ])
            )
        )->toBe('Received € 211,99 · Bancontact');

        expect(
            LedgerManager::entry(
                ledgerEntry(EntryKind::Captured, [
                    'amount' => 1250,
                    'method' => 'creditcard',
                    'card_label' => 'Mastercard',
                ])
            )
        )->toBe('Received € 12,50 · Mastercard');

        expect(
            LedgerManager::entry(
                ledgerEntry(EntryKind::Captured, ['amount' => 0])
            )
        )->toBe('Received € 0,00');

        expect(
            LedgerManager::entry(
                ledgerEntry(EntryKind::Refunded, ['amount' => 2000])
            )
        )->toBe('Refunded −€ 20,00');

        expect(
            LedgerManager::entry(
                ledgerEntry(EntryKind::RefundReversed, ['amount' => 2000])
            )
        )->toBe('Refund reversed € 20,00');

        expect(
            LedgerManager::entry(
                ledgerEntry(EntryKind::Chargeback, ['amount' => 21199])
            )
        )->toBe('Charged back −€ 211,99');

        expect(
            LedgerManager::entry(
                ledgerEntry(EntryKind::ChargebackReversed, ['amount' => 21199])
            )
        )->toBe('Chargeback reversed € 211,99');
    }
);

it(
    'keeps the deprecated entry() reading the entries around the money',
    function (): void {
        expect(
            LedgerManager::entry(ledgerEntry(EntryKind::AttemptStarted))
        )->toBe('Attempt started');

        expect(
            LedgerManager::entry(
                ledgerEntry(EntryKind::StatusReported, ['status' => 'paid'])
            )
        )->toBe('Mollie reported: Paid');

        expect(
            LedgerManager::entry(
                ledgerEntry(EntryKind::StatusReported, [
                    'status' => 'partially_refunded',
                ])
            )
        )->toBe('Mollie reported: Partially refunded');

        // The payment's own word, not the shop canceling the order.
        expect(
            LedgerManager::entry(
                ledgerEntry(EntryKind::StatusReported, ['status' => 'canceled'])
            )
        )->toBe('Mollie reported: Payment canceled');

        expect(
            LedgerManager::entry(
                ledgerEntry(EntryKind::StatusReported, [
                    'status' => 'authorized',
                ])
            )
        )->toBe('Mollie reported: authorized');

        expect(
            LedgerManager::entry(
                ledgerEntry(EntryKind::StatusReported, ['status' => null])
            )
        )->toBe('Mollie reported');

        expect(
            LedgerManager::entry(ledgerEntry(EntryKind::UnknownPayment))
        )->toBe('Unknown payment id');
    }
);

it(
    'keeps the deprecated entry() wording every kind, an amount for every one that moves money',
    function (): void {
        foreach (EntryKind::cases() as $kind) {
            $sentence = LedgerManager::entry(
                ledgerEntry($kind, ['amount' => 100])
            );

            expect($sentence)->not->toBe('');
            expect(str_contains($sentence, '€ 1,00'))->toBe(
                $kind->movesMoney()
            );
        }
    }
);

it(
    'keeps the deprecated quiet() true for an attempt\'s start and a reported status only',
    function (): void {
        foreach (EntryKind::cases() as $kind) {
            expect(LedgerManager::quiet(ledgerEntry($kind)))->toBe(
                in_array(
                    $kind,
                    [EntryKind::AttemptStarted, EntryKind::StatusReported],
                    true
                )
            );
        }
    }
);

it(
    'keeps the deprecated reference() null where it is the payment id',
    function (): void {
        expect(
            LedgerManager::reference(
                ledgerEntry(EntryKind::Captured, ['reference' => 'tr_1'])
            )
        )->toBeNull();

        expect(
            LedgerManager::reference(
                ledgerEntry(EntryKind::AttemptStarted, ['reference' => null])
            )
        )->toBeNull();

        expect(
            LedgerManager::reference(
                ledgerEntry(EntryKind::Refunded, ['reference' => 're_1'])
            )
        )->toBe('re_1');
    }
);

it(
    'links no provider to a dashboard until one is registered',
    function (): void {
        expect(PaymentDashboard::url('mollie', 'tr_1'))->toBeNull();

        PaymentDashboard::register(
            'mollie',
            static fn(
                string $id
            ): string => 'https://my.mollie.com/dashboard/payments/' . $id
        );

        expect(PaymentDashboard::url('mollie', 'tr_1'))->toBe(
            'https://my.mollie.com/dashboard/payments/tr_1'
        );
        expect(PaymentDashboard::url('mollie', ''))->toBeNull();
        expect(PaymentDashboard::url('stripe', 'pi_1'))->toBeNull();

        PaymentDashboard::forget('mollie');

        expect(PaymentDashboard::url('mollie', 'tr_1'))->toBeNull();
    }
);

it('treats a link that answers nothing as none', function (): void {
    PaymentDashboard::register('mollie', static fn(string $id): string => '');

    expect(PaymentDashboard::url('mollie', 'tr_1'))->toBeNull();
});

it(
    'keeps the deprecated dashboard() linking an attempt\'s start or an unknown id only',
    function (): void {
        PaymentDashboard::register(
            'mollie',
            static fn(string $id): string => 'https://dashboard.test/' . $id
        );

        foreach (EntryKind::cases() as $kind) {
            $first = in_array(
                $kind,
                [EntryKind::AttemptStarted, EntryKind::UnknownPayment],
                true
            );

            expect(LedgerManager::dashboard(ledgerEntry($kind)))->toBe(
                $first ? 'https://dashboard.test/tr_1' : null
            );
        }
    }
);

it(
    'shows the order, a search box and pages in the stand-alone module',
    function (): void {
        $manager = new LedgerManager();

        expect(ledgerColumns($manager))->toBe([
            'order',
            'method',
            'status',
            'amount',
            'provider',
        ]);
        expect($manager->index->paginator)->not->toBeNull();
        expect($manager->index->searcher)->not->toBeNull();
        expect($manager->header[0])->toBeInstanceOf(Search::class);
        expect($manager->footer[0])->toBeInstanceOf(Pagination::class);
    }
);

it(
    'drops the order, the search box and the pages on an order\'s page',
    function (): void {
        $inline = LedgerManager::onOrder();
        $manager = $inline->manager_to_inline;

        expect($manager)->toBeInstanceOf(LedgerManager::class);
        assert($manager instanceof LedgerManager);
        expect($inline->restrict_by_foreign_key)->toBe('order');
        expect(ledgerColumns($manager))->toBe([
            'method',
            'status',
            'amount',
            'provider',
        ]);
        expect($manager->index->paginator)->toBeNull();
        expect($manager->header)->toBe([]);
        expect($manager->footer)->toBe([]);
    }
);

it(
    'keeps the stand-alone look when inlined by hand rather than through onOrder()',
    function (): void {
        $manager = new LedgerManager();
        InlineManager::create($manager)->set_foreign_key('order');
        $manager->preprocess_request();

        expect(ledgerColumns($manager))->toBe([
            'order',
            'method',
            'status',
            'amount',
            'provider',
        ]);
        expect($manager->index->paginator)->not->toBeNull();
    }
);

it('words entries and methods in the request\'s language', function (): void {
    Response::$language = 'nl';

    expect(
        LedgerManager::entry(
            ledgerEntry(EntryKind::StatusReported, ['status' => 'canceled'])
        )
    )->toBe('Mollie meldde: Betaling geannuleerd');

    expect(
        LedgerManager::entry(
            ledgerEntry(EntryKind::Captured, [
                'amount' => 1250,
                'method' => 'pointofsale',
                'card_label' => 'Maestro',
            ])
        )
    )->toBe('Ontvangen € 12,50 · Betaalterminal (Maestro)');

    $manual = ledgerEntry(EntryKind::Captured, [
        'provider' => 'manual',
        'method' => 'cash',
    ]);
    expect(LedgerManager::payment($manual))->toBe('Handmatig · tr_1');
    expect(LedgerManager::method($manual))->toBe('Contant');
});

it('shows no order for an entry filed under none', function (): void {
    $entry = ledgerEntry(EntryKind::UnknownPayment);
    $entry->order = null;

    expect(LedgerManager::order($entry))->toBeNull();
});

it(
    'shows how a capture was paid, and nothing without a method',
    function (): void {
        $entry = ledgerEntry(EntryKind::Captured);

        $entry->method = 'creditcard';
        $entry->card_label = 'Mastercard';
        expect(LedgerManager::method($entry))->toBe('Mastercard');

        $entry->card_label = null;
        expect(LedgerManager::method($entry))->toBe('Credit card');

        $entry->method = 'pointofsale';
        $entry->card_label = 'Maestro';
        expect(LedgerManager::method($entry))->toBe('Terminal (Maestro)');

        // A method with no _card word: its word, a middle dot, the brand.
        $entry->method = 'bancontact';
        expect(LedgerManager::method($entry))->toBe('Bancontact · Maestro');

        // A voucher's take has its own word, apart from Mollie's voucher.
        $entry->method = 'store_voucher';
        $entry->card_label = null;
        expect(LedgerManager::method($entry))->toBe('Store voucher');
        $entry->method = 'voucher';
        expect(LedgerManager::method($entry))->toBe('Voucher');

        // A code nobody words reads as itself.
        $entry->method = 'twint';
        $entry->card_label = null;
        expect(LedgerManager::method($entry))->toBe('twint');

        $entry->method = null;
        $entry->card_label = 'Maestro';
        expect(LedgerManager::method($entry))->toBe('Maestro');

        $entry->card_label = null;
        expect(LedgerManager::method($entry))->toBeNull();
    }
);

/**
 * The summary's lines, label => text, read for one order.
 *
 * @return array<string, string|null>
 */
function summaryLines(InMemoryOrder $order): array
{
    $group = LedgerManager::summary();
    $summary = $group->components[0];

    expect($summary)->toBeInstanceOf(Summary::class);
    assert($summary instanceof Summary);

    $lines = [];

    foreach (
        [...$summary->rows, $summary->total, $summary->total_note]
        as $line
    ) {
        assert($line !== null && $line['value'] !== null);
        $lines[$line['label']] = $line['value']($order);
    }

    return $lines;
}

it(
    'sums an order\'s money above the ledger: paid, credited, refunded and the balance they leave',
    function (): void {
        $order = new InMemoryOrder();
        $order->total = 12000;
        // 120 − (100 − 10 − 5), as the ledger writes it with the status.
        $order->balance = 3500;
        $order->payment_status = PaymentStatus::Paid->value;
        $order->entries = [
            ledgerEntry(EntryKind::Captured, ['amount' => 10000]),
            ledgerEntry(EntryKind::Refunded, ['amount' => 1000]),
            ledgerEntry(EntryKind::Credited, ['amount' => 500]),
        ];

        expect(summaryLines($order))->toBe([
            'Total' => '€ 120,00',
            'Paid' => '€ 100,00',
            'Credited' => '€ 5,00',
            'Refunded' => '€ 10,00',
            'Balance' => 'To come in € 35,00',
            'Position' => 'Balance due',
        ]);
    }
);

it(
    'reads the balance placement wrote, and calls an unpaid order open',
    function (): void {
        // A placed order before its first payment: place() wrote its whole
        // total as the balance; the position reads the status.
        $order = new InMemoryOrder();
        $order->total = 12000;
        $order->balance = 12000;
        $order->payment_status = PaymentStatus::Pending->value;

        expect(summaryLines($order)['Balance'])->toBe('To come in € 120,00');
        expect(summaryLines($order)['Position'])->toBe('Open');
    }
);

it('reads the stored balance when the ledger wrote one', function (): void {
    $order = new InMemoryOrder();
    $order->total = 8000;
    $order->balance = -2000;
    $order->payment_status = PaymentStatus::Paid->value;
    $order->entries = [ledgerEntry(EntryKind::Captured, ['amount' => 10000])];

    expect(summaryLines($order)['Balance'])->toBe('To give back € 20,00');
    expect(summaryLines($order)['Position'])->toBe('To give back');
});

it('words a balance by its sign, never as balance due', function (): void {
    foreach ([PaymentStatus::Pending, PaymentStatus::Paid] as $status) {
        expect(LedgerManager::balance(2000, $status, OrderState::Placed))->toBe(
            'To come in € 20,00'
        );
        expect(
            LedgerManager::balance(-2000, $status, OrderState::Placed)
        )->toBe('To give back € 20,00');
        expect(LedgerManager::balance(0, $status, OrderState::Placed))->toBe(
            '€ 0,00'
        );
    }
});

it(
    'gives the bare figure where the balance means nothing to come in',
    function (PaymentStatus $status): void {
        // A refund on an unchanged total raises the balance: a refunded
        // order would read "To come in" its whole total.
        expect(
            LedgerManager::balance(12000, $status, OrderState::Placed)
        )->toBe('€ 120,00');
        expect(
            LedgerManager::balance(-2000, $status, OrderState::Placed)
        )->toBe('−€ 20,00');
        expect(LedgerManager::balance(0, $status, OrderState::Placed))->toBe(
            '€ 0,00'
        );
    }
)->with([
    'partially refunded' => [PaymentStatus::PartiallyRefunded],
    'refunded' => [PaymentStatus::Refunded],
    'failed' => [PaymentStatus::Failed],
    'canceled' => [PaymentStatus::Canceled],
    'expired' => [PaymentStatus::Expired],
]);

it('sums a fully refunded order without calling it owed', function (): void {
    $order = new InMemoryOrder();
    $order->total = 12000;
    $order->balance = 12000;
    $order->payment_status = PaymentStatus::Refunded->value;
    $order->entries = [
        ledgerEntry(EntryKind::Captured, ['amount' => 12000]),
        ledgerEntry(EntryKind::Refunded, ['amount' => 12000]),
    ];

    expect(summaryLines($order)['Balance'])->toBe('€ 120,00');
    expect(summaryLines($order)['Position'])->toBe('Refunded');
});

it(
    'sums a canceled order as money to give back, then settled',
    function (): void {
        // sc-12664: a canceled order owes nothing, so all it kept is to give
        // back until a credit (or a refund) brings it to nothing.
        $order = new InMemoryOrder();
        $order->state = OrderState::Canceled->value;
        $order->total = 12000;
        $order->balance = -12000;
        $order->payment_status = PaymentStatus::Paid->value;
        $order->entries = [
            ledgerEntry(EntryKind::Captured, ['amount' => 12000]),
        ];

        expect(summaryLines($order))->toBe([
            'Total' => '€ 120,00',
            'Paid' => '€ 120,00',
            'Credited' => '€ 0,00',
            'Refunded' => '€ 0,00',
            'Balance' => 'To give back € 120,00',
            'Position' => 'Canceled by shop',
        ]);

        // Written behind the order's back: it reads its entries once.
        $order->entries[] = ledgerEntry(EntryKind::Credited, [
            'amount' => 12000,
        ]);
        $order->forgetPaymentEntries();
        $order->balance = 0;

        expect(summaryLines($order)['Credited'])->toBe('€ 120,00');
        expect(summaryLines($order)['Balance'])->toBe('€ 0,00');
        expect(summaryLines($order)['Position'])->toBe('Canceled by shop');
    }
);

it('words a canceled order\'s balance whatever its status', function (
    PaymentStatus $status
): void {
    // A canceled order owes no total, so a refund cannot make its
    // balance read as owing: the figure is always money to give back.
    expect(LedgerManager::balance(-4000, $status, OrderState::Canceled))->toBe(
        'To give back € 40,00'
    );
})->with([
    'paid' => [PaymentStatus::Paid],
    'partially refunded' => [PaymentStatus::PartiallyRefunded],
]);

it('titles the summary as the balance it ends on', function (): void {
    $group = LedgerManager::summary();

    expect($group)->toBeInstanceOf(Group::class);
    expect($group->title)->toBe('Balance');
});

it('leaves every line empty for a row that is no order', function (): void {
    $summary = LedgerManager::summary()->components[0];
    assert($summary instanceof Summary);

    foreach (
        [...$summary->rows, $summary->total, $summary->total_note]
        as $line
    ) {
        assert($line !== null && $line['value'] !== null);
        expect($line['value'](new stdClass()))->toBeNull();
    }
});

/**
 * A time on the day the ledger's payments start, as the ledger stores it.
 */
function ledgerTime(string $time, string $day = '2026-12-16'): int
{
    $timestamp = strtotime($day . ' ' . $time);
    assert(is_int($timestamp));

    return $timestamp;
}

/**
 * A payment's row on the ledger: its first entry, an attempt Mollie started
 * at 08:37 on `tr_1` unless told otherwise, with the later entries kept for
 * it as LedgerPayment::query() keeps a page's.
 *
 * @param array<string, mixed> $fields The first entry's.
 */
function ledgerPayment(
    array $fields = [],
    PaymentEntry ...$later
): LedgerPayment {
    $payment = new LedgerPayment();
    $payment->provider = 'mollie';
    $payment->payment_id = 'tr_1';
    $payment->kind = EntryKind::AttemptStarted->value;
    $payment->created = ledgerTime('08:37');

    foreach ($fields as $field => $value) {
        $payment->$field = $value;
    }

    LedgerPayment::remember([$payment, ...$later]);

    return $payment;
}

/**
 * What the stand-alone module's row says for a payment: each column's
 * value, with its note, style and links.
 *
 * @return array<mixed>
 */
function ledgerRow(LedgerPayment $payment): array
{
    return (new LedgerManager())->index->get_row_json_data($payment);
}

/**
 * An order as the ledger reads it: its row id and public reference.
 */
function ledgerOrder(int $id, ?string $reference = null): Order
{
    $order = new Order();
    $order->id = $id;
    $order->order_id = $reference;

    return $order;
}

it(
    'lists a row per payment, its first entry, the newest first',
    function (): void {
        $manager = new LedgerManager();

        expect($manager->model)->toBe(LedgerPayment::class);
        expect($manager->where)->toBe([LedgerPayment::FIRST_ENTRY]);
        expect(LedgerPayment::FIRST_ENTRY)->toBe(
            'NOT EXISTS (SELECT 1 FROM `ecommerce_payment_entry` AS `earlier`' .
                ' WHERE `earlier`.`provider` = `ecommerce_payment_entry`.`provider`' .
                ' AND `earlier`.`payment_id` = `ecommerce_payment_entry`.`payment_id`' .
                ' AND `earlier`.`id` < `ecommerce_payment_entry`.`id`)'
        );
        expect($manager->index->sorter)->toBeInstanceOf(StaticSorter::class);
        expect($manager->index->sorter?->get_sql_order_by($manager))->toBe(
            '`ecommerce_payment_entry`.`id` DESC'
        );
        expect($manager->index->paginator?->per_page)->toBe(25);
        expect($manager->index->group_by)->toBeNull();
    }
);

it(
    'searches the payment id, the order and a reference on any of its entries',
    function (): void {
        $manager = new LedgerManager();
        $searcher = $manager->index->searcher;

        expect($searcher)->toBeInstanceOf(PaymentSearcher::class);
        assert($searcher instanceof PaymentSearcher);

        expect($searcher->get_sql_test($manager, 're_1'))->toBe([
            '`ecommerce_payment_entry`.`payment_id` LIKE ?' .
            ' OR `ecommerce_payment_entry`.`order` LIKE ?' .
            ' OR `ecommerce_order`.`order_id` LIKE ?' .
            ' OR EXISTS (SELECT 1 FROM `ecommerce_payment_entry` AS `entry`' .
            ' WHERE `entry`.`provider` = `ecommerce_payment_entry`.`provider`' .
            ' AND `entry`.`payment_id` = `ecommerce_payment_entry`.`payment_id`' .
            ' AND `entry`.`reference` LIKE ?)',
            '%re_1%',
            '%re_1%',
            '%re_1%',
            '%re_1%',
        ]);
    }
);

it('shows a paid payment on one row', function (): void {
    $payment = ledgerPayment(
        ['order' => ledgerOrder(7, '2026-0001')],
        ledgerEntry(EntryKind::Captured, [
            'created' => ledgerTime('08:37'),
            'amount' => 17465,
            'method' => 'bancontact',
            'reference' => 'tr_1',
        ]),
        ledgerEntry(EntryKind::StatusReported, [
            'created' => ledgerTime('08:38'),
            'status' => 'paid',
        ])
    );

    expect(ledgerRow($payment))->toMatchArray([
        'created' => ledgerTime('08:37'),
        'order' => '7 · 2026-0001',
        'method' => 'Bancontact',
        'method__note' =>
            '08:37 started → 08:37 received € 174,65 → 08:38 mollie: paid',
        'method__external_link' => null,
        'status' => 'Paid',
        'status__style' => StringView::STYLE_LABEL_SUCCESS,
        'amount' => '€ 174,65',
        'provider' => 'Mollie',
        'provider__note' => 'tr_1',
    ]);
});

it('shows a failed attempt without a method or money', function (): void {
    // The provider names the method only once money comes in.
    $payment = ledgerPayment(
        [],
        ledgerEntry(EntryKind::StatusReported, [
            'created' => ledgerTime('08:39'),
            'status' => 'failed',
        ])
    );

    expect(ledgerRow($payment))->toMatchArray([
        'method' => '—',
        'method__note' => '08:37 started → 08:39 mollie: failed',
        'status' => 'Failed',
        'status__style' => StringView::STYLE_LABEL_ERROR,
        'amount' => '—',
    ]);
});

it('reads the outcome off the status reported last', function (
    string $status,
    string $outcome,
    string $style
): void {
    $payment = ledgerPayment(
        [],
        ledgerEntry(EntryKind::StatusReported, [
            'created' => ledgerTime('08:38'),
            'status' => 'pending',
        ]),
        ledgerEntry(EntryKind::StatusReported, [
            'created' => ledgerTime('08:39'),
            'status' => $status,
        ]),
        // A status the package does not know leaves the last one standing.
        ledgerEntry(EntryKind::StatusReported, [
            'created' => ledgerTime('08:40'),
            'status' => 'authorized',
        ])
    );

    expect(ledgerRow($payment))->toMatchArray([
        'status' => $outcome,
        'status__style' => $style,
    ]);
})->with([
    'paid' => ['paid', 'Paid', StringView::STYLE_LABEL_SUCCESS],
    'pending' => ['pending', 'Waiting', StringView::STYLE_LABEL_DEFAULT],
    'failed' => ['failed', 'Failed', StringView::STYLE_LABEL_ERROR],
    'canceled' => ['canceled', 'Canceled', StringView::STYLE_LABEL_DISABLED],
    'expired' => ['expired', 'Expired', StringView::STYLE_LABEL_DISABLED],
    'refunded' => ['refunded', 'Refunded', StringView::STYLE_LABEL_WARNING],
    'partially refunded' => [
        'partially_refunded',
        'Partly refunded',
        StringView::STYLE_LABEL_WARNING,
    ],
]);

it(
    'calls a payment without a status received once money came in, else open',
    function (): void {
        $received = ledgerPayment([
            'provider' => 'manual',
            'payment_id' => 'manual_1',
            'kind' => EntryKind::Captured->value,
            'amount' => 5000,
            'method' => 'cash',
        ]);

        expect(ledgerRow($received))->toMatchArray([
            'method' => 'Cash',
            'method__note' => '08:37 received € 50,00',
            'status' => 'Received',
            'status__style' => StringView::STYLE_LABEL_SUCCESS,
            'amount' => '€ 50,00',
            'provider' => 'Manual',
            'provider__note' => 'manual_1',
        ]);

        expect(ledgerRow(ledgerPayment()))->toMatchArray([
            'status' => 'Open',
            'status__style' => StringView::STYLE_LABEL_DEFAULT,
        ]);
    }
);

it('calls an attempt the shop abandoned canceled', function (
    PaymentEntry ...$reported
): void {
    $payment = ledgerPayment(
        [],
        ...[
            ...$reported,
            ledgerEntry(EntryKind::AttemptAbandoned, [
                'created' => ledgerTime('08:45'),
            ]),
        ]
    );

    expect(ledgerRow($payment))->toMatchArray([
        'status' => 'Canceled',
        'status__style' => StringView::STYLE_LABEL_DISABLED,
        'amount' => '—',
    ]);
})->with([
    'without a status' => [],
    'after a pending report' => [
        ledgerEntry(EntryKind::StatusReported, [
            'created' => ledgerTime('08:38'),
            'status' => 'pending',
        ]),
    ],
]);

it('calls a voucher payment that paid the order whole paid', function (): void {
    $take = [
        'provider' => 'voucher',
        'payment_id' => 'voucher_1',
        'reference' => 'voucher_1',
    ];
    $paid = ledgerEntry(EntryKind::StatusReported, [
        ...$take,
        'status' => 'paid',
        'created' => ledgerTime('08:37'),
    ]);

    expect(
        ledgerRow(
            ledgerPayment(
                [
                    ...$take,
                    'kind' => EntryKind::Captured->value,
                    'amount' => 10000,
                    'method' => 'store_voucher',
                ],
                $paid
            )
        )
    )->toMatchArray([
        'status' => 'Paid',
        'status__style' => StringView::STYLE_LABEL_SUCCESS,
    ]);

    // Given back, it reads canceled all the same.
    expect(
        ledgerRow(
            ledgerPayment(
                [
                    ...$take,
                    'kind' => EntryKind::Captured->value,
                    'amount' => 10000,
                    'method' => 'store_voucher',
                ],
                $paid,
                ledgerEntry(EntryKind::CaptureReversed, [
                    ...$take,
                    'amount' => 10000,
                    'created' => ledgerTime('08:45'),
                ])
            )
        )
    )->toMatchArray(['status' => 'Canceled']);
});

it('calls a voucher payment given back canceled', function (): void {
    $take = [
        'provider' => 'voucher',
        'payment_id' => 'voucher_1',
        'reference' => 'voucher_1',
        'amount' => 3000,
    ];
    $payment = ledgerPayment(
        [
            ...$take,
            'kind' => EntryKind::Captured->value,
            'method' => 'store_voucher',
        ],
        ledgerEntry(EntryKind::CaptureReversed, [
            ...$take,
            'created' => ledgerTime('08:45'),
        ])
    );

    expect(ledgerRow($payment))->toMatchArray([
        'status' => 'Canceled',
        'status__style' => StringView::STYLE_LABEL_DISABLED,
        'amount' => '—',
    ]);
});

it(
    'reads an abandoned attempt that money came in on by the usual rule',
    function (): void {
        $abandoned = ledgerEntry(EntryKind::AttemptAbandoned, [
            'created' => ledgerTime('08:45'),
        ]);
        $captured = ledgerEntry(EntryKind::Captured, [
            'created' => ledgerTime('08:50'),
            'amount' => 5000,
        ]);

        expect(
            ledgerRow(ledgerPayment([], $abandoned, $captured))
        )->toMatchArray([
            'status' => 'Received',
            'status__style' => StringView::STYLE_LABEL_SUCCESS,
            'amount' => '€ 50,00',
        ]);

        expect(
            ledgerRow(
                ledgerPayment(
                    [],
                    $abandoned,
                    $captured,
                    ledgerEntry(EntryKind::StatusReported, [
                        'created' => ledgerTime('08:51'),
                        'status' => 'paid',
                    ])
                )
            )
        )->toMatchArray([
            'status' => 'Paid',
            'status__style' => StringView::STYLE_LABEL_SUCCESS,
        ]);
    }
);

it(
    'sums the money a payment kept: captured, less refunds and chargebacks, plus reversals',
    function (): void {
        $payment = ledgerPayment(
            [],
            ledgerEntry(EntryKind::Captured, [
                'created' => ledgerTime('08:38'),
                'amount' => 10000,
            ]),
            ledgerEntry(EntryKind::Refunded, [
                'created' => ledgerTime('09:00'),
                'amount' => 2000,
            ]),
            ledgerEntry(EntryKind::RefundReversed, [
                'created' => ledgerTime('09:05'),
                'amount' => 2000,
            ]),
            ledgerEntry(EntryKind::Chargeback, [
                'created' => ledgerTime('10:00', '2026-12-18'),
                'amount' => 1000,
            ])
        );

        expect($payment->received())->toBe(9000);
        expect(ledgerRow($payment))->toMatchArray([
            'amount' => '€ 90,00',
            // A step on another day than the start carries its date.
            'method__note' =>
                '08:37 started → 08:38 received € 100,00 → 09:00 refunded −€ 20,00' .
                ' → 09:05 refund reversed € 20,00 → 18/12 10:00 charged back −€ 10,00',
        ]);
    }
);

it('calls a credit credited, with no money received', function (): void {
    $credit = ledgerPayment([
        'provider' => 'coupon',
        'payment_id' => 'credit_1',
        'kind' => EntryKind::Credited->value,
        'amount' => 2000,
    ]);

    expect($credit->received())->toBe(0);
    expect(ledgerRow($credit))->toMatchArray([
        'status' => 'Credited',
        'status__style' => StringView::STYLE_LABEL_DEFAULT,
        'amount' => '—',
        'method__note' => '08:37 credited € 20,00',
    ]);
});

it(
    'links the payment to its provider\'s dashboard once one is registered',
    function (): void {
        $payment = ledgerPayment();

        PaymentDashboard::register(
            'mollie',
            static fn(string $id): string => 'https://dashboard.test/' . $id
        );

        expect(ledgerRow($payment)['method__external_link'])->toBe(
            'https://dashboard.test/tr_1'
        );
    }
);

it(
    'links the order to the shop\'s order page once one is registered, escaped',
    function (): void {
        $payment = ledgerPayment(['order' => ledgerOrder(7, '<b>&')]);

        expect(ledgerRow($payment)['order'])->toBe('7 · &lt;b&gt;&amp;');

        OrderPage::register(
            static fn(Order $order): string => '/backend/orders/edit:' .
                $order->id .
                '/payments:' .
                $order->id .
                '/?a="b"'
        );

        expect(ledgerRow($payment)['order'])->toBe(
            '<a href="/backend/orders/edit:7/payments:7/?a=&quot;b&quot;">7 · &lt;b&gt;&amp;</a>'
        );

        // An entry filed under no order reads as the empty mark.
        expect(
            ledgerRow(ledgerPayment(['order' => null]))['order']
        )->toBeNull();
    }
);

it('treats an order link that answers nothing as none', function (): void {
    OrderPage::register(static fn(Order $order): string => '');

    expect(OrderPage::url(ledgerOrder(7)))->toBeNull();
    expect(
        ledgerRow(ledgerPayment(['order' => ledgerOrder(7)]))['order']
    )->toBe('7');

    OrderPage::forget();

    expect(OrderPage::url(ledgerOrder(7)))->toBeNull();
});

it('words the payment row in the request\'s language', function (): void {
    Response::$language = 'nl';

    $payment = ledgerPayment(
        [],
        ledgerEntry(EntryKind::Captured, [
            'created' => ledgerTime('08:38'),
            'amount' => 1250,
            'method' => 'pointofsale',
            'card_label' => 'Maestro',
        ]),
        ledgerEntry(EntryKind::StatusReported, [
            'created' => ledgerTime('08:38'),
            'status' => 'canceled',
        ]),
        ledgerEntry(EntryKind::AttemptAbandoned, [
            'created' => ledgerTime('08:39'),
        ])
    );

    expect(ledgerRow($payment))->toMatchArray([
        'method' => 'Betaalterminal (Maestro)',
        'method__note' =>
            '08:37 gestart → 08:38 ontvangen € 12,50' .
            ' → 08:38 mollie: betaling geannuleerd → 08:39 stopgezet',
        'status' => 'Geannuleerd',
    ]);

    $manager = new LedgerManager();
    expect($manager->title)->toBe('Betalingsjournaal');
    expect($manager->intro)->toBe(
        'Elke betaling, de nieuwste eerst, zoals de winkel ze vastlegde.'
    );
});
