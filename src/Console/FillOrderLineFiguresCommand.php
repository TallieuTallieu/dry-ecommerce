<?php

declare(strict_types=1);

namespace Tnt\Ecommerce\Console;

use dry\db\Connection;
use dry\db\FetchException;
use Oak\Console\Command\Command;
use Oak\Console\Command\Signature;
use Oak\Contracts\Console\InputInterface;
use Oak\Contracts\Console\OutputInterface;
use Oak\Contracts\Container\ContainerInterface;
use Tnt\Ecommerce\Contracts\BuyableInterface;
use Tnt\Ecommerce\Contracts\CouponInterface;
use Tnt\Ecommerce\Discount\Reach;
use Tnt\Ecommerce\Model\Models;
use Tnt\Ecommerce\Model\Order;
use Tnt\Ecommerce\Model\OrderItem;
use Tnt\Ecommerce\Order\OrderState;
use Tnt\Ecommerce\Tax\TaxPolicy;

/**
 * `php oak ecommerce:fill-order-line-figures` — freeze, onto orders placed
 * before placement did, what placement now freezes: each line's share of the
 * reduction and its title, and the order's delivery rate. The shares split
 * the order's reduction less what came off delivery over the lines that take
 * a discount today ({@see Reach::takesDiscount()}; a line whose product is
 * gone takes one), the titles are the products' current ones, the rate is
 * today's configuration. An order whose reduction its lines cannot take
 * today, or whose row is gone, is skipped and named. Safe to run again; it only reaches rows still
 * NULL. See docs/orders.md#order-lines.
 */
class FillOrderLineFiguresCommand extends Command
{
    /**
     * How many orders one query reads.
     */
    private const BATCH = 200;

    private TaxPolicy $tax;

    public function __construct(TaxPolicy $tax, ContainerInterface $app)
    {
        $this->tax = $tax;

        parent::__construct($app);
    }

    protected function createSignature(Signature $signature): Signature
    {
        return $signature
            ->setName('ecommerce:fill-order-line-figures')
            ->setDescription(
                'Freeze the line shares, titles and delivery rate of orders placed before'
            );
    }

    /**
     * @param InputInterface $input
     * @param OutputInterface $output
     * @return void
     */
    protected function execute(InputInterface $input, OutputInterface $output)
    {
        $rated = $this->fillDeliveryRates($this->tax->deliveryRate());
        $orders = 0;
        $lines = 0;
        $skipped = [];
        $after = 0;

        // Paged on the id, not on what is still NULL: a skipped order stays
        // NULL, and must not come round again.
        while (
            ($batch = $this->orderIdsWithUnfrozenLines($after, self::BATCH)) !==
            []
        ) {
            foreach ($batch as $id) {
                $after = max($after, $id);
                $order = $this->order($id);
                $written = $order === null ? null : $this->freezeLines($order);

                if ($written === null) {
                    $skipped[] = (string) ($order->order_id ?? '#' . $id);
                    continue;
                }

                $orders++;
                $lines += $written;
            }
        }

        $output->writeLine(
            sprintf(
                'Froze the figures of %d line%s on %d order%s, and the delivery rate of %d order%s.',
                $lines,
                $lines === 1 ? '' : 's',
                $orders,
                $orders === 1 ? '' : 's',
                $rated,
                $rated === 1 ? '' : 's'
            ),
            OutputInterface::TYPE_INFO
        );

        if ($skipped !== []) {
            $output->writeLine(
                sprintf(
                    'Skipped %d order%s, its lines left NULL: %s.',
                    count($skipped),
                    count($skipped) === 1 ? '' : 's',
                    implode(', ', $skipped)
                ),
                OutputInterface::TYPE_WARNING
            );
        }
    }

    /**
     * Freeze one order's lines: the shares, and the titles still NULL.
     * Answers how many lines it wrote, or null when the shares would not add
     * up to the reduction the lines took — it then writes nothing.
     *
     * @param Order $order
     * @return int|null
     */
    private function freezeLines(Order $order): ?int
    {
        $coupon = $this->couponOf($order);

        // In the order the cart had them: the split's last cents follow it.
        $items = $this->linesOf($order);
        $buyables = [];
        $amounts = [];

        foreach ($items as $index => $item) {
            $buyable = $this->buyableOf($item);
            $buyables[$index] = $buyable;
            $amounts[$index] = [
                'price' => $item->getPrice(),
                'takesDiscount' =>
                    $buyable === null ||
                    Reach::takesDiscount($buyable, $coupon),
            ];
        }

        $reduction = max(
            0,
            $order->getReduction() - $order->getFulfillmentReduction()
        );
        $shares = Reach::fromAmounts($amounts)->split($reduction, false)[
            'lines'
        ];

        if (array_sum($shares) !== $reduction) {
            return null;
        }

        $written = 0;

        foreach ($items as $index => $item) {
            $title = $buyables[$index]?->getTitle();

            $written += $this->freezeLine(
                $item,
                $shares[$index],
                $title === null ? null : mb_substr($title, 0, 255)
            );
        }

        return $written;
    }

    /**
     * The coupon behind the order's code, or null: none, or its code row or
     * coupon is gone. A test seam.
     *
     * @param Order $order
     * @return CouponInterface|null
     */
    protected function couponOf(Order $order): ?CouponInterface
    {
        return $order->getCoupon();
    }

    /**
     * The line's product as it is today, or null when it is gone. A test
     * seam.
     *
     * @param OrderItem $line
     * @return BuyableInterface|null
     */
    protected function buyableOf(OrderItem $line): ?BuyableInterface
    {
        try {
            return $line->getBuyable();
        } catch (FetchException) {
            return null;
        }
    }

    /**
     * Give every placed order without a delivery rate this one. Answers how
     * many it wrote. A test seam.
     *
     * @param int|float $rate
     * @return int
     */
    protected function fillDeliveryRates(int|float $rate): int
    {
        $placed = OrderState::placedSqlTest();

        return Connection::get()->update_query(
            'UPDATE `ecommerce_order` SET `delivery_vat_percentage` = ?' .
                ' WHERE `delivery_vat_percentage` IS NULL AND ' .
                array_shift($placed),
            $rate,
            ...$placed
        );
    }

    /**
     * The ids of the next orders after this one with a line whose share is
     * still NULL, in order. A test seam.
     *
     * @param int $after
     * @param int $limit
     * @return list<int>
     */
    protected function orderIdsWithUnfrozenLines(int $after, int $limit): array
    {
        $ids = [];

        // A draft's lines are written afresh when it is placed: leave them.
        $states = OrderState::placedSqlTest('o');
        $placed = (string) array_shift($states);

        foreach (
            $this->select(
                'SELECT DISTINCT `i`.`order` FROM `ecommerce_order_item` `i`' .
                    ' JOIN `ecommerce_order` `o` ON `o`.`id` = `i`.`order`' .
                    ' WHERE `i`.`reduction` IS NULL AND `i`.`order` > ? AND ' .
                    $placed .
                    ' ORDER BY `i`.`order` LIMIT ' .
                    $limit,
                $after,
                ...$states
            )
            as $row
        ) {
            // By position: a result set keys its columns `table.column`.
            $id = array_values($row)[0] ?? null;

            if (is_numeric($id)) {
                $ids[] = (int) $id;
            }
        }

        return $ids;
    }

    /**
     * Run a select. A test seam like
     * {@see \Tnt\Ecommerce\Admin\PaymentPositionFilter::select()}.
     *
     * @param string $sql
     * @param int|string ...$parameters
     * @return iterable<array<array-key, mixed>>
     */
    protected function select(string $sql, int|string ...$parameters): iterable
    {
        /** @var iterable<array<array-key, mixed>> $rows dry types its rows as models */
        $rows = Connection::get()->select_query($sql, ...$parameters);

        return $rows;
    }

    /**
     * The order, or null when it was deleted since it was listed. A test
     * seam.
     *
     * @param int $id
     * @return Order|null
     */
    protected function order(int $id): ?Order
    {
        try {
            return Models::order()::load($id);
        } catch (FetchException) {
            return null;
        }
    }

    /**
     * The order's lines, in the order they were written. A test seam.
     *
     * @param Order $order
     * @return list<OrderItem>
     */
    protected function linesOf(Order $order): array
    {
        $lines = [];

        foreach (
            Models::orderItem()::all(
                'WHERE `order` = ? ORDER BY `id`',
                (int) $order->id
            )
            as $line
        ) {
            if ($line instanceof OrderItem) {
                $lines[] = $line;
            }
        }

        return $lines;
    }

    /**
     * Write one line's share, and its title unless it has one, unless the
     * share was written meanwhile. Answers 1 when it wrote, 0 when it did
     * not. A test seam.
     *
     * @param OrderItem $line
     * @param int $reduction
     * @param string|null $title
     * @return int
     */
    protected function freezeLine(
        OrderItem $line,
        int $reduction,
        ?string $title
    ): int {
        return Connection::get()->update_query(
            'UPDATE `ecommerce_order_item` SET `reduction` = ?, `title` = COALESCE(`title`, ?)' .
                ' WHERE `id` = ? AND `reduction` IS NULL',
            $reduction,
            $title,
            (int) $line->id
        );
    }
}
