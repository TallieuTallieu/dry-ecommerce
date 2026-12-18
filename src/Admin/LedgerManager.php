<?php

declare(strict_types=1);

namespace Tnt\Ecommerce\Admin;

use dry\admin\component\DateView;
use dry\admin\component\Group;
use dry\admin\component\StringView;
use dry\admin\component\Summary;
use dry\admin\Module;
use dry\orm\component\InlineManager;
use dry\orm\component\Pagination;
use dry\orm\component\Search;
use dry\orm\Index;
use dry\orm\Manager;
use dry\orm\paginate\Paginator;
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
 * The payment ledger, a row per payment, newest first: how it was paid and
 * what happened to it, its outcome and the money it brought in. Read-only:
 * the ledger is append-only and {@see \Tnt\Ecommerce\Payment\PaymentLedger}
 * is its one writer, so there is no create, edit or delete here. On an
 * order's page, {@see onOrder()} drops what one order makes redundant. See
 * docs/admin.md#the-ledger.
 */
class LedgerManager extends Manager
{
    /**
     * What an empty cell reads: no method, no money.
     */
    private const NONE = '—';

    /**
     * Shown only in the stand-alone module: inlined on an order, every row
     * would name the same one.
     */
    private StringView $orderColumn;

    public function __construct()
    {
        parent::__construct(LedgerPayment::class, [
            'id' => 'ledger',
            'title' => self::word('title'),
            'singular' => self::word('singular'),
            'plural' => self::word('plural'),
            'icon' => Module::ICON_RECEIPT,
            'intro' => self::word('intro'),
            'where' => [LedgerPayment::FIRST_ENTRY],
        ]);

        $this->header[] = new Search();
        $this->footer[] = new Pagination();

        $this->orderColumn = StringView::create('order', [
            'header' => self::word('column_order'),
            'value' => self::ofPayment(self::orderCell(...)),
        ])->set_html();

        $this->index = new Index([
            DateView::create('created', [
                'header' => self::word('column_started'),
                'format' => 'd/m/Y H:i',
            ]),
            $this->orderColumn,
            StringView::create('method', [
                'header' => self::word('column_payment'),
                'value' => self::ofPayment(self::paidWith(...)),
            ])
                ->set_note(self::ofPayment(self::timeline(...)))
                ->set_external_link(
                    self::ofPayment(
                        static fn(
                            LedgerPayment $payment
                        ): ?string => PaymentDashboard::url(
                            $payment->provider,
                            $payment->payment_id
                        )
                    )
                ),
            StringView::create('status', [
                'header' => self::word('column_outcome'),
                'value' => self::ofPayment(
                    static fn(
                        LedgerPayment $payment
                    ): string => self::outcomeWord(self::outcome($payment))
                ),
            ])->set_style(
                static fn(mixed $row): string => $row instanceof LedgerPayment
                    ? self::outcomeStyle(self::outcome($row))
                    : StringView::STYLE_LABEL_DEFAULT
            ),
            StringView::create('amount', [
                'header' => self::word('column_received'),
                'value' => self::ofPayment(
                    static fn(
                        LedgerPayment $payment
                    ): string => $payment->received() === 0
                        ? self::NONE
                        : Money::format($payment->received())
                ),
            ]),
            StringView::create('provider', [
                'header' => self::word('column_provider'),
                'value' => self::ofPayment(self::provider(...)),
            ])->set_note(
                self::ofPayment(
                    static fn(
                        LedgerPayment $payment
                    ): string => $payment->payment_id
                )
            ),
        ]);
        $this->index
            ->set_searcher(new PaymentSearcher())
            ->set_sorter(new StaticSorter('id', StaticSorter::DESC))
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
     * The Ledger for one order's own page: its payments only, without the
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
     * One order's payments: no Order column, and none of the search box and
     * pages a whole ledger needs — an order's payments fit on one screen.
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
     * @deprecated No longer used by the ledger screen; removed in the next major.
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
     * back to the customer, or a capture was undone.
     *
     * @param PaymentEntry $entry
     * @return int
     */
    public static function signed(PaymentEntry $entry): int
    {
        return match (EntryKind::tryFrom($entry->kind)) {
            EntryKind::Refunded,
            EntryKind::Chargeback,
            EntryKind::CaptureReversed
                => -$entry->getAmount(),
            default => $entry->getAmount(),
        };
    }

    /**
     * The provider's own id for a movement, when it says something the
     * payment id does not; else null.
     *
     * @deprecated No longer used by the ledger screen; removed in the next major.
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
     * The provider's dashboard page for the payment, for the first entry
     * under its id — an attempt's start, or an unknown id's one entry —
     * else null.
     *
     * @deprecated Use {@see PaymentDashboard::url()}; removed in the next major.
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
     * Whether the entry is one around the money rather than of it: an
     * attempt's start, or a status the provider reported.
     *
     * @deprecated No longer used by the ledger screen; removed in the next major.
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
     * A payment's provider and id: "Mollie · tr_1".
     *
     * @deprecated No longer used by the ledger screen; removed in the next major.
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
     * A cell's text for the row dry hands it, which is a payment on the
     * ledger's screens; anything else reads as the empty mark.
     *
     * @template T
     * @param callable(LedgerPayment): T $cell
     * @return callable(mixed): (T|null)
     */
    private static function ofPayment(callable $cell): callable
    {
        return static fn(
            mixed $row
        ): mixed => $row instanceof LedgerPayment ? $cell($row) : null;
    }

    /**
     * The order as {@see order()} names it, escaped, and a link to the
     * shop's order page once {@see OrderPage} has one.
     *
     * @param LedgerPayment $payment
     * @return string|null Html.
     */
    private static function orderCell(LedgerPayment $payment): ?string
    {
        $order = $payment->order;
        $text = self::order($payment);

        if ($order === null || $text === null) {
            return null;
        }

        $url = OrderPage::url($order);
        $text = htmlspecialchars($text);

        return $url === null
            ? $text
            : '<a href="' . htmlspecialchars($url) . '">' . $text . '</a>';
    }

    /**
     * How the payment was paid, as its capture says ({@see method()}), or
     * the empty mark: a provider names the method only once money comes in.
     *
     * @param LedgerPayment $payment
     * @return string
     */
    private static function paidWith(LedgerPayment $payment): string
    {
        foreach ($payment->entries() as $entry) {
            $method = self::method($entry);

            if ($method !== null) {
                return $method;
            }
        }

        return self::NONE;
    }

    /**
     * What happened to the payment, oldest first: "08:37 started → 08:37
     * received € 174,65 → 08:37 mollie: paid". A step on another day than
     * the start carries its date.
     *
     * @param LedgerPayment $payment
     * @return string
     */
    private static function timeline(LedgerPayment $payment): string
    {
        $day = date('Y-m-d', $payment->created);
        $steps = [];

        foreach ($payment->entries() as $entry) {
            $steps[] =
                date(
                    date('Y-m-d', $entry->created) === $day ? 'H:i' : 'd/m H:i',
                    $entry->created
                ) .
                ' ' .
                self::step($entry);
        }

        return implode(' → ', $steps);
    }

    /**
     * One entry as a step of the timeline: its kind's step word, with the
     * amount when it moves money; a reported status as the provider and
     * the status, lower case.
     *
     * @param PaymentEntry $entry
     * @return string
     */
    private static function step(PaymentEntry $entry): string
    {
        $kind = EntryKind::tryFrom($entry->kind);

        if ($kind === EntryKind::StatusReported) {
            $provider = mb_strtolower(self::provider($entry));
            $status = (string) $entry->status;

            return $status === ''
                ? $provider
                : $provider .
                        ': ' .
                        mb_strtolower(
                            Translations::word(
                                'ecommerce_payment_status_' . $status,
                                $status
                            )
                        );
        }

        $word = Translations::word(
            'ecommerce_ledger_step_' . $entry->kind,
            str_replace('_', ' ', $entry->kind)
        );

        return $kind !== null && $kind->movesMoney()
            ? $word . ' ' . Money::format(self::signed($entry))
            : $word;
    }

    /**
     * Where the payment ended up, a reversed capture read as never
     * captured: `canceled` once the shop abandoned it, or every capture on
     * it was reversed (a voucher's take given back), until money comes in;
     * else the status the provider reported last; with none, `received`
     * once money came in, `credited` for a credit, else `open`.
     *
     * @param LedgerPayment $payment
     * @return string A status's value, `received`, `credited` or `open`.
     */
    private static function outcome(LedgerPayment $payment): string
    {
        $captured = $payment->hasCapture();

        if (
            !$captured &&
            ($payment->has(EntryKind::AttemptAbandoned) ||
                $payment->has(EntryKind::CaptureReversed))
        ) {
            return PaymentStatus::Canceled->value;
        }

        $status = $payment->lastStatus();

        if ($status !== null) {
            return $status->value;
        }

        if ($captured) {
            return 'received';
        }

        return $payment->has(EntryKind::Credited) ? 'credited' : 'open';
    }

    /**
     * An outcome's word: Paid, Waiting, Partly refunded, Received,
     * Credited, Open.
     *
     * @param string $outcome
     * @return string
     */
    private static function outcomeWord(string $outcome): string
    {
        return Translations::word(
            'ecommerce_payment_outcome_' . $outcome,
            $outcome
        );
    }

    /**
     * An outcome's label colour: money in, gone wrong, come to nothing, or
     * given back; neutral while it is still open, and for a credit.
     *
     * @param string $outcome
     * @return string One of StringView's `STYLE_LABEL_*`
     */
    private static function outcomeStyle(string $outcome): string
    {
        return match ($outcome) {
            PaymentStatus::Paid->value,
            'received'
                => StringView::STYLE_LABEL_SUCCESS,
            PaymentStatus::Failed->value => StringView::STYLE_LABEL_ERROR,
            PaymentStatus::Canceled->value,
            PaymentStatus::Expired->value
                => StringView::STYLE_LABEL_DISABLED,
            PaymentStatus::Refunded->value,
            PaymentStatus::PartiallyRefunded->value
                => StringView::STYLE_LABEL_WARNING,
            default => StringView::STYLE_LABEL_DEFAULT,
        };
    }

    /**
     * One of the screen's own words: its title, a column's header.
     *
     * @param string $key After `ecommerce_ledger_`.
     * @return string
     */
    private static function word(string $key): string
    {
        return Translations::word('ecommerce_ledger_' . $key, $key);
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
