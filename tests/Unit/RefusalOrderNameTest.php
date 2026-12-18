<?php

declare(strict_types=1);

/*
 * sc-13071: every refusal that names an order names it the same way, through
 * NamesOrder. Its reference when it has one, else `#` and its row id, else
 * `#?` for an order never saved.
 */

use Tnt\Ecommerce\AlreadyCanceled;
use Tnt\Ecommerce\NoBalanceDue;
use Tnt\Ecommerce\NotCreditable;
use Tnt\Ecommerce\NotRetotalable;
use Tnt\Ecommerce\PaymentUnderWay;
use Tnt\Ecommerce\Model\Order;

/**
 * An order with these identity columns, never saved.
 */
function namedOrder(?int $id, ?string $reference): Order
{
    $order = new Order();
    $order->id = $id;
    $order->order_id = $reference;

    return $order;
}

it('names the order by its reference, else its row id', function (
    Closure $refuse
): void {
    expect($refuse(namedOrder(7, 'ABC123'))->getMessage())->toStartWith(
        'Order ABC123 '
    );
    expect($refuse(namedOrder(7, ''))->getMessage())->toStartWith('Order #7 ');
    expect($refuse(namedOrder(7, null))->getMessage())->toStartWith(
        'Order #7 '
    );
    expect($refuse(namedOrder(null, null))->getMessage())->toStartWith(
        'Order #? '
    );
})->with([
    'AlreadyCanceled::order' => [AlreadyCanceled::order(...)],
    'AlreadyCanceled::toRestart' => [AlreadyCanceled::toRestart(...)],
    'AlreadyCanceled::toEdit' => [AlreadyCanceled::toEdit(...)],
    'AlreadyCanceled::toSupplement' => [AlreadyCanceled::toSupplement(...)],
    'PaymentUnderWay::toEdit' => [PaymentUnderWay::toEdit(...)],
    'NoBalanceDue::notPaidFor' => [NoBalanceDue::notPaidFor(...)],
    'NoBalanceDue::nothingDue' => [NoBalanceDue::nothingDue(...)],
    'NotCreditable::nothingToGiveBack' => [
        NotCreditable::nothingToGiveBack(...),
    ],
    'NotRetotalable::withoutRate' => [NotRetotalable::withoutRate(...)],
]);
