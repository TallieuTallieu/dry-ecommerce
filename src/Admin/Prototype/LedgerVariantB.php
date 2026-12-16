<?php

declare(strict_types=1);

namespace Tnt\Ecommerce\Admin\Prototype;

use dry\admin\component\DateView;
use dry\admin\component\StringView;
use dry\admin\Module;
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
 * PROTOTYPE — B: day book. Only entries that move money, a day at a time,
 * the day's total per method in its heading: for reconciling the till.
 */
final class LedgerVariantB extends Manager
{
    public function __construct(bool $oneOrder = false)
    {
        parent::__construct(PaymentEntry::class, [
            'id' => 'ledger-b',
            'title' => 'Ledger (B)',
            'singular' => 'movement',
            'plural' => 'movements',
            'icon' => Module::ICON_RECEIPT,
            'where' => [
                "`ecommerce_payment_entry`.`kind` IN ('" . implode("','", LedgerPrototype::MONEY_KINDS) . "')",
            ],
        ]);

        $components = [
            DateView::create('created', ['header' => 'Time', 'format' => 'H:i']),
        ];
        if (!$oneOrder) {
            $components[] = StringView::create('order', [
                'header' => 'Order',
                'value' => static fn(PaymentEntry $e): string => LedgerPrototype::orderLink($e->order),
            ])->set_html();
        }
        $components[] = StringView::create('kind', [
            'header' => 'Movement',
            'value' => static fn(PaymentEntry $e): string => match ($e->kind) {
                'captured' => 'In',
                'refunded' => 'Refund',
                'chargeback' => 'Chargeback',
                default => str_replace('_', ' ', $e->kind),
            },
        ])->set_style(static fn(PaymentEntry $e): string => LedgerManager::signed($e) < 0 ? StringView::STYLE_LABEL_ERROR : StringView::STYLE_LABEL_SUCCESS);
        $components[] = StringView::create('amount', [
            'header' => 'Amount',
            'value' => static fn(PaymentEntry $e): string => Money::format(LedgerManager::signed($e)),
        ])->set_style(StringView::STYLE_TITLE_SMALL);
        $components[] = StringView::create('method', [
            'header' => 'Method',
            'value' => static fn(PaymentEntry $e): string => LedgerManager::method($e) ?? $e->provider,
        ]);
        $components[] = StringView::create('payment_id', [
            'header' => 'Payment',
            'value' => static fn(PaymentEntry $e): string => $e->provider . ' · ' . $e->payment_id,
        ])
            ->set_style(StringView::STYLE_MUTED)
            ->set_external_link(static fn(PaymentEntry $e): ?string => LedgerPrototype::dashboard($e));
        $components[] = LedgerPrototype::barColumn('ledger-b');

        $this->index = new Index($components);
        $this->index->group_by = new DayGrouping();
        $this->index->set_sorter(new StaticSorter('id', StaticSorter::DESC));

        if (!$oneOrder) {
            $this->header[] = new Search();
            $this->footer[] = new Pagination();
            $this->index
                ->set_searcher(new LikeSearcher(['payment_id', 'reference', 'method', 'order', ['order', 'order_id']]))
                ->set_paginator(new Paginator(50));
        }
    }
}
