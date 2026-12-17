<?php

declare(strict_types=1);

namespace Tests\Support;

use Tnt\Ecommerce\Cart\InMemoryCartStorage;
use Tnt\Ecommerce\Contracts\BuyableInterface;
use Tnt\Ecommerce\Contracts\CartItemInterface;
use Tnt\Ecommerce\Contracts\CartStorageInterface;
use Tnt\Ecommerce\Model\DiscountCode;

/**
 * A shop's own storage from before vouchers: the whole storage contract,
 * kept in an {@see InMemoryCartStorage}, and no slot for a voucher.
 */
final class NoVoucherCartStorage implements CartStorageInterface
{
    private InMemoryCartStorage $memory;

    public function __construct()
    {
        $this->memory = new InMemoryCartStorage();
    }

    public function items(): array
    {
        return $this->memory->items();
    }

    public function add(
        BuyableInterface $buyable,
        int $quantity = 1,
        array $options = [],
        ?CartItemInterface $parent = null,
        ?string $variant = null
    ): void {
        $this->memory->add($buyable, $quantity, $options, $parent, $variant);
    }

    public function childrenOf(CartItemInterface $parent): array
    {
        return $this->memory->childrenOf($parent);
    }

    public function quantityOf(BuyableInterface $buyable): int
    {
        return $this->memory->quantityOf($buyable);
    }

    public function remove(BuyableInterface $buyable): void
    {
        $this->memory->remove($buyable);
    }

    public function updateQuantity(string $itemId, int $quantity): void
    {
        $this->memory->updateQuantity($itemId, $quantity);
    }

    public function removeItem(string $itemId): void
    {
        $this->memory->removeItem($itemId);
    }

    public function clear(): void
    {
        $this->memory->clear();
    }

    public function getFulfillmentId(): string|int|null
    {
        return $this->memory->getFulfillmentId();
    }

    public function setFulfillmentId(string|int|null $id): void
    {
        $this->memory->setFulfillmentId($id);
    }

    public function getDiscount(): ?DiscountCode
    {
        return $this->memory->getDiscount();
    }

    public function setDiscount(?DiscountCode $discount): void
    {
        $this->memory->setDiscount($discount);
    }

    public function getOrderId(): ?int
    {
        return $this->memory->getOrderId();
    }

    public function setOrderId(?int $id): void
    {
        $this->memory->setOrderId($id);
    }

    public function claimOrderId(int $orderId, ?int $expected): ?int
    {
        return $this->memory->claimOrderId($orderId, $expected);
    }

    public function getFulfillmentAttributes(): array
    {
        return $this->memory->getFulfillmentAttributes();
    }

    public function setFulfillmentAttributes(array $attributes): void
    {
        $this->memory->setFulfillmentAttributes($attributes);
    }
}
