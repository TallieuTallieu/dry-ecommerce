<?php

declare(strict_types=1);

namespace Tnt\Ecommerce\Admin;

use dry\orm\group\ColumnGrouping;
use dry\orm\Manager;
use dry\orm\Model;
use Tnt\Ecommerce\Model\PaymentEntry;

/**
 * The ledger's entries under a heading per payment, the newest payment first.
 * See docs/admin.md#the-ledger.
 *
 * @internal Built by {@see LedgerManager}.
 */
final class PaymentGrouping extends ColumnGrouping
{
    public function __construct()
    {
        parent::__construct(
            'payment_id',
            static fn(Model $row): string => $row instanceof PaymentEntry
                ? LedgerManager::payment($row)
                : '',
            'payment'
        );
    }

    /**
     * By when each payment started, newest first. dry orders the groups by
     * the column itself, which for a provider's random ids is no order at all.
     *
     * @param Manager $manager
     * @return string
     */
    public function group_order_by(Manager $manager): string
    {
        $provider = PaymentEntry::sqlify_field('provider');
        $paymentId = PaymentEntry::sqlify_field('payment_id');

        // Provider and payment id both, so the lookup runs on their index.
        return '(SELECT MIN(`started`.`id`) FROM `' .
            PaymentEntry::TABLE .
            '` AS `started` WHERE `started`.`provider` = ' .
            $provider .
            ' AND `started`.`payment_id` = ' .
            $paymentId .
            ') DESC, ' .
            $paymentId .
            ' ASC';
    }
}
