<?php

namespace Tnt\Ecommerce\Repository;

use Tnt\Dbi\Criteria\Equals;
use Tnt\Dbi\Criteria\GreaterThan;
use Tnt\Dbi\Criteria\IsNull;
use Tnt\Dbi\Criteria\LessThan;
use Tnt\Dbi\Criteria\OrderBy;
use Tnt\Dbi\QueryBuilder;
use Tnt\Ecommerce\Model\Customer;
use Tnt\Ecommerce\Model\Models;
use Tnt\Ecommerce\Model\Order;
use Tnt\Ecommerce\Order\OrderState;
use Tnt\Ecommerce\Payment\PaymentPosition;
use Tnt\Ecommerce\Payment\PaymentStatus;

/**
 * Reads `ecommerce_order`, as the class `ecommerce.models` names. A
 * project's subclass types its results with
 * `@extends OrderRepository<\app\model\Order>`.
 *
 * @template TModel of Order = Order
 * @extends Repository<TModel>
 */
class OrderRepository extends Repository
{
    protected string $model = Order::class;

    /**
     * Most recent order first.
     */
    protected function init(): void
    {
        $this->addCriteria(new OrderBy('created', 'DESC'));
    }

    /**
     * The order, read and row-locked in one `SELECT … FOR UPDATE`, or null
     * when there is none. Starts no transaction: call it inside one, else
     * the lock ends with the statement. The read is the current row, not the
     * transaction's snapshot, so it sees what the lock waited for. Ignores
     * this repository's other filters. Most callers want
     * {@see \Tnt\Ecommerce\Order\OrderLock::run()}, which opens the
     * transaction; inside a transaction of your own before dry 6, call
     * this. See
     * docs/orders.md#locking-an-order.
     *
     * @param int $id
     * @param class-string<Order> $class What to read the row as: a
     *        project's subclass keeps its own class under the lock. The
     *        package's class reads as the one `ecommerce.models` names.
     * @return Order|null
     */
    public function lock(int $id, string $class = Order::class): ?Order
    {
        $class = Models::resolve($class);

        return $this->lockingRead(
            'SELECT * FROM `' .
                $class::get_full_table_name() .
                '` WHERE `id` = ? FOR UPDATE',
            $id,
            $class
        );
    }

    /**
     * The one statement {@see lock()} sends. A test seam like
     * {@see \Tnt\Ecommerce\Payment\PaymentLedger::writeBalance()}.
     *
     * @param string $sql
     * @param int $id
     * @param class-string<Order> $class
     * @return Order|null
     */
    protected function lockingRead(
        string $sql,
        int $id,
        string $class = Order::class
    ): ?Order {
        foreach ($class::query($sql, $id) as $order) {
            return $order instanceof Order ? $order : null;
        }

        return null;
    }

    /**
     * Filter by the public order reference (`12-K4M7QX9RTB` by default — see
     * {@see \Tnt\Ecommerce\Contracts\OrderReferenceInterface}), not the
     * primary key. Finding an order by it does not establish that the person asking
     * is entitled to see it.
     *
     * @param string $orderId
     * @return static
     */
    public function byOrderId(string $orderId): static
    {
        $this->addCriteria(new Equals('order_id', $orderId));

        return $this;
    }

    /**
     * Filter by the key a URL names the order by. Like {@see byOrderId()},
     * finding the order is not permission to show it.
     *
     * @param string $uuid
     * @return static
     */
    public function byUuid(string $uuid): static
    {
        $this->addCriteria(new Equals('uuid', $uuid));

        return $this;
    }

    /**
     * Filter by the reference the payment provider knows the order as.
     *
     * @param string $paymentId
     * @return static
     */
    public function byPaymentId(string $paymentId): static
    {
        $this->addCriteria(new Equals('payment_id', $paymentId));

        return $this;
    }

    /**
     * Filter to one customer's orders.
     *
     * @param Customer $customer
     * @return static
     */
    public function forCustomer(Customer $customer): static
    {
        $this->addCriteria(new Equals('customer', $customer->id));

        return $this;
    }

    /**
     * An account's orders, in one query: an inner join through the account's
     * single `ecommerce_customer` row (UNIQUE on `user`, so the join cannot
     * fan out). Composes with the other scopes — a customer-facing history
     * is `forUser($id)->placed()`. See docs/orders.md.
     *
     * @param int $userId
     * @return static
     */
    public function forUser(int $userId): static
    {
        $this->useQueryBuilder(function (QueryBuilder $query): void {
            $query
                ->innerJoin('ecommerce_customer')
                ->on('ecommerce_customer.id', '=', 'ecommerce_order.customer');
        });

        $this->addCriteria(new Equals('ecommerce_customer.user', $userId));

        return $this;
    }

    /**
     * Only placed orders — canceled ones too, since they were placed. Every
     * list an admin or a customer sees should go through this: a draft is a
     * half-filled form, not an order, and must not show up anywhere an order
     * does. Spelled "not draft" rather than "= placed", as
     * {@see OrderState::placedSqlTest()} is: a word the package does not know
     * — a project's own — counts as placed, an empty column as a draft. See
     * docs/orders.md.
     *
     * @return static
     */
    public function placed(): static
    {
        $this->addCriteria(new NotIn('state', ['', OrderState::Draft->value]));

        return $this;
    }

    /**
     * Only drafts — what the reaper deletes, and nothing a list should show.
     * The word `draft` alone: an empty state reads as a draft, but may be a
     * real order a project has not fixed yet, and the reaper deletes.
     *
     * @return static
     */
    public function drafts(): static
    {
        $this->addCriteria(new Equals('state', OrderState::Draft->value));

        return $this;
    }

    /**
     * Orders not touched since a moment. A draft is touched on every
     * progressive save, so its own `updated` is its abandonment clock.
     *
     * @param int $timestamp Unix time; strictly before it matches.
     * @return static
     */
    public function updatedBefore(int $timestamp): static
    {
        $this->addCriteria(new LessThan('updated', $timestamp));

        return $this;
    }

    /**
     * Filter by payment status. A legacy order reads back as pending through
     * {@see Order::getPaymentStatus()} but its column holds '', so filtering
     * on {@see PaymentStatus::Pending} will not find it.
     *
     * @param PaymentStatus|string $status
     * @return static
     */
    public function withPaymentStatus(PaymentStatus|string $status): static
    {
        $this->addCriteria(
            new Equals(
                'payment_status',
                $status instanceof PaymentStatus ? $status->value : $status
            )
        );

        return $this;
    }

    /**
     * Orders in any of the given payment positions: canceled, else the
     * status, and for a paid order its balance, as
     * {@see Order::getPaymentPosition()} reads them. "Still to
     * pay" for a shop's desk is `withPaymentPosition(Open, BalanceDue)`. See
     * docs/orders.md#filtering-by-payment-position.
     *
     * @param PaymentPosition $position
     * @param PaymentPosition ...$more
     * @return static
     */
    public function withPaymentPosition(
        PaymentPosition $position,
        PaymentPosition ...$more
    ): static {
        $this->addCriteria(
            new PaymentPositionCriteria([$position, ...array_values($more)])
        );

        return $this;
    }

    /**
     * Orders that still owe money: a balance above zero. Whether only paid
     * orders count is the caller's to add ({@see withPaymentStatus()}) — a
     * pending order owes its whole total too. A canceled order never matches:
     * it owes nothing. See docs/payment.md#the-balance.
     *
     * @return static
     */
    public function owing(): static
    {
        $this->addCriteria(new GreaterThan('balance', 0));

        return $this;
    }

    /**
     * Orders whose balance was never written: rows from before the ledger
     * kept one. What `ecommerce:fill-order-balances` fills.
     *
     * @return static
     */
    public function withoutBalance(): static
    {
        $this->addCriteria(new IsNull('balance'));

        return $this;
    }

    /**
     * Orders the shop owes money back to: a balance below zero, more kept
     * than the total — it came down after payment, say, and nothing was
     * refunded or credited for it yet — or a canceled order still holding
     * money. Narrow to those with
     * `withPaymentPosition(PaymentPosition::Canceled)`, or to live paid
     * orders with `withPaymentPosition(PaymentPosition::ToGiveBack)`. See
     * docs/payment.md#a-canceled-order.
     *
     * @return static
     */
    public function toGiveBack(): static
    {
        $this->addCriteria(new LessThan('balance', 0));

        return $this;
    }
}
