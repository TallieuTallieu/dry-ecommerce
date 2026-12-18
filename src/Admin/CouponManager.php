<?php

declare(strict_types=1);

namespace Tnt\Ecommerce\Admin;

use DateTimeImmutable;
use dry\admin\component\Conditional;
use dry\admin\component\DateEdit;
use dry\admin\component\EntryGrid;
use dry\admin\component\EnumEdit;
use dry\admin\component\EnumSwitcher;
use dry\admin\component\EnumView;
use dry\admin\component\IntegerEdit;
use dry\admin\component\Stack;
use dry\admin\component\StringEdit;
use dry\admin\component\StringView;
use dry\admin\component\TextEntry;
use dry\admin\Module;
use dry\expr\Expr;
use dry\orm\action\Create;
use dry\orm\action\Edit;
use dry\orm\action\SubPage;
use dry\orm\component\InlineManager;
use dry\orm\component\Pagination;
use dry\orm\component\Search;
use dry\orm\Index;
use dry\orm\Manager;
use dry\orm\paginate\Paginator;
use dry\orm\sort\StaticSorter;
use Tnt\Ecommerce\Clock\Clock;
use Tnt\Ecommerce\Discount\CouponType;
use Tnt\Ecommerce\I18n\Translations;
use Tnt\Ecommerce\Model\Coupon;
use Tnt\Ecommerce\Money;

/**
 * The package's coupons: create one with a generated code, edit its dates,
 * limits and note, read its balance, uses and redemptions, and a voucher's
 * history. Nothing registers it — a project adds `new CouponManager()` to a
 * portal of its own. No delete: a coupon an order was placed with stays, and
 * a voucher's ledger entries hold on to it. See docs/admin.md#coupons.
 */
class CouponManager extends Manager
{
    public function __construct()
    {
        parent::__construct(Coupon::class, [
            'id' => 'coupons',
            'title' => 'Coupons',
            'singular' => 'coupon',
            'plural' => 'coupons',
            'icon' => Module::ICON_CURRENCY,
            'intro' =>
                'A percentage off the products, or a fixed amount off the products and delivery until it is spent. Leave the code empty to have one generated.',
        ]);

        $isPercentage = Expr::eq(
            Expr::field('type'),
            Expr::lit(CouponType::Percentage->value)
        );
        $isFixed = Expr::eq(
            Expr::field('type'),
            Expr::lit(CouponType::Fixed->value)
        );
        $isVoucher = Expr::eq(
            Expr::field('type'),
            Expr::lit(CouponType::Voucher->value)
        );

        // dry's Create loads no row, so a Conditional on `type` never picks a
        // branch here, and an EnumDisplay waits for the select to change.
        // EnumSwitcher owns the field and shows its first tab's fields from
        // the start — so everything that depends on the type lives in it.
        $this->actions[] = $create = new Create(
            [
                EnumSwitcher::create('type')
                    ->set_label('Type')
                    ->tabs()
                    ->add_option(CouponType::Percentage->value, 'Percentage', [
                        Stack::horizontal([
                            StringEdit::create('percent')
                                ->set_label('Percentage')
                                ->set_tooltip(
                                    '7,5 for 7.5% — at most two decimals.'
                                )
                                ->set_required(),
                            self::maxUses()->set_default_value(1),
                        ]),
                    ])
                    // No use limit: the balance is the limit. Coupon::fixed()
                    // leaves max_uses empty — unlimited.
                    ->add_option(CouponType::Fixed->value, 'Fixed amount', [
                        StringEdit::create('amount')
                            ->set_label('Amount (€)')
                            ->set_required(),
                    ])
                    // Coupon::voucher() too leaves max_uses empty.
                    ->add_option(
                        CouponType::Voucher->value,
                        self::voucherWord(),
                        [
                            StringEdit::create('amount')
                                ->set_label('Amount (€)')
                                ->set_description(
                                    Translations::word(
                                        'ecommerce_coupon_voucher_description',
                                        ''
                                    )
                                )
                                ->set_required(),
                        ]
                    ),
                StringEdit::create('code')
                    ->set_label('Code')
                    ->set_description('Empty: one is generated.'),
                ...self::limits(),
                self::note(),
            ],
            ['popup' => true]
        );

        $this->actions[] = $edit = new Edit(
            [
                EnumEdit::create('type', self::types())
                    ->set_label('Type')
                    ->set_disabled(),
                Conditional::create()
                    ->add($isPercentage, [
                        StringEdit::create('percent')
                            ->set_label('Percentage')
                            ->set_required(),
                    ])
                    ->add(Expr::or_($isFixed, $isVoucher), [
                        // The balance is what is left of this; changing it
                        // here would not change the balance.
                        StringEdit::create('amount')
                            ->set_label('Amount (€)')
                            ->set_disabled(),
                        StringEdit::create('balance_amount')
                            ->set_label('Balance (€)')
                            ->set_disabled(),
                    ]),
                // Read-only, used or not: a customer may hold the code from
                // the moment it is made. A mistyped one is a new coupon.
                EntryGrid::create([
                    TextEntry::create('code')
                        ->set_label('Code')
                        ->set_copyable(),
                ])->set_columns(1),
                ...self::limits(),
                Conditional::create()->add($isPercentage, [self::maxUses()]),
                IntegerEdit::create('uses')->set_label('Uses')->set_disabled(),
                self::note(),
            ],
            ['nav_label' => 'General']
        );

        $this->add_subpage(
            (new SubPage('redemptions', 'Redemptions', [
                InlineManager::create(new CouponRedemptionManager())
                    ->set_foreign_key('coupon')
                    ->set_title('Redemptions'),
            ]))
                ->set_save_button(false)
                // A voucher pays rather than takes off: its History holds
                // what it moved.
                ->set_visible_when(Expr::or_($isPercentage, $isFixed))
        );

        $history = VoucherHistoryManager::word('title');

        $this->add_subpage(
            (new SubPage('history', $history, [
                InlineManager::create(new VoucherHistoryManager())
                    ->set_foreign_key('coupon')
                    ->set_title($history)
                    ->set_description(VoucherHistoryManager::word('intro')),
            ]))
                ->set_save_button(false)
                ->set_visible_when($isVoucher)
        );

        $this->header[] = $create->create_link('Add coupon');
        $this->header[] = new Search();
        $this->footer[] = new Pagination();

        $this->index = Index::create()
            ->add_component(
                StringView::create('code', ['header' => 'Code'])->set_copyable()
            )
            ->add_component(EnumView::create('type', self::types()))
            ->add_component(
                StringView::create('value', [
                    'header' => 'Value',
                    'value' => self::value(...),
                ])
            )
            ->add_component(
                StringView::create('balance', [
                    'header' => 'Balance',
                    'value' => self::balance(...),
                ])
            )
            ->add_component(
                StringView::create('uses', [
                    'header' => 'Uses',
                    'value' => self::uses(...),
                ])
            )
            ->add_component(
                StringView::create('ends', [
                    'header' => 'Valid',
                    'value' => self::validity(...),
                ])
            )
            ->add_component(StringView::create('note', ['header' => 'Note']))
            ->add_component($edit->create_link())
            ->set_row_action($edit->create_link(''))
            ->set_searcher(new CouponSearcher())
            ->set_sorter(new StaticSorter('created', StaticSorter::DESC))
            ->set_paginator(new Paginator(25));
    }

    /**
     * `7.5%`, or `12.50` for a fixed coupon.
     *
     * @param Coupon $coupon
     * @return string
     */
    public static function value(Coupon $coupon): string
    {
        return $coupon->type === CouponType::Percentage->value
            ? $coupon->getPercentageLabel() . '%'
            : Money::toDecimal($coupon->getValue());
    }

    /**
     * What is left on a fixed coupon or a voucher; nothing for a percentage.
     *
     * @param Coupon $coupon
     * @return string
     */
    public static function balance(Coupon $coupon): string
    {
        return $coupon->type === CouponType::Fixed->value ||
            $coupon->isVoucher()
            ? Money::toDecimal($coupon->getBalance())
            : '';
    }

    /**
     * `1 / 1`, or the count alone when uses are unlimited.
     *
     * @param Coupon $coupon
     * @return string
     */
    public static function uses(Coupon $coupon): string
    {
        $max = $coupon->getMaxUses();

        return $coupon->getUses() . ($max === null ? '' : ' / ' . $max);
    }

    /**
     * The days the coupon applies on, in the shop's timezone, or `always`.
     *
     * @param Coupon $coupon
     * @return string
     */
    public static function validity(Coupon $coupon): string
    {
        $starts = $coupon->getStarts();
        $ends = $coupon->getEnds();

        if ($starts === null && $ends === null) {
            return 'always';
        }

        if ($ends === null) {
            return 'from ' . self::day((int) $starts);
        }

        if ($starts === null) {
            return 'until ' . self::day($ends);
        }

        return self::day($starts) . ' – ' . self::day($ends);
    }

    /**
     * The day a timestamp falls on in the shop's timezone, as `d/m/Y`.
     *
     * @param int $timestamp
     * @return string
     */
    private static function day(int $timestamp): string
    {
        return (new DateTimeImmutable('@' . $timestamp))
            ->setTimezone(Clock::timezone())
            ->format('d/m/Y');
    }

    /**
     * EnumEdit's and EnumView's `[value, label]` pairs.
     *
     * @return list<array{string, string}>
     */
    private static function types(): array
    {
        return [
            [CouponType::Percentage->value, 'Percentage'],
            [CouponType::Fixed->value, 'Fixed amount'],
            [CouponType::Voucher->value, self::voucherWord()],
        ];
    }

    /**
     * The voucher type's word, in the request's language.
     *
     * @return string
     */
    private static function voucherWord(): string
    {
        return Translations::word(
            'ecommerce_coupon_type_voucher',
            CouponType::Voucher->value
        );
    }

    /**
     * The dates and the minimum, the same on create and edit. A coupon may
     * have no dates: nullable, so one without opens empty, not 01/01/1970.
     *
     * @return list<\dry\admin\component\Component>
     */
    private static function limits(): array
    {
        return [
            Stack::horizontal([
                DateEdit::create('starts')
                    ->set_label('Valid from')
                    ->set_unix_timestamp(true)
                    ->set_nullable(),
                DateEdit::create('ends')
                    ->set_label('Valid until (inclusive)')
                    ->set_unix_timestamp(true)
                    ->set_nullable(),
            ]),
            StringEdit::create('minimum_amount')
                ->set_label('Minimum order (€)')
                ->set_tooltip(
                    'Held against the products that take a discount, before delivery. Empty: no minimum.'
                ),
        ];
    }

    /**
     * @return IntegerEdit
     */
    private static function maxUses(): IntegerEdit
    {
        return IntegerEdit::create('max_uses')
            ->set_label('Maximum uses')
            ->set_min_value(0)
            ->set_description('Empty or 0: unlimited.');
    }

    /**
     * @return StringEdit
     */
    private static function note(): StringEdit
    {
        return StringEdit::create('note')->set_label('Note')->set_multiline();
    }
}
