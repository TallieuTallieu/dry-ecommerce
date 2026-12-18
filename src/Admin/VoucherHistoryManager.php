<?php

declare(strict_types=1);

namespace Tnt\Ecommerce\Admin;

use dry\admin\component\DateView;
use dry\admin\component\StringView;
use dry\admin\Module;
use dry\orm\Index;
use dry\orm\Manager;
use dry\orm\sort\StaticSorter;
use Tnt\Ecommerce\I18n\Translations;
use Tnt\Ecommerce\Model\PaymentEntry;
use Tnt\Ecommerce\Money;
use Tnt\Ecommerce\Payment\EntryKind;

/**
 * What happened to one voucher's balance, inlined on the voucher's History
 * page by {@see CouponManager}: its ledger entries by their `coupon` column,
 * each take, give-back and credit with its order, newest first. Read-only:
 * {@see \Tnt\Ecommerce\Payment\PaymentLedger} is the one writer. See
 * docs/admin.md#coupons.
 */
class VoucherHistoryManager extends Manager
{
    /**
     * The entries that move a voucher's balance: a take lowers it, the others
     * put it back. Not the `status_reported` a take paying its order whole
     * also files under the coupon.
     */
    public const KINDS = [
        EntryKind::Captured,
        EntryKind::CaptureReversed,
        EntryKind::Credited,
    ];

    public function __construct()
    {
        parent::__construct(PaymentEntry::class, [
            'id' => 'voucher_history',
            'title' => self::word('title'),
            'singular' => self::word('singular'),
            'plural' => self::word('plural'),
            'icon' => Module::ICON_RECEIPT,
            'where' => [
                '`kind` IN (' .
                implode(
                    ', ',
                    array_map(
                        static fn(
                            EntryKind $kind
                        ): string => "'{$kind->value}'",
                        self::KINDS
                    )
                ) .
                ')',
            ],
        ]);

        $this->index = Index::create()
            ->add_component(
                DateView::create('created', [
                    'header' => self::word('column_date'),
                    'format' => 'd/m/Y H:i',
                ])
            )
            ->add_component(
                StringView::create('order', [
                    'header' => self::word('column_order'),
                    'value' => self::order(...),
                ])
            )
            ->add_component(
                StringView::create('kind', [
                    'header' => self::word('column_kind'),
                    'value' => self::kind(...),
                ])
            )
            ->add_component(
                StringView::create('amount', [
                    'header' => self::word('column_amount'),
                    'value' => self::amount(...),
                ])
            )
            ->set_sorter(new StaticSorter('id', StaticSorter::DESC));
    }

    /**
     * The order's row id, and its public reference once it has one.
     *
     * @param PaymentEntry $entry
     * @return string
     */
    public static function order(PaymentEntry $entry): string
    {
        return LedgerManager::order($entry) ?? '';
    }

    /**
     * Taken, Given back, Credited back; a kind nobody words reads as itself.
     *
     * @param PaymentEntry $entry
     * @return string
     */
    public static function kind(PaymentEntry $entry): string
    {
        return Translations::word(
            'ecommerce_voucher_history_kind_' . $entry->kind,
            $entry->kind
        );
    }

    /**
     * What the entry did to the voucher's balance: a take lowers it
     * (`−€ 30,00`), a give-back or a credit puts it back (`+€ 30,00`).
     *
     * @param PaymentEntry $entry
     * @return string
     */
    public static function amount(PaymentEntry $entry): string
    {
        return $entry->kind === EntryKind::Captured->value
            ? Money::format(-$entry->getAmount())
            : '+' . Money::format($entry->getAmount());
    }

    /**
     * One of the page's own words.
     *
     * @param string $key After `ecommerce_voucher_history_`.
     * @return string
     */
    public static function word(string $key): string
    {
        return Translations::word('ecommerce_voucher_history_' . $key, $key);
    }
}
