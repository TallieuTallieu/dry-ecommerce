<?php

declare(strict_types=1);

use Oak\Dispatcher\Dispatcher;
use Tests\Support\FakeConsoleInput;
use Tests\Support\FakeFillOrderBalancesCommand;
use Tests\Support\InMemoryPaymentLedger;
use Tests\Support\RecordingConsoleOutput;
use Tests\Support\WebContainer;
use Tnt\Ecommerce\Model\Order;
use Tnt\Ecommerce\Model\PaymentEntry;
use Tnt\Ecommerce\Order\OrderState;
use Tnt\Ecommerce\Payment\EntryKind;

/**
 * An order whose entries are given rather than read from the database.
 */
final class OrderWithGivenEntries extends Order
{
    /** @var list<PaymentEntry> */
    public array $entries = [];

    public function getPaymentEntries(): array
    {
        return $this->entries;
    }
}

function orderWithoutBalance(
    int $id,
    int $total,
    int $captured
): OrderWithGivenEntries {
    $order = new OrderWithGivenEntries();
    $order->id = $id;
    $order->state = OrderState::Placed->value;
    $order->total = $total;

    if ($captured > 0) {
        $entry = new PaymentEntry();
        $entry->kind = EntryKind::Captured->value;
        $entry->amount = $captured;
        $order->entries[] = $entry;
    }

    return $order;
}

function balancesContainer(): WebContainer
{
    $app = new WebContainer();
    $app->instance(Oak\Contracts\Container\ContainerInterface::class, $app);

    return $app;
}

it('writes each order\'s balance from its entries', function (): void {
    $app = balancesContainer();
    $ledger = new InMemoryPaymentLedger(new Dispatcher());
    $command = new FakeFillOrderBalancesCommand($ledger, $app);
    $command->orders = [
        orderWithoutBalance(3, 10000, 10000),
        orderWithoutBalance(7, 5000, 2000),
    ];
    $output = new RecordingConsoleOutput();

    $command->run(new FakeConsoleInput(), $output);

    expect($ledger->balances)->toBe([3 => 0, 7 => 3000]);
    expect($command->orders[1]->balance)->toBe(3000);
    expect(implode(' ', $output->lines))->toContain(
        'Wrote the balance of 2 orders.'
    );
});

it('reports nothing to do on a second run', function (): void {
    $command = new FakeFillOrderBalancesCommand(
        new InMemoryPaymentLedger(new Dispatcher()),
        balancesContainer()
    );
    $output = new RecordingConsoleOutput();

    $command->run(new FakeConsoleInput(), $output);

    expect(implode(' ', $output->lines))->toContain(
        'Wrote the balance of 0 orders.'
    );
});
