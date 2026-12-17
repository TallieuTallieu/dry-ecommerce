<?php

declare(strict_types=1);

namespace Tnt\Ecommerce\Admin;

use dry\admin\component\Conditional;
use dry\expr\Expr;
use dry\orm\action\Execute;
use Tnt\Ecommerce\Model\Order;
use Tnt\Ecommerce\Money;
use Tnt\Ecommerce\NotPlaced;
use Tnt\Ecommerce\Order\OrderState;
use Tnt\Ecommerce\Payment\PaymentLedger;

/**
 * "Cancel order", after a red confirm: {@see PaymentLedger::cancel()}. Refunds
 * nothing; the answer says what was paid. A refusal is a message too, never
 * an API error: the record's header offers the action on every order. The
 * package has no Orders screen, so a shop adds it to its own. See
 * docs/admin.md#cancel-order.
 *
 * ```php
 * $this->actions[] = $cancel = new CancelOrderAction($ledger);
 * // In the list (a row popout, say), on orders not canceled yet:
 * $this->index->add_component(CancelOrderAction::link($cancel));
 * ```
 */
class CancelOrderAction extends Execute
{
    private PaymentLedger $ledger;

    /** @var (callable(Order): ?string)|null */
    private $refuse;

    /**
     * @param PaymentLedger $ledger
     * @param (callable(Order): ?string)|null $refuse The shop's own rules:
     *        why an order may not be canceled, as the end of "Order X was
     *        not canceled: …", or null to let it go ahead.
     */
    public function __construct(PaymentLedger $ledger, ?callable $refuse = null)
    {
        $this->ledger = $ledger;
        $this->refuse = $refuse;

        parent::__construct($this->cancel(...), [
            'id' => 'cancel',
            'title' => 'Cancel order',
            'link_text' => 'Cancel order',
            'tooltip' => 'Cancel this order',
            'icon' => self::ICON_CANCEL,
            // Confirm.js options, as dry's own Delete passes them; its other
            // button stays "Cancel", which there means "don't".
            'confirm' => [
                'title' => 'Cancel this order?',
                'text' =>
                    'It owes nothing from then on. This cannot be undone. The payment is not refunded: refund it at the provider or credit it.',
                'confirm_text' => 'Cancel order',
                'confirm_style' => 'error',
            ],
            'show_in_edit_header' => true,
        ]);
    }

    /**
     * Cancel the order and say so, with the money it kept; or say why not:
     * already canceled, the shop's own rule, or a draft.
     *
     * @param Order $order
     * @return array{message: string}
     */
    public function cancel(Order $order): array
    {
        $refusal =
            $order->getState() === OrderState::Canceled
                ? 'it already was.'
                : ($this->refuse === null
                    ? null
                    : ($this->refuse)($order));

        if ($refusal === null) {
            try {
                if (!$this->ledger->cancel($order)) {
                    // Canceled meanwhile, by another request.
                    $refusal = 'it already was.';
                }
            } catch (NotPlaced) {
                $refusal = 'it is a draft, never placed.';
            }
        }

        if ($refusal !== null) {
            return [
                'message' => sprintf(
                    'Order %s was not canceled: %s',
                    self::name($order),
                    $refusal
                ),
            ];
        }

        $kept = $order->getNet();

        return [
            'message' =>
                sprintf('Order %s canceled.', self::name($order)) .
                ($kept > 0
                    ? sprintf(
                        ' %s was paid and is not refunded: refund it at the provider or credit it.',
                        Money::format($kept)
                    )
                    : ''),
        ];
    }

    /**
     * The action's link for a row popout, on orders not canceled yet.
     *
     * @param self $action
     * @return Conditional
     */
    public static function link(self $action): Conditional
    {
        return Conditional::create()->add(
            Expr::neq(
                Expr::field('state'),
                Expr::lit(OrderState::Canceled->value)
            ),
            [$action->create_link()]
        );
    }

    /**
     * The order's public reference, or its row id before it has one.
     *
     * @param Order $order
     * @return string
     */
    private static function name(Order $order): string
    {
        $reference = $order->order_id;

        return $reference === null || $reference === ''
            ? '#' . $order->id
            : $reference;
    }
}
