<?php

declare(strict_types=1);

use Tests\Support\FakeBuyable;
use Tests\Support\FakeConsoleInput;
use Tests\Support\FakeFillOrderLineFiguresCommand;
use Tests\Support\FakeUndiscountedBuyable;
use Tests\Support\FakeVoucherDepositBuyable;
use Tests\Support\RecordingConsoleOutput;
use Tests\Support\WebContainer;
use Tnt\Ecommerce\Model\Coupon;
use Tnt\Ecommerce\Model\Order;
use Tnt\Ecommerce\Model\OrderItem;
use Tnt\Ecommerce\Order\OrderState;
use Tnt\Ecommerce\Tax\PriceConvention;
use Tnt\Ecommerce\Tax\TaxPolicy;

/**
 * The command, with the shop taxing delivery at $rate.
 */
function lineFiguresCommand(
    int|float $rate = 21
): FakeFillOrderLineFiguresCommand {
    $app = new WebContainer();
    $app->instance(Oak\Contracts\Container\ContainerInterface::class, $app);

    return new FakeFillOrderLineFiguresCommand(
        new TaxPolicy(PriceConvention::Inclusive, $rate),
        $app
    );
}

/**
 * An order placed before the figures were frozen.
 */
function orderBeforeFigures(
    int $id,
    int $reduction,
    int $fulfillmentReduction = 0,
    OrderState $state = OrderState::Placed
): Order {
    $order = new Order();
    $order->id = $id;
    $order->order_id = 'ORD-' . $id;
    $order->state = $state->value;
    $order->reduction = $reduction;
    $order->fulfillment_reduction = $fulfillmentReduction;

    return $order;
}

/**
 * A line placed before the figures were frozen: no share, no title.
 */
function lineBeforeFigures(int $id, int $price): OrderItem
{
    $line = new OrderItem();
    $line->id = $id;
    $line->price = $price;

    return $line;
}

/**
 * Run it; answers what it printed.
 */
function runLineFigures(FakeFillOrderLineFiguresCommand $command): string
{
    $output = new RecordingConsoleOutput();
    $command->run(new FakeConsoleInput(), $output);

    return implode(' ', $output->lines);
}

it(
    'splits the reduction the lines took over the lines that take one today',
    function (): void {
        $command = lineFiguresCommand();
        $command->orders[3] = orderBeforeFigures(3, 2000, 400);
        $command->lines[3] = [
            lineBeforeFigures(31, 3000),
            lineBeforeFigures(32, 1000),
            lineBeforeFigures(33, 500),
        ];
        $command->buyables = [
            31 => new FakeBuyable('1', 3000, 'Kaasschotel'),
            32 => new FakeBuyable('2', 1000, 'Wijn'),
            33 => new FakeUndiscountedBuyable('3', 500),
        ];

        $printed = runLineFigures($command);

        // 2000 − 400 off delivery = 1600 over [3000, 1000, 0].
        expect(
            array_map(
                fn(OrderItem $line) => $line->reduction,
                $command->lines[3]
            )
        )->toBe([1200, 400, 0]);
        expect(
            array_map(fn(OrderItem $line) => $line->title, $command->lines[3])
        )->toBe(['Kaasschotel', 'Wijn', 'A deposit']);
        expect($printed)->toContain(
            'Froze the figures of 3 lines on 1 order, and the delivery rate of 1 order.'
        );
    }
);

it('asks a line per coupon whether it takes a share', function (): void {
    $command = lineFiguresCommand();
    $command->orders[4] = orderBeforeFigures(4, 1000);
    $command->lines[4] = [
        lineBeforeFigures(41, 3000),
        lineBeforeFigures(42, 1000),
    ];
    $command->buyables = [
        41 => new FakeBuyable('1', 3000),
        42 => new FakeVoucherDepositBuyable('2', 1000),
    ];
    $command->coupons[4] = Coupon::fixed(5000);

    runLineFigures($command);

    // The deposit takes a fixed coupon's share: 1000 over [3000, 1000].
    expect($command->lines[4][0]->reduction)->toBe(750);
    expect($command->lines[4][1]->reduction)->toBe(250);
});

it(
    'gives a line whose product is gone a share, and leaves its title NULL',
    function (): void {
        $command = lineFiguresCommand();
        $command->orders[5] = orderBeforeFigures(5, 100);
        $command->lines[5] = [
            lineBeforeFigures(51, 1000),
            lineBeforeFigures(52, 1000),
        ];
        $command->buyables = [51 => new FakeBuyable('1', 1000, 'Wijn')];

        runLineFigures($command);

        expect($command->lines[5][0]->reduction)->toBe(50);
        expect($command->lines[5][1]->reduction)->toBe(50);
        expect($command->lines[5][1]->title)->toBeNull();
    }
);

it(
    'skips and names an order whose reduction its lines cannot take',
    function (): void {
        $command = lineFiguresCommand();
        $command->orders[6] = orderBeforeFigures(6, 300);
        $command->lines[6] = [lineBeforeFigures(61, 500)];
        $command->buyables = [61 => new FakeUndiscountedBuyable('1', 500)];
        $command->orders[7] = orderBeforeFigures(7, 0);
        $command->lines[7] = [lineBeforeFigures(71, 500)];
        $command->buyables[71] = new FakeBuyable('2', 500);
        $command->lines[8] = [lineBeforeFigures(81, 500)];
        $command->gone = [8];

        $printed = runLineFigures($command);

        // Nothing written rather than shares that do not add up.
        expect($command->lines[6][0]->reduction)->toBeNull();
        expect($command->lines[7][0]->reduction)->toBe(0);
        expect($printed)->toContain('1 line on 1 order');
        expect($printed)->toContain(
            'Skipped 2 orders, its lines left NULL: ORD-6, #8.'
        );
        // Paged past the skipped ones, never round again.
        expect($command->pages)->toBe([[0, 200], [8, 200]]);
    }
);

it(
    'gives placed orders today\'s delivery rate, never a draft',
    function (): void {
        $command = lineFiguresCommand(5.5);
        $command->orders[1] = orderBeforeFigures(1, 0);
        $command->orders[2] = orderBeforeFigures(2, 0, 0, OrderState::Draft);
        $command->orders[3] = orderBeforeFigures(3, 0, 0, OrderState::Canceled);
        $command->orders[4] = orderBeforeFigures(4, 0);
        $command->orders[4]->delivery_vat_percentage = '21.0000';

        $printed = runLineFigures($command);

        expect($command->orders[1]->delivery_vat_percentage)->toBe(5.5);
        expect($command->orders[2]->delivery_vat_percentage)->toBeNull();
        expect($command->orders[3]->delivery_vat_percentage)->toBe(5.5);
        expect($command->orders[4]->delivery_vat_percentage)->toBe('21.0000');
        expect($printed)->toContain('the delivery rate of 2 orders');
    }
);

it('reads the order ids off rows keyed as dry keys them', function (): void {
    $app = new WebContainer();
    $app->instance(Oak\Contracts\Container\ContainerInterface::class, $app);

    $command = new class (new TaxPolicy(PriceConvention::Inclusive, 21), $app)
        extends Tnt\Ecommerce\Console\FillOrderLineFiguresCommand
    {
        public string $sql = '';

        /** @var array<int|string, int|string> */
        public array $parameters = [];

        /**
         * @return list<int>
         */
        public function ids(int $after, int $limit): array
        {
            return $this->orderIdsWithUnfrozenLines($after, $limit);
        }

        protected function select(
            string $sql,
            int|string ...$parameters
        ): iterable {
            $this->sql = $sql;
            $this->parameters = $parameters;

            // A result set keys its columns `table.column`.
            return [
                ['ecommerce_order_item.order' => 5],
                ['ecommerce_order_item.order' => 9],
            ];
        }
    };

    expect($command->ids(4, 200))->toBe([5, 9]);
    expect($command->sql)->toContain(
        '`i`.`reduction` IS NULL AND `i`.`order` > ? AND `o`.`state` NOT IN (?, ?)'
    );
    expect($command->sql)->toEndWith('LIMIT 200');
    expect($command->parameters)->toBe([4, '', 'draft']);
});

it('reports nothing to do on a second run', function (): void {
    $command = lineFiguresCommand();
    $command->orders[3] = orderBeforeFigures(3, 100);
    $command->lines[3] = [lineBeforeFigures(31, 1000)];
    $command->buyables = [31 => new FakeBuyable('1', 1000)];

    runLineFigures($command);
    $printed = runLineFigures($command);

    expect($command->lines[3][0]->reduction)->toBe(100);
    expect($printed)->toContain(
        'Froze the figures of 0 lines on 0 orders, and the delivery rate of 0 orders.'
    );
    expect($printed)->not->toContain('Skipped');
});
