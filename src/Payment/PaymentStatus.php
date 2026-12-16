<?php

declare(strict_types=1);

namespace Tnt\Ecommerce\Payment;

use dry\admin\component\EnumView;
use dry\i18n\Translator;

/**
 * Where the money for an order stands — the payment's state, not a
 * fulfillment status. Derived from the payment ledger and written only by
 * {@see PaymentLedger}; also the word a gateway reports. See docs/payment.md.
 */
enum PaymentStatus: string
{
    /**
     * The order exists and the money has not arrived. Every order starts here.
     */
    case Pending = 'pending';

    /**
     * The money arrived.
     */
    case Paid = 'paid';

    /**
     * The attempt failed.
     */
    case Failed = 'failed';

    /**
     * The attempt was withdrawn by the shop or backed out of by the
     * customer.
     */
    case Canceled = 'canceled';

    /**
     * The payment window closed without payment.
     */
    case Expired = 'expired';

    /**
     * The money went back.
     */
    case Refunded = 'refunded';

    /**
     * Part of the money went back — a goodwill gesture, one returned line.
     * The order is still an order somebody paid for.
     */
    case PartiallyRefunded = 'partially_refunded';

    /**
     * The backend's word for it. Canceled reads "Payment canceled": the
     * payment was withdrawn by the shop or backed out of by the customer,
     * which is not the shop canceling the order
     * ({@see PaymentPosition::Canceled}).
     *
     * @param Translator|null $translator Answers {@see translationKey()}
     *                                   when it has it; else English.
     * @return string
     */
    public function label(?Translator $translator = null): string
    {
        if ($translator !== null && $translator->has($this->translationKey())) {
            return $translator->get($this->translationKey());
        }

        return match ($this) {
            self::Pending => 'Pending',
            self::Paid => 'Paid',
            self::Failed => 'Failed',
            self::Canceled => 'Payment canceled',
            self::Expired => 'Expired',
            self::Refunded => 'Refunded',
            self::PartiallyRefunded => 'Partially refunded',
        };
    }

    /**
     * The key a project's translations word it under: `ecommerce_`, the
     * enum, and the value, as `ecommerce_payment_status_paid`.
     *
     * @return string
     */
    public function translationKey(): string
    {
        return 'ecommerce_payment_status_' . $this->value;
    }

    /**
     * The backend's label colour: arrived, on its way, gone wrong, given
     * back, or come to nothing.
     *
     * @return string One of EnumView's `STYLE_LABEL_*`
     */
    public function style(): string
    {
        return match ($this) {
            self::Paid => EnumView::STYLE_LABEL_SUCCESS,
            self::Pending => EnumView::STYLE_LABEL_WARNING,
            self::Failed => EnumView::STYLE_LABEL_ERROR,
            self::Refunded,
            self::PartiallyRefunded
                => EnumView::STYLE_LABEL_DEFAULT,
            self::Canceled, self::Expired => EnumView::STYLE_LABEL_DISABLED,
        };
    }

    /**
     * `[value, label, style]` per status, as `EnumView` and dry's filters
     * take them.
     *
     * @param Translator|null $translator As {@see label()} takes it.
     * @return list<array{0: string, 1: string, 2: string}>
     */
    public static function options(?Translator $translator = null): array
    {
        return array_map(
            static fn(self $status): array => [
                $status->value,
                $status->label($translator),
                $status->style(),
            ],
            self::cases()
        );
    }

    /**
     * Whether the payment came to nothing: failed, canceled or expired. No
     * money arrived on it.
     *
     * @return bool
     */
    public function cameToNothing(): bool
    {
        return match ($this) {
            self::Failed, self::Canceled, self::Expired => true,
            default => false,
        };
    }

    /**
     * Whether the money arrived: paid, and still so once part or all of it
     * went back.
     *
     * @return bool
     */
    public function moneyArrived(): bool
    {
        return match ($this) {
            self::Paid, self::PartiallyRefunded, self::Refunded => true,
            default => false,
        };
    }
}
