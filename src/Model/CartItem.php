<?php

namespace Tnt\Ecommerce\Model;

use dry\orm\Model;
use Tnt\Ecommerce\Cart\LineOptions;
use Tnt\Ecommerce\Cart\Variants;
use Tnt\Ecommerce\Clock\Clock;
use Tnt\Ecommerce\Contracts\BuyableInterface;
use Tnt\Ecommerce\Contracts\CartItemInterface;
use Tnt\Ecommerce\Contracts\VariantInterface;
use Tnt\Ecommerce\Money;

/**
 * One line of a cart, as stored in `ecommerce_cart_item`. The buyable is
 * referenced by class name plus id; `options` holds the line's choices as
 * {@see LineOptions} canonical JSON (NULL for none) and `variant` the id of
 * the variant it holds (NULL for none); both are part of the merge key.
 *
 * @property int|null $id
 * @property int $created
 * @property int $updated
 * @property Cart|null $cart
 * @property int $item_id
 * @property string $item_class
 * @property int $quantity
 * @property string|null $options
 * @property string|null $variant
 * @property CartItem|null $parent
 */
class CartItem extends Model implements CartItemInterface
{
    const TABLE = 'ecommerce_cart_item';

    /**
     * @var array<string, string>
     */
    public static $special_fields = [
        'cart' => Cart::class,
        'parent' => self::class,
    ];

    /**
     * The buyable this line points at, once something has asked for it.
     *
     * @see getBuyable()
     */
    private ?BuyableInterface $buyable = null;

    /**
     * @return string
     */
    public function getId(): string
    {
        return (string) $this->id;
    }

    /**
     * @param BuyableInterface $buyable
     * @return mixed|void
     */
    public function setBuyable(BuyableInterface $buyable)
    {
        $this->item_class = get_class($buyable);
        $this->item_id = (int) $buyable->getId();
        $this->buyable = $buyable;
    }

    /**
     * The buyable this line points at, loaded once and memoised for the life
     * of this object — without the memo every title/description/price read
     * costs a query.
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

    /**
     * @return string
     */
    public function getTitle(): string
    {
        return $this->getBuyable()->getTitle();
    }

    /**
     * @return string
     */
    public function getDescription(): string
    {
        return $this->getBuyable()->getDescription();
    }

    /**
     * The line total, in cents.
     *
     * @return int
     */
    public function getPrice(): int
    {
        return Money::lineTotal(
            Variants::unitPrice($this->getBuyable(), $this->getVariant()),
            $this->getQuantity()
        );
    }

    /**
     * @return int
     */
    public function getQuantity(): int
    {
        return $this->quantity;
    }

    /**
     * @param int $quantity
     * @return mixed|void
     */
    public function setQuantity(int $quantity)
    {
        $this->quantity = $quantity;
        $this->updated = Clock::time();
        $this->save();
    }

    /**
     * The choices this line was added with, decoded off the row; [] for a
     * NULL column.
     *
     * @return array<array-key, mixed>
     */
    public function getOptions(): array
    {
        return LineOptions::decode($this->options);
    }

    /**
     * @return VariantInterface|null
     */
    public function getVariant(): ?VariantInterface
    {
        return Variants::of($this->getBuyable(), $this->getVariantId());
    }

    /**
     * @return string|null
     */
    public function getVariantId(): ?string
    {
        return $this->variant;
    }

    /**
     * The line this one hangs off, or null.
     *
     * @return CartItemInterface|null
     */
    public function getParent(): ?CartItemInterface
    {
        return $this->parent;
    }

    /**
     * Does not save — {@see \Tnt\Ecommerce\Cart\DatabaseCartStorage::add()}
     * sets this on a line it is about to write, and saving twice would show
     * the row without its parent in between.
     *
     * Refuses a parent from another storage rather than dropping it: a row can
     * only point at a row, and a link that went missing quietly would show up
     * as a basket rendering a deposit with nothing under it.
     *
     * @param CartItemInterface|null $parent
     * @return void
     *
     * @throws \InvalidArgumentException If the parent is not a row of this
     *                                   table.
     */
    public function setParent(?CartItemInterface $parent): void
    {
        if ($parent !== null && !($parent instanceof self)) {
            throw new \InvalidArgumentException(
                'A cart row can only hang off another cart row, not a ' .
                    get_class($parent) .
                    '.'
            );
        }

        $this->parent = $parent;
    }
}
