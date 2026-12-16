<?php

declare(strict_types=1);

namespace Tnt\Ecommerce\Admin\Prototype;

use dry\admin\component\DateView;
use dry\admin\component\StringView;
use dry\admin\Module;
use dry\db\Connection;
use dry\orm\component\Pagination;
use dry\orm\component\Search;
use dry\orm\Index;
use dry\orm\Manager;
use dry\orm\paginate\Paginator;
use dry\orm\search\LikeSearcher;
use dry\orm\sort\StaticSorter;
use Tnt\Ecommerce\Admin\LedgerManager;
use Tnt\Ecommerce\Model\PaymentEntry;
use Tnt\Ecommerce\Money;

/**
 * PROTOTYPE — C: a statement per order, like a bank statement: in, out and
 * what the order still owes after each line. Attempts that came to nothing
 * stay as grey lines; the rest of the noise is gone.
 */
final class LedgerVariantC extends Manager
{
    public function __construct(bool $oneOrder = false)
    {
        parent::__construct(PaymentEntry::class, [
            'id' => 'ledger-c',
            'title' => 'Ledger (C)',
            'singular' => 'line',
            'plural' => 'lines',
            'icon' => Module::ICON_RECEIPT,
            'where' => [
                "`ecommerce_payment_entry`.`order` IS NOT NULL AND (`ecommerce_payment_entry`.`kind` IN ('" .
                    implode("','", LedgerPrototype::MONEY_KINDS) .
                    "') OR (`ecommerce_payment_entry`.`kind` = 'status_reported' AND `ecommerce_payment_entry`.`status` IN ('failed','canceled','expired')))",
            ],
        ]);

        $money = static fn(PaymentEntry $e): bool => in_array($e->kind, LedgerPrototype::MONEY_KINDS, true);

        $components = [
            DateView::create('created', ['header' => 'Date', 'format' => 'd/m/Y H:i']),
            StringView::create('kind', [
                'header' => 'Description',
                'value' => static fn(PaymentEntry $e): string => $money($e)
                    ? ($e->kind === 'captured' ? 'Payment' : ucfirst(str_replace('_', ' ', $e->kind))) . ' · ' . (LedgerManager::method($e) ?? $e->provider)
                    : 'Attempt ' . $e->status . ' · ' . LedgerPrototype::method($e),
            ])
                ->set_style(static fn(PaymentEntry $e): string => $money($e) ? '' : StringView::STYLE_MUTED)
                ->set_external_link(static fn(PaymentEntry $e): ?string => LedgerPrototype::dashboard($e)),
            StringView::create('amount', [
                'header' => 'In',
                'value' => static fn(PaymentEntry $e): string => $money($e) && LedgerManager::signed($e) > 0 ? Money::format(LedgerManager::signed($e)) : '',
            ]),
            StringView::create('reference', [
                'header' => 'Out',
                'value' => static fn(PaymentEntry $e): string => $money($e) && LedgerManager::signed($e) < 0 ? Money::format(-LedgerManager::signed($e)) : '',
            ]),
            StringView::create('status', [
                'header' => 'Still owed after',
                'value' => static fn(PaymentEntry $e): string => $money($e) ? Money::format(self::owedAfter($e)) : '',
            ])->set_style(StringView::STYLE_TITLE_SMALL),
        ];
        if (!$oneOrder) {
            $components[] = StringView::create('order', [
                'header' => '',
                'value' => static fn(PaymentEntry $e): string => LedgerPrototype::orderLink($e->order, 'open order →'),
            ])->set_html();
        }
        $components[] = LedgerPrototype::barColumn('ledger-c');

        $this->index = new Index($components);
        $this->index->group_by = new OrderGrouping();
        $this->index->set_sorter(new StaticSorter('id', StaticSorter::ASC));

        if (!$oneOrder) {
            $this->header[] = new Search();
            $this->footer[] = new Pagination();
            $this->index
                ->set_searcher(new LikeSearcher(['payment_id', 'reference', 'order', ['order', 'order_id']]))
                ->set_paginator(new Paginator(40));
        }
    }

    /** The order's total less the money kept up to and including this line. */
    private static function owedAfter(PaymentEntry $e): int
    {
        $order = $e->order;
        if ($order === null) {
            return 0;
        }
        $kept = (int) Connection::get()->query_field(
            "SELECT COALESCE(SUM(CASE WHEN `kind` IN ('refunded','chargeback') THEN -`amount` ELSE `amount` END), 0) FROM `ecommerce_payment_entry` WHERE `order` = ? AND `id` <= ? AND `kind` IN ('" .
                implode("','", LedgerPrototype::MONEY_KINDS) . "')",
            $order->id,
            $e->id,
        );

        return $order->getTotal() - $kept;
    }
}
