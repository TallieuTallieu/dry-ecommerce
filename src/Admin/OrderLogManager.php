<?php

declare(strict_types=1);

namespace Tnt\Ecommerce\Admin;

use dry\admin\component\DateView;
use dry\admin\component\StringView;
use dry\admin\Module;
use dry\orm\component\InlineManager;
use dry\orm\Index;
use dry\orm\Manager;
use dry\orm\sort\StaticSorter;
use Tnt\Ecommerce\I18n\Translations;
use Tnt\Ecommerce\Model\OrderLogEntry;

/**
 * An order's log, oldest first: when, what and who. Read-only: the log is
 * append-only and {@see \Tnt\Ecommerce\Order\OrderLog} is its one writer,
 * so there is no create, edit or delete here. Inlined on the shop's own
 * order page through {@see onOrder()}. See docs/order-log.md#on-the-order.
 */
class OrderLogManager extends Manager
{
    public function __construct()
    {
        parent::__construct(OrderLogEntry::class, [
            'id' => 'order_log',
            'title' => self::word('title'),
            'singular' => self::word('singular'),
            'plural' => self::word('plural'),
            'icon' => Module::ICON_RECEIPT,
        ]);

        $this->index = Index::create()
            ->add_component(
                DateView::create('created', [
                    'header' => self::word('column_when'),
                    'format' => 'd/m/Y H:i',
                ])
            )
            ->add_component(
                StringView::create('kind', [
                    'header' => self::word('column_what'),
                    'value' => self::ofLine(
                        static fn(
                            OrderLogEntry $line
                        ): string => $line->describe()
                    ),
                ])->set_note(
                    self::ofLine(
                        static fn(OrderLogEntry $line): ?string => $line->reason
                    )
                )
            )
            ->add_component(
                StringView::create('by', [
                    'header' => self::word('column_by'),
                ])
            )
            ->set_sorter(new StaticSorter('id', StaticSorter::ASC));
    }

    /**
     * The log for one order's own page, inlined by its `order` column.
     *
     * ```php
     * OrderLogManager::onOrder()->set_title('Log');
     * ```
     *
     * @return InlineManager
     */
    public static function onOrder(): InlineManager
    {
        return InlineManager::create(new self())->set_foreign_key('order');
    }

    /**
     * A cell's text for the row dry hands it, which is a line on this
     * screen; anything else reads as nothing.
     *
     * @template T
     * @param callable(OrderLogEntry): T $cell
     * @return callable(mixed): (T|null)
     */
    private static function ofLine(callable $cell): callable
    {
        return static fn(
            mixed $row
        ): mixed => $row instanceof OrderLogEntry ? $cell($row) : null;
    }

    /**
     * One of the screen's own words: its title, a column's header.
     *
     * @param string $key After `ecommerce_order_log_`.
     * @return string
     */
    private static function word(string $key): string
    {
        return Translations::word('ecommerce_order_log_' . $key, $key);
    }
}
