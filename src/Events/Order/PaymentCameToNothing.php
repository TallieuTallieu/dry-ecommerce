<?php

namespace Tnt\Ecommerce\Events\Order;

/**
 * The payment came to nothing: {@see PaymentFailed}, {@see PaymentCanceled}
 * or {@see PaymentExpired}, as {@see \Tnt\Ecommerce\Payment\PaymentStatus::cameToNothing()}
 * reads them. Listen to it for all three. The shop's cancel of an order,
 * {@see Canceled}, is not one: a canceled order can still hold money.
 */
abstract class PaymentCameToNothing extends OrderEvent
{
    //
}
