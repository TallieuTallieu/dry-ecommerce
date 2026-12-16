<?php

declare(strict_types=1);

/*
 * Order::saveColumns(): an UPDATE of the named columns and `updated`, so a
 * request's copy of the order cannot write back what another request — a
 * webhook, a staff edit — committed since. The UPDATE is read off the
 * writeColumns() seam, one step short of the connection.
 */

use Tests\Support\ColumnWritingOrder;
use Tnt\Ecommerce\Contracts\CustomerInterface;
use Tnt\Ecommerce\Model\Customer;

it('updates only the named columns and updated', function (): void {
    $order = new ColumnWritingOrder();
    $order->id = 4;
    $order->payment_status = 'paid';
    $order->total = 1200;

    $order->saveColumns('payment_status');

    [$sql, $params] = $order->writes[0];

    expect($sql)->toBe(
        'UPDATE `ecommerce_order` SET `payment_status` = ?, `updated` = ?' .
            ' WHERE `id` = ?'
    );
    expect($params[0])->toBe('paid');
    expect($params[1])->toBe($order->updated);
    expect($params[2])->toBe(4);
    expect($order->updated)->toBeGreaterThanOrEqual(time() - 1);
});

it('writes a relation as its id, as save() does', function (): void {
    $customer = new Customer();
    $customer->id = 31;

    $order = new ColumnWritingOrder();
    $order->id = 4;
    $order->customer = $customer;

    $order->saveColumns('customer', 'customer');

    [$sql, $params] = $order->writes[0];

    expect($sql)->toContain('SET `customer` = ?, `updated` = ?');
    expect($params[0])->toBe(31);
});

it('writes any object as its id, not only a dry model', function (): void {
    // A project's customer that implements the contract on its own model.
    $customer = new class implements CustomerInterface {
        public int $id = 57;

        public function getFirstName(): string
        {
            return '';
        }

        public function getLastName(): string
        {
            return '';
        }

        public function getEmail(): string
        {
            return '';
        }

        public function getCompanyName(): string
        {
            return '';
        }

        public function getVatNumber(): string
        {
            return '';
        }
    };

    $order = new ColumnWritingOrder();
    $order->id = 4;
    $order->customer = $customer;

    $order->saveColumns('customer');

    expect($order->writes[0][1][0])->toBe(57);
});

it('writes an unset column as NULL', function (): void {
    $order = new ColumnWritingOrder();
    $order->id = 4;

    $order->saveColumns('payment_id');

    expect($order->writes[0][1][0])->toBeNull();
});

it('inserts an order never saved, whole', function (): void {
    $order = new ColumnWritingOrder();

    $order->saveColumns('total');

    expect($order->inserts)->toBe(1);
    expect($order->writes)->toBe([]);
    expect($order->id)->toBe(9);
});

it('refuses a name that is not a plain column, or the id', function (
    string $column
): void {
    $order = new ColumnWritingOrder();
    $order->id = 4;

    expect(fn() => $order->saveColumns('total', $column))->toThrow(
        InvalidArgumentException::class
    );
    expect($order->writes)->toBe([]);
})->with([
    'the id' => ['id'],
    'the id, shouted' => ['ID'],
    'a quote' => ['total` = 0, `state'],
    'a qualified name' => ['ecommerce_order.total'],
    'nothing' => [''],
]);
