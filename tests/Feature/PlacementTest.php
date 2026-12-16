<?php

declare(strict_types=1);

/*
 * Placing without a redirect: the same placement as place(), handed back as
 * a Placement — the order, what pay() answered and where the visitor goes —
 * so the caller commits before it sends the visitor on. place() keeps
 * redirecting exactly as it did.
 */

use Oak\Dispatcher\Dispatcher;
use Tests\Support\FakeBuyable;
use Tests\Support\FakePayment;
use Tests\Support\FakeRedirector;
use Tests\Support\InMemoryOrder;
use Tests\Support\InMemoryOrderCart;
use Tests\Support\InMemoryPaymentLedger;
use Tnt\Ecommerce\Account\GuestUserResolver;
use Tnt\Ecommerce\Cart\InMemoryCartStorage;
use Tnt\Ecommerce\Fulfillment\InMemoryAttributeStorage;
use Tnt\Ecommerce\Order\OrderState;
use Tnt\Ecommerce\Payment\PaymentRedirect;
use Tnt\Ecommerce\Payment\PaymentRefused;
use Tnt\Ecommerce\Shop\Shop;

beforeEach(function (): void {
    // place() dispatches Created through the facade.
    $app = new Oak\Container\Container();
    Oak\Facade::setContainer($app);
    $app->singleton(
        Oak\Contracts\Dispatcher\DispatcherInterface::class,
        Dispatcher::class
    );
});

/**
 * A cart with one line over a payment the test scripts, and the redirector
 * it would send the visitor through.
 *
 * @param FakePayment $payment
 * @return array{InMemoryOrderCart, FakeRedirector}
 */
function placingCart(FakePayment $payment): array
{
    $redirector = new FakeRedirector();

    $cart = new InMemoryOrderCart(
        new Shop(new InMemoryAttributeStorage()),
        new InMemoryCartStorage(),
        $payment,
        new GuestUserResolver(),
        new InMemoryPaymentLedger(new Dispatcher()),
        $redirector
    );

    $cart->add(new FakeBuyable('1', 10000));

    return [$cart, $redirector];
}

/**
 * @return InMemoryOrder
 */
function draftToPlace(): InMemoryOrder
{
    $draft = new InMemoryOrder();
    $draft->state = OrderState::Draft->value;

    return $draft;
}

it(
    "hands back the provider's checkout instead of going there",
    function (): void {
        [$cart, $redirector] = placingCart(new FakePayment());
        $draft = draftToPlace();

        $placement = $cart->placeWithoutRedirect($draft);

        expect($placement->order)->toBe($draft);
        expect($placement->order->getState())->toBe(OrderState::Placed);
        expect($placement->outcome)->toBeInstanceOf(PaymentRedirect::class);
        expect($placement->redirectUrl())->toBe(
            'https://pay.example/checkout/1'
        );
        expect($redirector->sentTo)->toBe([]);
    }
);

it('answers no address when the payment was refused', function (): void {
    $payment = new FakePayment();
    $payment->outcome = new PaymentRefused();
    [$cart, $redirector] = placingCart($payment);

    $placement = $cart->placeWithoutRedirect(draftToPlace());

    expect($placement->outcome)->toBe($payment->outcome);
    expect($placement->redirectUrl())->toBeNull();
    expect($redirector->sentTo)->toBe([]);
});

it('still redirects from place()', function (): void {
    [$cart, $redirector] = placingCart(new FakePayment());
    $draft = draftToPlace();

    expect($cart->place($draft))->toBe($draft);
    expect($redirector->sentTo)->toBe(['https://pay.example/checkout/1']);
});
