<?php

declare(strict_types=1);

/*
 * sc-12708: "Cancel order" in a shop's own orders manager. It cancels
 * through the ledger and answers with a message, never an API error: the
 * record's header offers it on every order, so a refusal (already canceled,
 * a draft, a rule of the shop's) is a message too. It refunds nothing, and
 * says what was paid.
 *
 * Everything keeps to memory through InMemoryOrder and InMemoryPaymentLedger.
 */

use dry\admin\component\Conditional;
use dry\expr\Expr;
use dry\orm\action\Action;
use dry\orm\component\Link;
use Oak\Dispatcher\Dispatcher;
use Tests\Support\InMemoryOrder;
use Tests\Support\InMemoryPaymentLedger;
use Tnt\Ecommerce\Admin\CancelOrderAction;
use Tnt\Ecommerce\Events\Order\Canceled;
use Tnt\Ecommerce\Model\Order;
use Tnt\Ecommerce\Order\OrderState;
use Tnt\Ecommerce\Payment\EntryKind;
use Tnt\Ecommerce\Payment\Movement;
use Tnt\Ecommerce\Payment\PaymentRedirect;
use Tnt\Ecommerce\Payment\PaymentStatus;

/**
 * A placed €100 order 2600012 with one attempt started, paid in full when
 * asked, and its ledger; every Canceled counted into $canceled.
 *
 * @return array{InMemoryOrder, InMemoryPaymentLedger}
 */
function orderForCancelAction(bool $paid, int &$canceled = 0): array
{
    $dispatcher = new Dispatcher();
    $dispatcher->addListener(Canceled::class, function () use (
        &$canceled
    ): void {
        $canceled++;
    });

    $ledger = new InMemoryPaymentLedger($dispatcher);

    $order = new InMemoryOrder();
    $order->state = OrderState::Placed->value;
    $order->total = 10000;
    $order->save();
    $order->order_id = '2600012';

    $ledger->start(
        $order,
        'fake',
        new PaymentRedirect('tr_1', 'https://pay.example/tr_1')
    );

    if ($paid) {
        reportOn($ledger, $order, PaymentStatus::Paid, [
            new Movement(EntryKind::Captured, 'cap_1', 10000),
        ]);
    }

    return [$order, $ledger];
}

it('is a red-confirmed Cancel order in the edit header', function (): void {
    $action = new CancelOrderAction(
        new InMemoryPaymentLedger(new Dispatcher())
    );

    expect($action->id)->toBe('cancel');
    expect($action->icon)->toBe(Action::ICON_CANCEL);
    expect($action->show_in_edit_header)->toBeTrue();
    expect($action->confirm)->toMatchArray([
        'confirm_text' => 'Cancel order',
        'confirm_style' => 'error',
    ]);
});

it(
    'cancels a paid order and says the money was not refunded',
    function (): void {
        $canceled = 0;
        [$order, $ledger] = orderForCancelAction(true, $canceled);

        // dry hands the row to the action's callable.
        expect(
            (new CancelOrderAction($ledger))->get_row_json_data($order)
        )->toBe([
            'message' =>
                'Order 2600012 canceled. € 100,00 was paid and is not refunded: refund it at the provider or credit it.',
        ]);
        expect($order->getState())->toBe(OrderState::Canceled);
        expect($canceled)->toBe(1);
    }
);

it('cancels an unpaid order without a word about money', function (): void {
    [$order, $ledger] = orderForCancelAction(false);

    expect((new CancelOrderAction($ledger))->cancel($order))->toBe([
        'message' => 'Order 2600012 canceled.',
    ]);
    expect($order->getState())->toBe(OrderState::Canceled);
});

it('refuses an order already canceled', function (): void {
    $canceled = 0;
    [$order, $ledger] = orderForCancelAction(true, $canceled);
    $action = new CancelOrderAction($ledger);

    $action->cancel($order);

    expect($action->cancel($order))->toBe([
        'message' => 'Order 2600012 was not canceled: it already was.',
    ]);
    expect($canceled)->toBe(1);
});

it('refuses a draft', function (): void {
    $ledger = new InMemoryPaymentLedger(new Dispatcher());
    $draft = new InMemoryOrder();
    $draft->state = OrderState::Draft->value;
    $draft->save();

    expect((new CancelOrderAction($ledger))->cancel($draft))->toBe([
        'message' => 'Order #1 was not canceled: it is a draft, never placed.',
    ]);
    expect($draft->getState())->toBe(OrderState::Draft);
    expect($ledger->states)->toBe([]);
});

it('refuses what the shop\'s own rule refuses', function (): void {
    [$order, $ledger] = orderForCancelAction(true);
    $asked = [];

    $action = new CancelOrderAction($ledger, function (Order $order) use (
        &$asked
    ): string {
        $asked[] = $order;

        return 'a payment link is still out.';
    });

    expect($action->cancel($order))->toBe([
        'message' =>
            'Order 2600012 was not canceled: a payment link is still out.',
    ]);
    expect($asked)->toBe([$order]);
    expect($order->getState())->toBe(OrderState::Placed);
    expect($ledger->states)->toBe([]);
});

it('cancels what the shop\'s own rule lets go', function (): void {
    [$order, $ledger] = orderForCancelAction(false);

    $action = new CancelOrderAction(
        $ledger,
        static fn(Order $order): ?string => null
    );

    expect($action->cancel($order)['message'])->toBe('Order 2600012 canceled.');
    expect($order->getState())->toBe(OrderState::Canceled);
});

it('links itself in a row popout on orders not canceled', function (): void {
    $action = new CancelOrderAction(
        new InMemoryPaymentLedger(new Dispatcher())
    );

    $link = CancelOrderAction::link($action);

    expect($link)->toBeInstanceOf(Conditional::class);
    expect($link->branches)->toHaveCount(1);

    [$test, $components] = $link->branches[0];

    expect($test->get_json_data())->toBe(
        Expr::neq(Expr::field('state'), Expr::lit('canceled'))->get_json_data()
    );
    expect($components)->toHaveCount(1);
    $button = $components[0];
    assert($button instanceof Link);
    expect($button->action)->toBe($action);
});
