<?php

namespace Tnt\Ecommerce\Contracts;

use Tnt\Ecommerce\Model\DiscountCode;

/**
 * Holds the cart the current visitor is working in — the single boundary
 * between the cart's arithmetic and the session plus database. The shipped
 * default is {@see \Tnt\Ecommerce\Cart\SessionCartStorage}.
 */
interface CartStorageInterface
{
    /**
     * The lines currently in the cart.
     *
     * @return array<int, CartItemInterface>
     */
    public function items(): array;

    /**
     * Put a buyable in the cart, merging into an existing line for the same
     * buyable *with the same options* — compared in canonical form
     * ({@see \Tnt\Ecommerce\Cart\LineOptions}).
     *
     * @param BuyableInterface $buyable
     * @param int $quantity
     * @param array<array-key, mixed> $options
     * @param CartItemInterface|null $parent The line this one hangs off, and
     *                                       the rest of the merge key: the
     *                                       same buyable under two parents is
     *                                       two lines.
     * @param string|null $variant The id of the variant the line holds, or
     *                             null. Part of the merge key: two variants
     *                             are two lines. Already checked against the
     *                             buyable by the cart. See docs/variants.md.
     * @return void
     */
    public function add(
        BuyableInterface $buyable,
        int $quantity = 1,
        array $options = [],
        ?CartItemInterface $parent = null,
        ?string $variant = null
    ): void;

    /**
     * The lines hanging off one line, oldest first, or [] — a deposit under
     * its crate. Removing a line removes these with it.
     *
     * @param CartItemInterface $parent
     * @return array<int, CartItemInterface>
     */
    public function childrenOf(CartItemInterface $parent): array;

    /**
     * How many of one buyable the cart holds, summed across every
     * option-variant of it, or 0 — this feeds {@see CartInterface::canAdd()},
     * and stock counts the buyable, not the selection.
     *
     * @param BuyableInterface $buyable
     * @return int
     */
    public function quantityOf(BuyableInterface $buyable): int;

    /**
     * Take a buyable out of the cart entirely — every option-variant of it.
     * One line is what {@see removeItem()} is for.
     *
     * @param BuyableInterface $buyable
     * @return void
     */
    public function remove(BuyableInterface $buyable): void;

    /**
     * Set one line to a quantity, by the line's own id. Zero or less removes
     * the line; an id this cart does not hold is a no-op.
     *
     * @param string $itemId
     * @param int $quantity
     * @return void
     */
    public function updateQuantity(string $itemId, int $quantity): void;

    /**
     * Take one line out of the cart, by the line's own id. An unknown id is a
     * no-op.
     *
     * @param string $itemId
     * @return void
     */
    public function removeItem(string $itemId): void;

    /**
     * Discard the cart. The next read starts a fresh, empty one.
     *
     * @return void
     */
    public function clear(): void;

    /**
     * The id of the chosen fulfillment method, or null when none is chosen.
     *
     * @return string|int|null
     */
    public function getFulfillmentId(): string|int|null;

    /**
     * @param string|int|null $id
     * @return void
     */
    public function setFulfillmentId(string|int|null $id): void;

    /**
     * The discount code applied to the cart, if any — whether it is still
     * redeemable is the cart's judgement, not the storage's.
     *
     * @return DiscountCode|null
     */
    public function getDiscount(): ?DiscountCode;

    /**
     * @param DiscountCode|null $discount
     * @return void
     */
    public function setDiscount(?DiscountCode $discount): void;

    /**
     * The order this cart is (or became) — the cart→order link. Written by
     * the package at placement; a project MAY write it earlier, at draft
     * creation. Null while the cart has led to nothing. See docs/cart.md.
     *
     * @return int|null
     */
    public function getOrderId(): ?int;

    /**
     * Point the cart at an order. Writing with no cart yet creates one, the
     * same rule as {@see add()}.
     *
     * @param int|null $id
     * @return void
     */
    public function setOrderId(?int $id): void;

    /**
     * Point the cart at an order only if it still points where the caller
     * last read — compare and set, so of two requests placing the same cart
     * one links its order and the other sees which order won. With no cart
     * yet nothing is claimed and null comes back.
     *
     * @param int $orderId
     * @param int|null $expected The order the caller read the cart pointing
     *                           at; null for none.
     * @return int|null The order the cart points at now.
     */
    public function claimOrderId(int $orderId, ?int $expected): ?int;

    /**
     * The fulfillment attributes collected for this cart — a delivery date, a
     * timeslot — as one bag. Empty when there is no cart or nothing was set.
     *
     * @return array<string, mixed>
     */
    public function getFulfillmentAttributes(): array;

    /**
     * Replace the whole bag. Writing with no cart yet creates one, the same
     * rule as {@see add()}.
     *
     * @param array<string, mixed> $attributes
     * @return void
     */
    public function setFulfillmentAttributes(array $attributes): void;
}
