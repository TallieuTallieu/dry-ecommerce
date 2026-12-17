<?php

declare(strict_types=1);

namespace Tnt\Ecommerce\Admin;

use dry\admin\component\DateEdit;
use dry\admin\component\DateView;
use dry\admin\component\Group;
use dry\admin\component\StringEdit;
use dry\admin\component\StringView;
use dry\admin\component\Summary;
use dry\admin\Module;
use dry\orm\action\Edit;
use dry\orm\component\InlineManager;
use dry\orm\component\Pagination;
use dry\orm\component\Search;
use dry\orm\IndexRow;
use dry\orm\Manager;
use dry\orm\paginate\Paginator;
use dry\orm\search\LikeSearcher;
use dry\orm\sort\StaticSorter;
use Tnt\Ecommerce\Model\Order;
use Tnt\Ecommerce\Model\PaymentEntry;
use Tnt\Ecommerce\Money;
use Tnt\Ecommerce\Order\OrderState;
use Tnt\Ecommerce\I18n\Translations;
use Tnt\Ecommerce\Payment\EntryKind;
use Tnt\Ecommerce\Payment\PaymentDashboard;
use Tnt\Ecommerce\Payment\PaymentStatus;

/**
 * The payment ledger, a payment at a time. Read-only: the ledger is
 * append-only and {@see \Tnt\Ecommerce\Payment\PaymentLedger} is its one
 * writer, so there is no create, edit or delete here. On an order's page,
 * {@see onOrder()} drops what one order makes redundant. See
 * docs/admin.md#the-ledger.
 */
class LedgerManager extends Manager
{
    /**
     * Shown only in the stand-alone module: inlined on an order, every row
     * would name the same one.
     */
    private StringView $orderColumn;

    public function __construct()
    {
        parent::__construct(PaymentEntry::class, [
            'id' => 'ledger',
            'title' => 'Ledger',
            'singular' => 'ledger entry',
            'plural' => 'ledger entries',
            'icon' => Module::ICON_RECEIPT,
            'intro' =>
                'Every payment ledger entry, a payment at a time, newest payment first. Read-only: the ledger is written by the shop, never by hand.',
        ]);

        // Readonly: view-only popup, and dry's save API refuses a write.
        $this->actions[] = $view = new Edit(
            [
                DateEdit::create('created')
                    ->set_label('Created')
                    ->set_unix_timestamp(true),
                StringEdit::create('order')->set_label('Order id'),
                StringEdit::create('provider')->set_label('Provider'),
                StringEdit::create('payment_id')->set_label('Payment id'),
                StringEdit::create('kind')->set_label('Kind'),
                StringEdit::create('status')->set_label('Status'),
                StringEdit::create('amount')->set_label('Amount (cents)'),
                StringEdit::create('reference')->set_label('Reference'),
                StringEdit::create('method')->set_label('Method'),
                StringEdit::create('card_label')->set_label('Card'),
            ],
            [
                'popup' => true,
                'readonly' => true,
            ]
        );

        $this->header[] = new Search();
        $this->footer[] = new Pagination();

        $this->orderColumn = StringView::create('order', [
            'header' => 'Order',
            'value' => self::order(...),
        ]);

        $this->index = new LedgerIndex([]);
        $this->index
            ->add_component(
                DateView::create('created', [
                    'header' => 'Created',
                    'format' => 'd/m/Y H:i:s',
                ])
            )
            ->add_component($this->orderColumn)
            ->add_component(
                StringView::create('kind', [
                    'header' => 'Entry',
                    'value' => self::entry(...),
                ])
                    ->set_note(
                        static fn(mixed $entry): ?string => $entry instanceof
                        PaymentEntry
                            ? self::reference($entry)
                            : null
                    )
                    ->set_external_link(self::dashboard(...))
            )
            ->add_component($view->create_link())
            ->set_row_action($view->create_link(''))
            ->set_field_to_row_class([
                LedgerIndex::QUIET,
                IndexRow::STYLE_DISABLED,
                null,
            ]);
        $this->index->group_by = new PaymentGrouping();
        $this->index
            ->set_searcher(
                new LikeSearcher([
                    'payment_id',
                    'reference',
                    'order',
                    ['order', 'order_id'],
                ])
            )
            // Within a payment, oldest first: its entries read as what
            // happened to it, the attempt on top.
            ->set_sorter(new StaticSorter('id', StaticSorter::ASC))
            ->set_paginator(new Paginator(25));
    }

    /**
     * An order's money at a glance, for the shop's own Payments page above
     * the inlined ledger: the total, the money paid, credited and refunded,
     * the balance they leave, and under it the payment position. The order
     * manager is the shop's, so the shop places it. See
     * docs/admin.md#the-payment-summary.
     *
     * @return Group
     */
    public static function summary(): Group
    {
        return Group::create([
            Summary::create()
                ->add_row(
                    'Total',
                    'total',
                    self::ofOrder(
                        static fn(Order $order): string => Money::format(
                            $order->getTotal()
                        )
                    )
                )
                ->add_row(
                    'Paid',
                    'ledger_paid',
                    self::ofOrder(
                        static fn(Order $order): string => Money::format(
                            $order->getPaid()
                        )
                    )
                )
                ->add_row(
                    'Credited',
                    'ledger_credited',
                    self::ofOrder(
                        static fn(Order $order): string => Money::format(
                            $order->getCredited()
                        )
                    )
                )
                ->add_row(
                    'Refunded',
                    'ledger_returned',
                    self::ofOrder(
                        static fn(Order $order): string => Money::format(
                            $order->getReturned()
                        )
                    )
                )
                ->set_total(
                    'Balance',
                    'balance',
                    self::ofOrder(
                        static fn(Order $order): string => self::balance(
                            $order->getBalance(),
                            $order->getPaymentStatus(),
                            $order->getState()
                        )
                    )
                )
                ->set_total_note(
                    'Position',
                    'payment_position',
                    self::ofOrder(
                        static fn(Order $order): string => $order
                            ->getPaymentPosition()
                            ->label()
                    )
                ),
        ])
            ->set_title('Balance')
            ->set_description(
                'The total less the money kept: paid, less what was refunded or credited. Above zero it is still to come in, below zero the shop gives it back. A canceled order owes nothing, so all the money it kept is to give back.'
            );
    }

    /**
     * A summary line's text for the row dry hands it, which is an order on
     * an order's page; anything else reads as the empty mark.
     *
     * @param callable(Order): string $text
     * @return callable(mixed): (string|null)
     */
    private static function ofOrder(callable $text): callable
    {
        return static fn(
            mixed $row
        ): ?string => $row instanceof Order ? $text($row) : null;
    }

    /**
     * A balance in words while it means money to come in or give back: a
     * pending order's whole total, a paid order's difference, a canceled
     * order's money kept. "To come in € 20,00", "To give back € 20,00", or
     * "€ 0,00" when settled. Any other status gets the bare figure: a refund
     * on an unchanged total raises the balance, so a refunded order would
     * read as owing its whole total. A canceled order owes no total, so its
     * balance is worded whatever the status. Not "Balance due": that is a
     * paid order's payment position.
     *
     * @param int $cents
     * @param PaymentStatus $status
     * @param OrderState $state
     * @return string
     */
    public static function balance(
        int $cents,
        PaymentStatus $status,
        OrderState $state
    ): string {
        $worded =
            $state === OrderState::Canceled ||
            in_array(
                $status,
                [PaymentStatus::Pending, PaymentStatus::Paid],
                true
            );

        if ($cents === 0 || !$worded) {
            return Money::format($cents);
        }

        return $cents > 0
            ? 'To come in ' . Money::format($cents)
            : 'To give back ' . Money::format(-$cents);
    }

    /**
     * The Ledger for one order's own page: its entries only, without the
     * Order column, search box and pages a whole ledger needs. Inlining
     * `new LedgerManager()` by hand keeps the stand-alone module's look.
     * See docs/admin.md#the-ledger.
     *
     * ```php
     * LedgerManager::onOrder()->set_title('Payments');
     * ```
     *
     * @return InlineManager
     */
    public static function onOrder(): InlineManager
    {
        $ledger = new self();
        $ledger->fitToOneOrder();

        return InlineManager::create($ledger)->set_foreign_key('order');
    }

    /**
     * One order's entries: no Order column, and none of the search box and
     * pages a whole ledger needs — an order's entries fit on one screen.
     *
     * @return void
     */
    private function fitToOneOrder(): void
    {
        $this->index->set_components(
            array_values(
                array_filter(
                    $this->index->components,
                    fn($component): bool => $component !== $this->orderColumn
                )
            )
        );
        $this->index->paginator = null;
        $this->header = [];
        $this->footer = [];
    }

    /**
     * What an entry records, as a sentence: "Received € 211,99 · Bancontact",
     * "Refunded −€ 20,00", "Mollie reported: Paid". Every word reads through
     * {@see Translations}: the kind's, with the provider in a reported
     * status's, the status's and the method's.
     *
     * @param PaymentEntry $entry
     * @return string
     */
    public static function entry(PaymentEntry $entry): string
    {
        $kind = EntryKind::tryFrom($entry->kind);

        if ($kind === null) {
            return self::kind($entry->kind);
        }

        if ($kind === EntryKind::StatusReported) {
            $status = (string) $entry->status;
            $reported = self::kind($kind->value, self::provider($entry));

            return $status === ''
                ? $reported
                : $reported .
                        ': ' .
                        Translations::word(
                            'ecommerce_payment_status_' . $status,
                            $status
                        );
        }

        if (!$kind->movesMoney()) {
            return self::kind($kind->value);
        }

        $sentence =
            self::kind($kind->value) .
            ' ' .
            Money::format(self::signed($entry));

        $method = self::method($entry);

        return $method === null ? $sentence : $sentence . ' · ' . $method;
    }

    /**
     * Cents in euros, for a person: `-123456` -> "−€ 1.234,56".
     *
     * @deprecated Use {@see Money::format()}.
     *
     * @param int $cents
     * @return string
     */
    public static function euros(int $cents): string
    {
        return Money::format($cents);
    }

    /**
     * The entry's amount as the shop sees it: negative where the money went
     * back to the customer.
     *
     * @param PaymentEntry $entry
     * @return int
     */
    public static function signed(PaymentEntry $entry): int
    {
        return match (EntryKind::tryFrom($entry->kind)) {
            EntryKind::Refunded, EntryKind::Chargeback => -$entry->getAmount(),
            default => $entry->getAmount(),
        };
    }

    /**
     * The provider's own id for a movement, when it says something the
     * payment id does not; else null.
     *
     * @param PaymentEntry $entry
     * @return string|null
     */
    public static function reference(PaymentEntry $entry): ?string
    {
        $reference = $entry->reference;

        return $reference === null ||
            $reference === '' ||
            $reference === $entry->payment_id
            ? null
            : $reference;
    }

    /**
     * The provider's dashboard page for the payment, on the first entry
     * under its id — an attempt's start, or an unknown id's one entry — so
     * a payment carries the link once.
     *
     * @param PaymentEntry $entry
     * @return string|null
     */
    public static function dashboard(PaymentEntry $entry): ?string
    {
        return match (EntryKind::tryFrom($entry->kind)) {
            EntryKind::AttemptStarted,
            EntryKind::UnknownPayment
                => PaymentDashboard::url($entry->provider, $entry->payment_id),
            default => null,
        };
    }

    /**
     * Whether the entry is one around the money rather than of it, and so
     * muted: an attempt's start, or a status the provider reported.
     *
     * @param PaymentEntry $entry
     * @return bool
     */
    public static function quiet(PaymentEntry $entry): bool
    {
        return match (EntryKind::tryFrom($entry->kind)) {
            EntryKind::AttemptStarted, EntryKind::StatusReported => true,
            default => false,
        };
    }

    /**
     * A payment's heading: its provider and id.
     *
     * @param PaymentEntry $entry
     * @return string
     */
    public static function payment(PaymentEntry $entry): string
    {
        return self::provider($entry) . ' · ' . $entry->payment_id;
    }

    /**
     * The order's row id, and its public reference once it has one; null for
     * an entry filed under none.
     *
     * @param PaymentEntry $entry
     * @return string|null
     */
    public static function order(PaymentEntry $entry): ?string
    {
        $order = $entry->order;

        if ($order === null) {
            return null;
        }

        $reference = $order->order_id;

        return $reference === null || $reference === ''
            ? (string) $order->id
            : $order->id . ' · ' . $reference;
    }

    /**
     * How a capture was paid — the method's word, with the card's brand when
     * there is one — or null on an entry that carries neither. The brand
     * fills the method's `_card` word ("Terminal (Mastercard)"), or follows
     * the method's word after a middle dot when it has none.
     *
     * @param PaymentEntry $entry
     * @return string|null
     */
    public static function method(PaymentEntry $entry): ?string
    {
        $method = $entry->getMethod();
        $card = $entry->getCardLabel();

        if ($method === null) {
            return $card;
        }

        $key = 'ecommerce_payment_method_' . $method;
        $word = Translations::word($key, $method);

        if ($card === null) {
            return $word;
        }

        return Translations::word(
            $key . '_card',
            $word . ' · ' . $card,
            null,
            $card
        );
    }

    /**
     * @param PaymentEntry $entry
     * @return string
     */
    private static function provider(PaymentEntry $entry): string
    {
        return Translations::word(
            'ecommerce_provider_' . $entry->provider,
            $entry->provider
        );
    }

    /**
     * An entry kind's word; a reported status's takes the provider.
     *
     * @param string $kind
     * @param string ...$values
     * @return string
     */
    private static function kind(string $kind, string ...$values): string
    {
        return Translations::word(
            'ecommerce_entry_kind_' . $kind,
            $kind,
            null,
            ...$values
        );
    }
}
