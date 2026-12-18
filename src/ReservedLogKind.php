<?php

declare(strict_types=1);

namespace Tnt\Ecommerce;

use InvalidArgumentException;
use Tnt\Ecommerce\Order\OrderLogKind;

/**
 * A shop's {@see \Tnt\Ecommerce\Order\OrderLog::write()} named one of the
 * package's own kinds: those lines are the package's, written from its
 * order events. See docs/order-log.md#a-shops-own-lines.
 */
final class ReservedLogKind extends InvalidArgumentException
{
    /**
     * @param OrderLogKind $kind
     * @return self
     */
    public static function of(OrderLogKind $kind): self
    {
        return new self(
            sprintf(
                "The order log kind '%s' is the package's own, written from " .
                    'its order events; name a line of the shop\'s own ' .
                    'something else.',
                $kind->value
            )
        );
    }
}
