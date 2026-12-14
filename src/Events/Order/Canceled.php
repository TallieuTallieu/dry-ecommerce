<?php

namespace Tnt\Ecommerce\Events\Order;

/**
 * The shop canceled a placed order ({@see \Tnt\Ecommerce\Payment\PaymentLedger::cancel()}).
 * Dispatched once, by the call that canceled it; not the customer's canceled
 * payment, which is {@see PaymentCanceled}.
 */
class Canceled extends OrderEvent
{
    //
}
