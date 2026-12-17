<?php

declare(strict_types=1);

namespace Tnt\Ecommerce\Contracts;

use Tnt\Ecommerce\Model\DiscountCode;

/**
 * A cart storage with a slot for a voucher's code, beside the discount's: a
 * voucher pays, it takes nothing off, so a cart holds one of each. Optional
 * beside {@see CartStorageInterface}; a cart whose storage lacks it throws a
 * \LogicException for a voucher's code, from applyCode() and addDiscount().
 * See docs/discounts.md#vouchers.
 */
interface HoldsVoucherInterface
{
    /**
     * The voucher's code on the cart, if any — whether it still pays is the
     * cart's judgement, not the storage's.
     *
     * @return DiscountCode|null
     */
    public function getVoucher(): ?DiscountCode;

    /**
     * @param DiscountCode|null $voucher
     * @return void
     */
    public function setVoucher(?DiscountCode $voucher): void;
}
