<?php

declare(strict_types=1);

namespace Tnt\Ecommerce\Payment;

use dry\admin\component\EnumView;
use dry\i18n\Translator;
use Tnt\Ecommerce\Order\OrderState;
use Tnt\Ecommerce\Repository\PaymentPositionCriteria;

/**
 * Where an order's money stands for staff: canceled by the shop, whatever its
 * money; else its payment status, and for a paid order also its balance, which a change of the total moves while the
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
     * The shop canceled the order ({@see OrderState::Canceled}), paid or
     * not. It owes nothing; a balance below zero is money still to give
     * back.
     */
    case Canceled = 'canceled';

    /**
     * The position of a status and the stored balance, or Canceled for a
     * canceled order whatever both say. The state is required: a caller that
     * left it out would read a canceled order as paid. An order answers
     * {@see \Tnt\Ecommerce\Model\Order::getPaymentPosition()} itself. A paid
     * order with no balance (`null`) counts as paid.
     *
     * @param PaymentStatus $status
     * @param int|null $balance
     * @param OrderState $state
     * @return self
     */
    public static function of(
        PaymentStatus $status,
        ?int $balance,
        OrderState $state
    ): self {
        if ($state === OrderState::Canceled) {
            return self::Canceled;
        }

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
     * Orders in any of these positions as a WHERE test, `[sql, ...params]`
     * like dry's `sql_test`: what an {@see \Tnt\Ecommerce\Order\OrderStats} scope takes, or any
     * query of the shop's own. The same terms as
     * {@see \Tnt\Ecommerce\Repository\OrderRepository::withPaymentPosition()}.
     * No positions matches nothing.
     *
     * @param list<self> $positions
     * @param string|null $table The order table's name or alias, to qualify
     *                           the columns with
     * @return array<int, string|int>
     */
    public static function sqlTest(
        array $positions,
        ?string $table = null
    ): array {
        $terms = PaymentPositionCriteria::terms(
            $positions,
            $table === null ? '' : '`' . $table . '`.'
        );

        if ($terms === []) {
            return ['FALSE'];
        }

        $tests = [];
        $parameters = [];

        foreach ($terms as [$field, $operator, $value]) {
            $tests[] =
                $field->getValue() . ' ' . $operator . ' ' . $value->getValue();
            $parameters = [
                ...$parameters,
                ...$field->getBindings(),
                ...$value->getBindings(),
            ];
        }

        // The terms bind only the enums' values and 0.
        /** @var array<int, string|int> $parameters */
        return ['(' . implode(' OR ', $tests) . ')', ...$parameters];
    }

    /**
     * The backend's word for it. Canceled reads "Canceled by shop", apart
     * from the payment status `canceled` ("Payment canceled"), which reads
     * Not paid here.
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
            self::Open => 'Open',
            self::Paid => 'Paid',
            self::BalanceDue => 'Balance due',
            self::ToGiveBack => 'To give back',
            self::Refunded => 'Refunded',
            self::PartiallyRefunded => 'Partially refunded',
            self::NotPaid => 'Not paid',
            self::Canceled => 'Canceled by shop',
        };
    }

    /**
     * The key a project's translations word it under: `ecommerce_`, the
     * enum, and the value, as `ecommerce_payment_position_balance_due`.
     *
     * @return string
     */
    public function translationKey(): string
    {
        return 'ecommerce_payment_position_' . $this->value;
    }

    /**
     * The backend's label colour: settled, waiting on someone, gone, or
     * ended by the shop.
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
            self::Canceled => EnumView::STYLE_LABEL_ERROR,
        };
    }

    /**
     * `[value, label, style]` per position, as `EnumView` and dry's filters
     * take them.
     *
     * @param Translator|null $translator As {@see label()} takes it.
     * @return list<array{0: string, 1: string, 2: string}>
     */
    public static function options(?Translator $translator = null): array
    {
        return array_map(
            static fn(self $position): array => [
                $position->value,
                $position->label($translator),
                $position->style(),
            ],
            self::cases()
        );
    }
}
