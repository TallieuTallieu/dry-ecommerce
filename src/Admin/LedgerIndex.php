<?php

declare(strict_types=1);

namespace Tnt\Ecommerce\Admin;

use dry\orm\Index;
use dry\orm\Model;
use Tnt\Ecommerce\Model\PaymentEntry;

/**
 * The ledger's index, which tells each row whether it is quiet. dry's row
 * class reads a field off the row's data, and "quiet" is not a column.
 *
 * @internal Built by {@see LedgerManager}.
 */
final class LedgerIndex extends Index
{
    /**
     * The row's field `set_field_to_row_class()` reads.
     */
    public const QUIET = '__quiet';

    /**
     * @param Model $row
     * @return array<mixed>
     */
    public function get_row_json_data(Model $row)
    {
        $data = parent::get_row_json_data($row);
        $data[self::QUIET] =
            $row instanceof PaymentEntry && LedgerManager::quiet($row);

        return $data;
    }
}
