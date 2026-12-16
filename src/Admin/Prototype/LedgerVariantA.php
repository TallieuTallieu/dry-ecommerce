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
use Tnt\Ecommerce\Model\PaymentEntry;
use Tnt\Ecommerce\Money;

/**
 * PROTOTYPE — A: one line per payment. Each row is a payment (its first
 * entry stands in for it); what happened to it is the grey line beneath.
 */
final class LedgerVariantA extends Manager
{
    public function __construct(bool $oneOrder = false)
    {
        parent::__construct(PaymentEntry::class, [
            'id' => 'ledger-a',
            'title' => 'Ledger (A)',
            'singular' => 'payment',
            'plural' => 'payments',
            'icon' => Module::ICON_RECEIPT,
            'where' => [
                '`ecommerce_payment_entry`.`id` IN (SELECT MIN(`h`.`id`) FROM `ecommerce_payment_entry` AS `h` GROUP BY `h`.`provider`, `h`.`payment_id`)',
            ],
        ]);

        $components = [
            DateView::create('created', ['header' => 'Started', 'format' => 'd/m/Y H:i']),
        ];
        if (!$oneOrder) {
            $components[] = StringView::create('order', [
                'header' => 'Order',
                'value' => static fn(PaymentEntry $e): string => LedgerPrototype::orderLink($e->order),
            ])->set_html();
        }
        $components[] = StringView::create('method', [
            'header' => 'Payment',
            'value' => static fn(PaymentEntry $e): string => LedgerPrototype::method($e),
        ])
            ->set_note(static fn(PaymentEntry $e): string => LedgerPrototype::timeline($e), StringView::STYLE_MUTED)
            ->set_external_link(static fn(PaymentEntry $e): ?string => LedgerPrototype::dashboard($e));
        $components[] = StringView::create('status', [
            'header' => 'Outcome',
            'value' => static fn(PaymentEntry $e): string => LedgerPrototype::outcome($e),
        ])->set_style(static fn(PaymentEntry $e): string => LedgerPrototype::outcomeStyle($e));
        $components[] = StringView::create('amount', [
            'header' => 'Received',
            'value' => static fn(PaymentEntry $e): string => ($r = LedgerPrototype::received($e)) === 0 ? '—' : Money::format($r),
        ]);
        $components[] = StringView::create('provider', [
            'header' => 'Provider',
            'value' => static fn(PaymentEntry $e): string => $e->provider,
        ])->set_note(static fn(PaymentEntry $e): string => $e->payment_id, StringView::STYLE_MUTED);
        $components[] = LedgerPrototype::barColumn('ledger-a');

        $this->index = new Index($components);
        $this->index->set_sorter(new StaticSorter('id', StaticSorter::DESC));

        if (!$oneOrder) {
            $this->header[] = new Search();
            $this->footer[] = new Pagination();
            $this->index
                ->set_searcher(new LikeSearcher(['payment_id', 'reference', 'order', ['order', 'order_id']]))
                ->set_paginator(new Paginator(25));
        }
    }
}
