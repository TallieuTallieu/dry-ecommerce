<?php

declare(strict_types=1);

namespace Tests\Support;

use Tnt\Ecommerce\Contracts\CartItemInterface;
use Tnt\Ecommerce\Model\Order;
use Tnt\Ecommerce\Model\OrderItem;

/**
 * An order that keeps to memory instead of a table.
 *
 * A real {@see Order} constructs and takes field values with no connection —
 * only `save()`, `writeColumns()` and `add()` reach for one — so overriding
 * those is enough
 * to run `Cart::checkout()` end to end in a unit test. Everything the method
 * assigns is assigned to a real `Order`, and read back off it here.
 *
 * The point of keeping this a subclass rather than a stand-in is that
 * `checkout()` must not know the difference. It sets the same properties
 * through the same `dry\orm\Model::__set()`, so a test on this order is a test
 * of the real assignment, not of a rehearsal of it.
 *
 * @see \Tests\Support\InMemoryOrderCart
 */
final class InMemoryOrder extends Order
{
    use KeepsPaymentEntries;

    /**
     * How many times `save()` was called — the insert of a new order.
     *
     * @var int
     */
    public int $saveCount = 0;

    /**
     * The columns each `saveColumns()` UPDATE wrote, in order, `updated`
     * included. `checkout()` inserts, then writes `order_id` alone: it is
     * built from the id the insert hands back.
     *
     * @var list<list<string>>
     */
    public array $columnSaves = [];

    /**
     * The lines added to this order, in the order they arrived.
     *
     * @var array<int, CartItemInterface>
     */
    public array $lines = [];

    /**
     * The line `add()` answered for each cart line id — what `place()`'s
     * second pass writes the parent links onto.
     *
     * @var array<string, InMemoryOrderItem>
     */
    public array $frozen = [];

    /**
     * How many times `clearItems()` was called — re-placement clears before
     * it copies, and only the count can tell "cleared then refilled" from
     * "never cleared" once the lines look right.
     */
    public int $clearCount = 0;

    /**
     * Whether `delete()` — what the draft reaper does — happened.
     */
    public bool $deleted = false;

    /**
     * `fulfilled_at` as the table holds it — what markFulfilled()'s
     * compare-and-set tests, apart from this copy's own column.
     */
    public ?int $fulfilledRow = null;

    /**
     * Stands in for the auto-increment, so that `order_id` has an id to build
     * on and comes out the same on every run.
     *
     * @return mixed|void
     */
    public function save()
    {
        $this->saveCount++;
        $this->assignUuid();

        if ($this->id === null) {
            $this->id = 1;
        }
    }

    /**
     * Keeps the column list rather than running the UPDATE.
     *
     * @param string $sql
     * @param list<mixed> $params
     * @return void
     */
    protected function writeColumns(string $sql, array $params): void
    {
        preg_match_all('/`(\w+)` = \?/', $sql, $matches);

        $this->columnSaves[] = array_values(array_diff($matches[1], ['id']));
    }

    /**
     * Keeps the cart line rather than copying it into an `ecommerce_order_item`
     * row.
     *
     * The copying itself — price, quantity, item id and class — belongs to
     * {@see Order::add()} and needs a connection, so what is checked here is
     * that `checkout()` hands every line over exactly once.
     *
     * @param CartItemInterface $cartItem
     * @return OrderItem
     */
    public function add(CartItemInterface $cartItem): OrderItem
    {
        $this->lines[] = $cartItem;

        // place() keys its parent-link pass on what add() answers, so the
        // stand-in has to answer with a line of its own — one per call, kept
        // out of the database like everything else here.
        return $this->frozen[$cartItem->getId()] = new InMemoryOrderItem();
    }

    /**
     * The production body walks the line rows through the database; here the
     * lines are the array `add()` kept.
     *
     * @return void
     */
    public function clearItems(): void
    {
        $this->clearCount++;
        $this->lines = [];
    }

    /**
     * The compare-and-set against {@see $fulfilledRow}.
     *
     * @param int $at
     * @return bool
     */
    protected function writeFulfilled(int $at): bool
    {
        if ($this->fulfilledRow !== null) {
            return false;
        }

        $this->fulfilledRow = $at;

        return true;
    }

    /**
     * @return void
     */
    public function delete()
    {
        $this->deleted = true;
    }
}
