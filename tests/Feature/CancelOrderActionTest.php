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
 * sc-12908: it cancels under the order lock, on the copy read under it;
 * RecordingOrderLock stands in for the lock's statements.
 */

use dry\admin\component\Conditional;
use dry\expr\Expr;
use dry\orm\action\Action;
use dry\orm\component\Link;
use Oak\Container\Container;
use Oak\Contracts\Container\ContainerInterface;
use Oak\Dispatcher\Dispatcher;
use Oak\Facade;
use Tests\Support\InMemoryOrder;
use Tests\Support\InMemoryPaymentLedger;
use Tests\Support\RecordingOrderLock;
use Tnt\Ecommerce\Admin\CancelOrderAction;
use Tnt\Ecommerce\Events\Order\Canceled;
use Tnt\Ecommerce\Model\Order;
use Tnt\Ecommerce\Order\OrderLock;
use Tnt\Ecommerce\Order\OrderState;
use Tnt\Ecommerce\Payment\EntryKind;
use Tnt\Ecommerce\Payment\Movement;
use Tnt\Ecommerce\Payment\PaymentRedirect;
use Tnt\Ecommerce\Payment\PaymentStatus;

/**
 * A placed €100 order 2600012 with one attempt started, paid in full when
 * asked, and its ledger; every Canceled counted into $canceled, and
 * handed to $onCanceled when given.
 *
 * @param (callable(): void)|null $onCanceled
 * @return array{InMemoryOrder, InMemoryPaymentLedger}
 */
function orderForCancelAction(
    bool $paid,
    int &$canceled = 0,
    ?callable $onCanceled = null
): array {
    $dispatcher = new Dispatcher();
    $dispatcher->addListener(Canceled::class, function () use (
        &$canceled,
        $onCanceled
    ): void {
        $canceled++;

        if ($onCanceled !== null) {
            $onCanceled();
        }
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

it('cancels inside the lock, on the copy read under it', function (): void {
    $lock = new RecordingOrderLock();
    $canceled = 0;
    [$order, $ledger] = orderForCancelAction(false, $canceled, function () use (
        $lock
    ): void {
        $lock->note('Canceled');
    });
    $lock->orders[(int) $order->id] = $order;

    // The copy dry loaded, before the lock.
    $loaded = new InMemoryOrder();
    $loaded->id = $order->id;
    $loaded->order_id = '2600012';
    $loaded->state = OrderState::Placed->value;

    $action = new CancelOrderAction($ledger, null, $lock);

    expect($action->cancel($loaded))->toBe([
        'message' => 'Order 2600012 canceled.',
    ]);
    expect($lock->calls)->toBe([
        'isolate',
        'begin',
        'lock 1',
        'Canceled',
        'commit',
    ]);
    expect($lock->classes)->toBe([InMemoryOrder::class]);
    expect($order->getState())->toBe(OrderState::Canceled);
    expect($loaded->getState())->toBe(OrderState::Placed);
});

it(
    'reports the money a webhook brought in while the page was open',
    function (): void {
        $lock = new RecordingOrderLock();
        [$order, $ledger] = orderForCancelAction(true);
        $lock->orders[(int) $order->id] = $order;

        // Loaded unpaid; the webhook has paid it since.
        $loaded = new InMemoryOrder();
        $loaded->id = $order->id;
        $loaded->order_id = '2600012';
        $loaded->state = OrderState::Placed->value;

        $asked = [];
        $action = new CancelOrderAction(
            $ledger,
            function (Order $order) use (&$asked): ?string {
                $asked[] = $order;

                return null;
            },
            $lock
        );

        expect($action->cancel($loaded))->toBe([
            'message' =>
                'Order 2600012 canceled. € 100,00 was paid and is not refunded: refund it at the provider or credit it.',
        ]);
        expect($asked)->toBe([$order]);
    }
);

it('refuses under the lock what the locked copy says', function (): void {
    $lock = new RecordingOrderLock();
    [$order, $ledger] = orderForCancelAction(false);
    $ledger->cancel($order);
    $lock->orders[(int) $order->id] = $order;

    // Loaded before another request canceled it.
    $loaded = new InMemoryOrder();
    $loaded->id = $order->id;
    $loaded->order_id = '2600012';
    $loaded->state = OrderState::Placed->value;

    expect(
        (new CancelOrderAction($ledger, null, $lock))->cancel($loaded)
    )->toBe([
        'message' => 'Order 2600012 was not canceled: it already was.',
    ]);
    expect($lock->calls)->toBe(['isolate', 'begin', 'lock 1', 'commit']);
});

it('takes the booted app\'s lock when given none', function (): void {
    $lock = new RecordingOrderLock();
    [$order, $ledger] = orderForCancelAction(false);
    $lock->orders[(int) $order->id] = $order;

    $app = new Container();
    $app->instance(ContainerInterface::class, $app);
    $app->instance(OrderLock::class, $lock);
    Facade::setContainer($app);

    (new CancelOrderAction($ledger))->cancel($order);

    expect($lock->calls)->toBe(['isolate', 'begin', 'lock 1', 'commit']);
    expect($order->getState())->toBe(OrderState::Canceled);
});

it('runs unlocked where no app bound a lock', function (): void {
    [$order, $ledger] = orderForCancelAction(false);

    expect(
        (new ReflectionProperty(CancelOrderAction::class, 'lock'))->getValue(
            new CancelOrderAction($ledger)
        )
    )->toBeNull();
});
