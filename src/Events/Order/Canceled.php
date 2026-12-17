<?php

namespace Tnt\Ecommerce\Events\Order;

use Tnt\Ecommerce\Contracts\OrderInterface;

/**
 * The shop canceled a placed order ({@see \Tnt\Ecommerce\Payment\PaymentLedger::cancel()}).
 * Dispatched once, by the call that canceled it; not the customer's canceled
 * payment, which is {@see PaymentCanceled}.
 */
class Canceled extends OrderEvent
{
    private ?string $reason;

    private ?string $by;

    private ?int $canceledAt;

    /**
     * @param OrderInterface $order
     * @param string|null $reason Why, in the shop's own words.
     * @param string|null $by Who, as free text, e.g. "Jan (admin)".
     * @param int|null $canceledAt When (unix time), as `canceled_at` holds it.
     */
    public function __construct(
        OrderInterface $order,
        ?string $reason = null,
        ?string $by = null,
        ?int $canceledAt = null
    ) {
        parent::__construct($order);
        $this->reason = $reason;
        $this->by = $by;
        $this->canceledAt = $canceledAt;
    }

    /**
     * @return string|null
     */
    public function getReason(): ?string
    {
        return $this->reason;
    }

    /**
     * @return string|null
     */
    public function getBy(): ?string
    {
        return $this->by;
    }

    /**
     * When it was canceled (unix time).
     *
     * @return int|null
     */
    public function getCanceledAt(): ?int
    {
        return $this->canceledAt;
    }
}
