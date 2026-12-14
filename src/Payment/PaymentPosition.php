<?php

declare(strict_types=1);

namespace Tnt\Ecommerce\Payment;

use dry\admin\component\EnumView;

/**
 * Where an order's money stands for staff: its payment status, and for a
 * paid order also its balance, which a change of the total moves while the
 * status stays paid. A partially refunded order does not read the balance: a
 * refund on an unchanged total raises it, so it would read as owing when
 * nothing is. See docs/payment.md#where-the-money-stands.
 */
enum PaymentPosition: string
{
    /** Nothing paid yet, or a payment on its way. */
    case Open = 'open';

    /** Paid, and the money kept is the total. */
    case Paid = 'paid';

    /** Paid, and the total rose since: the balance is still to come in. */
    case BalanceDue = 'balance_due';

    /** Paid, and the total came down since: the balance is to give back. */
    case ToGiveBack = 'to_give_back';

    case Refunded = 'refunded';

    case PartiallyRefunded = 'partially_refunded';

    /** The payment came to nothing: failed, canceled or expired. */
    case NotPaid = 'not_paid';

    /**
     * The position of a status and the stored balance. A paid order whose
     * balance the ledger never wrote (`null`) counts as paid, as the
     * repository's filter counts it.
     *
     * @param PaymentStatus $status
     * @param int|null $balance
     * @return self
     */
    public static function of(PaymentStatus $status, ?int $balance): self
    {
        return match ($status) {
            PaymentStatus::Pending => self::Open,
            PaymentStatus::Paid => match (true) {
                $balance > 0 => self::BalanceDue,
                $balance < 0 => self::ToGiveBack,
                default => self::Paid,
            },
            PaymentStatus::Refunded => self::Refunded,
            PaymentStatus::PartiallyRefunded => self::PartiallyRefunded,
            PaymentStatus::Failed,
            PaymentStatus::Canceled,
            PaymentStatus::Expired
                => self::NotPaid,
        };
    }

    /**
     * The backend's word for it.
     *
     * @return string
     */
    public function label(): string
    {
        return match ($this) {
            self::Open => 'Open',
            self::Paid => 'Paid',
            self::BalanceDue => 'Balance due',
            self::ToGiveBack => 'To give back',
            self::Refunded => 'Refunded',
            self::PartiallyRefunded => 'Partially refunded',
            self::NotPaid => 'Not paid',
        };
    }

    /**
     * The backend's label colour: settled, waiting on someone, or gone.
     *
     * @return string One of EnumView's `STYLE_LABEL_*`
     */
    public function style(): string
    {
        return match ($this) {
            self::Paid => EnumView::STYLE_LABEL_SUCCESS,
            self::Open,
            self::BalanceDue,
            self::ToGiveBack
                => EnumView::STYLE_LABEL_WARNING,
            self::Refunded,
            self::PartiallyRefunded
                => EnumView::STYLE_LABEL_DEFAULT,
            self::NotPaid => EnumView::STYLE_LABEL_DISABLED,
        };
    }

    /**
     * `[value, label, style]` per position, as `EnumView` and dry's filters
     * take them.
     *
     * @return list<array{0: string, 1: string, 2: string}>
     */
    public static function options(): array
    {
        return array_map(
            static fn(self $position): array => [
                $position->value,
                $position->label(),
                $position->style(),
            ],
            self::cases()
        );
    }
}
