<?php

declare(strict_types=1);

/*
 * The order's remark, telephone, channel and fulfilled_at, and
 * Order::markFulfilled() — a compare-and-set on fulfilled_at, kept in memory
 * by InMemoryOrder::writeFulfilled().
 */

use Tests\Support\InMemoryOrder;
use Tnt\Ecommerce\Order\OrderState;

function orderToFulfil(): InMemoryOrder
{
    $order = new InMemoryOrder();
    $order->id = 7;
    $order->state = OrderState::Placed->value;

    return $order;
}

it('reads the detail columns, empty while unset', function (): void {
    $order = orderToFulfil();

    expect($order->getRemark())->toBe('');
    expect($order->getTelephone())->toBe('');
    expect($order->getChannel())->toBe('');
    expect($order->getFulfilledAt())->toBeNull();

    $order->remark = 'Ring twice';
    $order->telephone = '+32 9 123 45 67';
    $order->channel = 'pos';
    $order->fulfilled_at = 1781524800;

    expect($order->getRemark())->toBe('Ring twice');
    expect($order->getTelephone())->toBe('+32 9 123 45 67');
    expect($order->getChannel())->toBe('pos');
    expect($order->getFulfilledAt())->toBe(1781524800);
});

it('marks a placed order fulfilled once', function (): void {
    $order = orderToFulfil();

    expect($order->markFulfilled(1781524800))->toBeTrue();
    expect($order->getFulfilledAt())->toBe(1781524800);
    expect($order->fulfilledRow)->toBe(1781524800);

    expect($order->markFulfilled(1781611200))->toBeFalse();
    expect($order->getFulfilledAt())->toBe(1781524800);
    expect($order->fulfilledRow)->toBe(1781524800);
});

it('loses to a request that marked the row first', function (): void {
    // This copy still reads NULL; the row does not.
    $order = orderToFulfil();
    $order->fulfilledRow = 1781524800;

    expect($order->markFulfilled(1781611200))->toBeFalse();
    expect($order->fulfilledRow)->toBe(1781524800);
    expect($order->getFulfilledAt())->toBeNull();
});

it('marks it now when no time is given', function (): void {
    $order = orderToFulfil();
    $before = time();

    expect($order->markFulfilled())->toBeTrue();
    expect($order->getFulfilledAt())->toBeGreaterThanOrEqual($before);
    expect($order->getFulfilledAt())->toBeLessThanOrEqual(time());
});

it('refuses a draft and a canceled order', function (OrderState $state): void {
    $order = orderToFulfil();
    $order->state = $state->value;

    expect($order->markFulfilled(1781524800))->toBeFalse();
    expect($order->fulfilledRow)->toBeNull();
    expect($order->getFulfilledAt())->toBeNull();
})->with([OrderState::Draft, OrderState::Canceled]);

it(
    'refuses an order with an empty state, which reads as a draft',
    function (): void {
        $order = orderToFulfil();
        $order->state = '';

        expect($order->markFulfilled(1781524800))->toBeFalse();
    }
);
