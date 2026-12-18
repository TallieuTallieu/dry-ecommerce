<?php

declare(strict_types=1);

namespace Tnt\Ecommerce\Order;

use Tnt\Ecommerce\Events\Order\BalanceChanged;
use Tnt\Ecommerce\Events\Order\Canceled;
use Tnt\Ecommerce\Events\Order\Created;
use Tnt\Ecommerce\Events\Order\Credited;
use Tnt\Ecommerce\Events\Order\MoneyReceived;
use Tnt\Ecommerce\Events\Order\OrderEvent;
use Tnt\Ecommerce\Events\Order\Paid;
use Tnt\Ecommerce\Events\Order\PaymentCanceled;
use Tnt\Ecommerce\Events\Order\PaymentExpired;
use Tnt\Ecommerce\Events\Order\PaymentFailed;
use Tnt\Ecommerce\Events\Order\PaymentPartiallyRefunded;
use Tnt\Ecommerce\Events\Order\PaymentRefunded;

/**
 * The package's own lines in the order log, one per order event. Backs
 * `ecommerce_order_log.kind`; a shop's own lines take any other word. See
 * docs/order-log.md.
 */
enum OrderLogKind: string
{
    case Placed = 'placed';
    case RePlaced = 're_placed';
    case MoneyReceived = 'money_received';
    case Credited = 'credited';
    case BalanceChanged = 'balance_changed';
    case Paid = 'paid';
    case PaymentFailed = 'payment_failed';
    case PaymentCanceled = 'payment_canceled';
    case PaymentExpired = 'payment_expired';
    case PaymentRefunded = 'payment_refunded';
    case PaymentPartiallyRefunded = 'payment_partially_refunded';
    case Canceled = 'canceled';

    /**
     * The line an event writes, or null for an order event that is not the
     * package's: a shop's own.
     *
     * @param OrderEvent $event
     * @return self|null
     */
    public static function of(OrderEvent $event): ?self
    {
        return match (true) {
            $event instanceof Created => $event->isRePlaced()
                ? self::RePlaced
                : self::Placed,
            $event instanceof MoneyReceived => self::MoneyReceived,
            $event instanceof Credited => self::Credited,
            $event instanceof BalanceChanged => self::BalanceChanged,
            $event instanceof Paid => self::Paid,
            $event instanceof PaymentFailed => self::PaymentFailed,
            $event instanceof PaymentCanceled => self::PaymentCanceled,
            $event instanceof PaymentExpired => self::PaymentExpired,
            $event instanceof PaymentRefunded => self::PaymentRefunded,
            $event instanceof PaymentPartiallyRefunded
                => self::PaymentPartiallyRefunded,
            $event instanceof Canceled => self::Canceled,
            default => null,
        };
    }
}
