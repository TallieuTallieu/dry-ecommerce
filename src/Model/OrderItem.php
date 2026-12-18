<?php

namespace Tnt\Ecommerce\Model;

use dry\orm\Model;
use InvalidArgumentException;
use Tnt\Ecommerce\Cart\LineOptions;
use Tnt\Ecommerce\Cart\Variant;
use Tnt\Ecommerce\Clock\Clock;
use Tnt\Ecommerce\Contracts\BuyableInterface;
use Tnt\Ecommerce\Contracts\OrderItemInterface;
use Tnt\Ecommerce\Contracts\VariantInterface;

/**
 * One line of a placed order, as stored in `ecommerce_order_item`.
 *
 * The price is the frozen line total from the cart, in cents, not the
 * buyable's current price. The options are frozen the same way: the canonical
 * JSON the cart line was keyed on, copied at checkout by
 * {@see Order::add()}, or NULL for a line placed without any.
 *
 * @property int|null $id
 * @property int $created
 * @property int $updated
 * @property Order|null $order
 * @property int $item_id
 * @property string $item_class
 * @property int $price
 * @property int $quantity
 * @property string|null $options
 * @property string|null $variant
 * @property string|null $variant_title
 * @property int|float|string|null $vat_percentage
 * @property int|string|null $reduction
 * @property string|null $title
 * @property OrderItem|null $parent
 */
class OrderItem extends Model implements OrderItemInterface
{
    const TABLE = 'ecommerce_order_item';

    /**
     * @var array<string, string>
     */
    public static $special_fields = [
        'order' => Order::class,
        'parent' => self::class,
    ];

    /**
     * The buyable this line points at, once something has asked for it.
     *
     * @see getBuyable()
     */
    private ?BuyableInterface $buyable = null;

    /**
     * @return int
     */
    public function getQuantity(): int
    {
        return $this->quantity;
    }

    /**
     * The line total frozen at checkout, in cents — repricing the product
     * does not restate this line.
     *
     * @return int
     */
    public function getPrice(): int
    {
        return $this->price;
    }

    /**
     * The choices this line was placed with — the order's own frozen copy;
     * [] for a NULL column.
     *
     * @return array<array-key, mixed>
     */
    public function getOptions(): array
    {
        return LineOptions::decode($this->options);
    }

    /**
     * The tax rate this line was sold at, as a percentage — frozen like the
     * price, so a rate changed on the product later does not restate it. Null
     * for a buyable that carries no tax, and for a line placed before the
     * column existed.
     *
     * @return float|null
     */
    public function getVatPercentage(): ?float
    {
        // The DECIMAL column reads back as a string: '21.0000'.
        return $this->vat_percentage === null
            ? null
            : (float) $this->vat_percentage;
    }

    /**
     * This line's share of the order's reduction, in cents — frozen at
     * placement; the shares of an order's lines add up to its reduction less
     * what came off delivery. Null for a line placed before it was recorded,
     * until `ecommerce:fill-order-line-figures` runs. See docs/orders.md.
     *
     * @return int|null
     */
    public function getReduction(): ?int
    {
        return $this->reduction === null ? null : (int) $this->reduction;
    }

    /**
     * The buyable's title as it was sold — frozen at placement, so renaming
     * the product later does not rename the line. Null for a line placed
     * before it was recorded, until `ecommerce:fill-order-line-figures`
     * runs; {@see getBuyable()} reads the live one.
     *
     * @return string|null
     */
    public function getTitle(): ?string
    {
        return $this->title;
    }

    /**
     * The order's own copy, built from its columns: the unit price is the
     * frozen line total over the quantity — exact, as the line total is
     * their product. The title is '' for a variant withdrawn before
     * checkout.
     *
     * @return VariantInterface|null
     */
    public function getVariant(): ?VariantInterface
    {
        if ($this->variant === null) {
            return null;
        }

        return new Variant(
            $this->variant,
            $this->variant_title ?? '',
            $this->quantity > 0 ? intdiv($this->price, $this->quantity) : null
        );
    }

    /**
     * The line this one hangs off, as the cart had it at checkout, or null.
     *
     * @return OrderItemInterface|null
     */
    public function getParent(): ?OrderItemInterface
    {
        return $this->parent;
    }

    /**
     * The parent line's id, or null — read off the column, so the parent row
     * is not loaded.
     *
     * @return int|null
     */
    public function getParentId(): ?int
    {
        $raw = $this[static::get_table() . '.parent'] ?? null;

        if ($raw instanceof Model) {
            return $raw->id;
        }

        return is_numeric($raw) ? (int) $raw : null;
    }

    /**
     * Point this line at its parent. Deliberately not on
     * {@see OrderItemInterface}, which is a read-only view of a frozen line:
     * the only caller is {@see Order::copyLines()}, copying the cart's link
     * once every line has a row.
     *
     * @param OrderItem|null $parent
     * @return void
     */
    public function setParent(?OrderItem $parent): void
    {
        $this->parent = $parent;
        $this->save();
    }

    /**
     * Set the quantity of a line on a placed order. The frozen price scales
     * with it, rounded half away from zero; its share of the reduction
     * scales too when the order took a percentage coupon
     * ({@see Order::getDiscountPercentage()}), else it is kept, held to the
     * new price. Refused as any edit is ({@see Order::editRefusal()}); count
     * the money again with
     * {@see \Tnt\Ecommerce\Payment\PaymentLedger::retotal()} after. Not on
     * {@see OrderItemInterface}, a read-only view. See
     * docs/orders.md#editing-a-placed-order.
     *
     * @param int $quantity
     * @return void
     *
     * @throws InvalidArgumentException For a quantity below 1.
     * @throws \LogicException What {@see Order::editRefusal()} answers.
     */
    public function setQuantity(int $quantity): void
    {
        if ($quantity < 1) {
            throw new InvalidArgumentException(
                sprintf('A line\'s quantity is at least 1, not %d.', $quantity)
            );
        }

        $order = $this->order;
        $refusal = $order?->editRefusal();

        if ($refusal !== null) {
            throw $refusal;
        }

        $old = max(1, (int) $this->quantity);
        $price = self::scaled((int) $this->price, $quantity, $old);
        $share = $this->getReduction();

        if ($share !== null) {
            if ($order?->getDiscountPercentage() !== null) {
                $share = self::scaled($share, $quantity, $old);
            }

            $share = min($share, max(0, $price));
        }

        $this->quantity = $quantity;
        $this->price = $price;
        $this->reduction = $share;
        $this->updated = Clock::time();
        $this->save();
    }

    /**
     * An amount for $old scaled to $quantity, rounded half away from zero.
     *
     * @param int $amount In cents.
     * @param int $quantity
     * @param int $old At least 1.
     * @return int
     */
    private static function scaled(int $amount, int $quantity, int $old): int
    {
        return (int) round(($amount * $quantity) / $old);
    }

    /**
     * The buyable this line points at, loaded once and memoised, as on
     * {@see CartItem::getBuyable()}.
     *
     * @return BuyableInterface
     */
    public function getBuyable(): BuyableInterface
    {
        if ($this->buyable !== null) {
            return $this->buyable;
        }

        /** @var class-string<Model&BuyableInterface> $item_class */
        $item_class = $this->item_class;

        return $this->buyable = $item_class::load($this->item_id);
    }
}
