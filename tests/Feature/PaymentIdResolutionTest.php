<?php

declare(strict_types=1);

/*
 * sc-13046: the webhook asks the gateway to translate a payment id the
 * ledger doesn't know. A payment made through a payment link posts its own
 * id, while the order's attempt is filed under the link's. Only for an id
 * the ledger has no attempt for, and only a gateway that implements
 * ResolvesPaymentIdInterface; one without it is covered, unchanged, by
 * PaymentGatewayTest.
 */

use Oak\Dispatcher\Dispatcher;
use Tests\Support\FakeBuyable;
use Tests\Support\FakeRedirector;
use Tests\Support\InMemoryOrderCart;
use Tests\Support\InMemoryPaymentLedger;
use Tests\Support\InMemoryPaymentWebhook;
use Tests\Support\ResolvingGateway;
use Tnt\Ecommerce\Account\GuestUserResolver;
use Tnt\Ecommerce\Cart\InMemoryCartStorage;
use Tnt\Ecommerce\Events\Order\Paid;
use Tnt\Ecommerce\Fulfillment\InMemoryAttributeStorage;
use Tnt\Ecommerce\Payment\EntryKind;
use Tnt\Ecommerce\Payment\Movement;
use Tnt\Ecommerce\Payment\PaymentReport;
use Tnt\Ecommerce\Payment\PaymentStatus;
use Tnt\Ecommerce\Shop\Shop;
use Tnt\Ecommerce\UnknownPayment;

beforeEach(function (): void {
    // Cart::place() dispatches Created through the facade.
    $app = new Oak\Container\Container();
    Oak\Facade::setContainer($app);
    $app->singleton(
        Oak\Contracts\Dispatcher\DispatcherInterface::class,
        Oak\Dispatcher\Dispatcher::class
    );
});

/**
 * A €100 cart checked out through a payment link, `pl_fake_1`, with the
 * ledger and a webhook handler over it. Paid is counted into $heard.
 *
 * @param array<string, int> $heard
 * @return array{InMemoryOrderCart, ResolvingGateway, InMemoryPaymentLedger, InMemoryPaymentWebhook}
 */
function linkCheckout(array &$heard = []): array
{
    $gateway = new ResolvingGateway();
    $dispatcher = new Dispatcher();
    $dispatcher->addListener(Paid::class, function () use (&$heard): void {
        $heard[Paid::class] = ($heard[Paid::class] ?? 0) + 1;
    });
    $ledger = new InMemoryPaymentLedger($dispatcher);

    $cart = new InMemoryOrderCart(
        new Shop(new InMemoryAttributeStorage()),
        new InMemoryCartStorage(),
        $gateway,
        new GuestUserResolver(),
        $ledger,
        new FakeRedirector()
    );

    $cart->add(new FakeBuyable('1', 10000));
    $cart->checkout();

    return [
        $cart,
        $gateway,
        $ledger,
        new InMemoryPaymentWebhook($gateway, $ledger),
    ];
}

it('never asks the gateway about an id the ledger knows', function (): void {
    [$cart, $gateway, , $webhook] = linkCheckout();

    $gateway->reports['pl_fake_1'] = new PaymentReport(
        'pl_fake_1',
        PaymentStatus::Paid,
        [new Movement(EntryKind::Captured, 'tr_paid_1', 10000)]
    );

    $webhook->handle('pl_fake_1');

    expect($gateway->asked)->toBe([]);
    expect($cart->placed()->getPaymentStatus())->toBe(PaymentStatus::Paid);
});

it(
    'applies the report under the attempt a posted id translates to',
    function (): void {
        $heard = [];
        [$cart, $gateway, $ledger, $webhook] = linkCheckout($heard);

        $gateway->links['tr_paid_1'] = 'pl_fake_1';
        $gateway->reports['pl_fake_1'] = new PaymentReport(
            'pl_fake_1',
            PaymentStatus::Paid,
            [new Movement(EntryKind::Captured, 'tr_paid_1', 10000)]
        );

        $webhook->handle('tr_paid_1');

        expect($gateway->asked)->toBe(['tr_paid_1']);
        expect($gateway->reported)->toBe(['pl_fake_1']);
        expect($ledger->kinds())->toBe([
            'attempt_started',
            'captured',
            'status_reported',
        ]);
        expect($ledger->written[1]->payment_id)->toBe('pl_fake_1');
        expect($ledger->written[2]->payment_id)->toBe('pl_fake_1');
        expect($cart->placed()->getPaymentStatus())->toBe(PaymentStatus::Paid);
        expect($heard)->toBe([Paid::class => 1]);
    }
);

it(
    'records an id the gateway does not translate as unknown, under the posted id',
    function (): void {
        [, $gateway, $ledger, $webhook] = linkCheckout();

        expect(fn() => $webhook->handle('tr_never_issued'))->toThrow(
            UnknownPayment::class,
            'tr_never_issued'
        );

        expect($gateway->asked)->toBe(['tr_never_issued']);
        expect($gateway->reported)->toBe([]);
        expect($ledger->kinds())->toBe(['attempt_started', 'unknown_payment']);
        expect($ledger->written[1]->order)->toBeNull();
        expect($ledger->written[1]->payment_id)->toBe('tr_never_issued');
    }
);

it(
    'records a posted id as unknown when its translation is unknown too',
    function (): void {
        [, $gateway, $ledger, $webhook] = linkCheckout();

        $gateway->links['tr_other_shop'] = 'pl_other_shop';

        expect(fn() => $webhook->handle('tr_other_shop'))->toThrow(
            UnknownPayment::class,
            'tr_other_shop'
        );

        expect($gateway->asked)->toBe(['tr_other_shop']);
        expect($gateway->reported)->toBe([]);
        expect($ledger->kinds())->toBe(['attempt_started', 'unknown_payment']);
        expect($ledger->written[1]->payment_id)->toBe('tr_other_shop');
    }
);

it(
    'lets a provider error escape and writes nothing, so the provider retries',
    function (): void {
        [, $gateway, $ledger, $webhook] = linkCheckout();

        $gateway->failure = new RuntimeException('provider unavailable');

        expect(fn() => $webhook->handle('tr_paid_1'))->toThrow(
            RuntimeException::class,
            'provider unavailable'
        );

        expect($gateway->reported)->toBe([]);
        expect($ledger->kinds())->toBe(['attempt_started']);
    }
);
