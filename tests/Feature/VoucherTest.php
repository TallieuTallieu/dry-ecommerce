<?php

declare(strict_types=1);

/*
 * A voucher: a code worth money. It takes nothing off the total or the VAT
 * base; it has a slot of its own on the cart, and at placing the ledger
 * takes what it can of the order from its balance, as a capture under the
 * provider `voucher`. The gateway charges the rest; a voucher that covers
 * the order pays it with no gateway at all.
 */

use dry\db\DuplicateEntryException;
use Oak\Contracts\Dispatcher\EventInterface;
use Oak\Dispatcher\Dispatcher;
use Tests\Support\CancelingGateway;
use Tests\Support\CodeLookupCart;
use Tests\Support\FakeBuyable;
use Tests\Support\FakeDiscountCode;
use Tests\Support\FakePayment;
use Tests\Support\FakeRedirector;
use Tests\Support\InMemoryCoupon;
use Tests\Support\InMemoryOrder;
use Tests\Support\InMemoryOrderCart;
use Tests\Support\InMemoryPaymentLedger;
use Tests\Support\NoVoucherCartStorage;
use Tnt\Ecommerce\Account\GuestUserResolver;
use Tnt\Ecommerce\Cart\Cart;
use Tnt\Ecommerce\Cart\InMemoryCartStorage;
use Tnt\Ecommerce\Contracts\OrderInterface;
use Tnt\Ecommerce\Contracts\PaymentInterface;
use Tnt\Ecommerce\CouponTakesNothing;
use Tnt\Ecommerce\Discount\CouponRefusal;
use Tnt\Ecommerce\Discount\CouponType;
use Tnt\Ecommerce\Events\Order\Paid;
use Tnt\Ecommerce\Fulfillment\InMemoryAttributeStorage;
use Tnt\Ecommerce\Model\DiscountCode;
use Tnt\Ecommerce\Order\OrderState;
use Tnt\Ecommerce\Payment\EntryKind;
use Tnt\Ecommerce\Payment\Movement;
use Tnt\Ecommerce\Payment\NullPayment;
use Tnt\Ecommerce\Payment\PaymentLedger;
use Tnt\Ecommerce\Payment\PaymentOutcome;
use Tnt\Ecommerce\Payment\PaymentReport;
use Tnt\Ecommerce\Payment\PaymentSettled;
use Tnt\Ecommerce\Payment\PaymentStatus;
use Tnt\Ecommerce\Shop\Shop;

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
 * A voucher of this many cents, with a row and a code.
 *
 * @param int $cents
 * @return array{InMemoryCoupon, DiscountCode}
 */
function voucherOf(int $cents, string $code = 'GIFT'): array
{
    $voucher = InMemoryCoupon::voucher($cents);
    $voucher->keptIn($voucher->store());

    return [$voucher, FakeDiscountCode::forCoupon($voucher, $code)];
}

/**
 * A cart of one €100 line, checking out through $payment, the voucher's
 * code on it, the ledger holding the voucher's balance.
 *
 * @param int $balance
 * @param PaymentInterface $payment
 * @return array{InMemoryOrderCart, InMemoryPaymentLedger, InMemoryCoupon, Dispatcher, InMemoryCartStorage}
 */
function voucherCheckout(int $balance, PaymentInterface $payment): array
{
    [$voucher, $code] = voucherOf($balance);
    $dispatcher = new Dispatcher();
    $ledger = new InMemoryPaymentLedger($dispatcher, null, $payment);
    $ledger->voucherBalances[(int) $voucher->id] = $balance;
    $storage = new InMemoryCartStorage();

    $cart = new InMemoryOrderCart(
        new Shop(new InMemoryAttributeStorage()),
        $storage,
        $payment,
        new GuestUserResolver(),
        $ledger,
        new FakeRedirector()
    );
    $cart->add(new FakeBuyable('1', 10000));
    $storage->setVoucher($code);

    return [$cart, $ledger, $voucher, $dispatcher, $storage];
}

/**
 * How often Paid went out on the dispatcher.
 *
 * @param Dispatcher $dispatcher
 * @return object{count: int}
 */
function countPaid(Dispatcher $dispatcher): object
{
    $heard = new class {
        public int $count = 0;
    };

    $dispatcher->addListener(Paid::class, function (
        ?EventInterface $event
    ) use ($heard): void {
        $heard->count++;
    });

    return $heard;
}

describe('the coupon', function (): void {
    it('is money, worth its balance', function (): void {
        $voucher = InMemoryCoupon::voucher(5000);

        expect($voucher->getType())->toBe(CouponType::Voucher);
        expect($voucher->isVoucher())->toBeTrue();
        expect($voucher->getValue())->toBe(5000);
        expect($voucher->getBalance())->toBe(5000);
        expect($voucher->getMaxUses())->toBeNull();
        expect($voucher->amount)->toBe('50.00');
    });

    it('is worth more than nothing', function (): void {
        expect(fn() => InMemoryCoupon::voucher(0))->toThrow(
            CouponTakesNothing::class,
            'A voucher is worth more than nothing.'
        );
    });

    it('takes nothing off, and is never redeemed on Paid', function (): void {
        [$voucher, $code] = voucherOf(5000);
        [$cart] = makeCart();
        $cart->add(new FakeBuyable('1', 3000));

        expect($voucher->getReduction($cart))->toBe(0);
        expect($voucher->reachesDelivery())->toBeFalse();

        $order = new InMemoryOrder();
        $order->id = 7;
        $order->reduction = 3000;
        $order->discount = $code;

        expect($voucher->isRedeemable($order))->toBeFalse();
        expect($voucher->getReduction($order))->toBe(0);

        $voucher->redeem($order);

        expect($voucher->store()->redemptions)->toBe([]);
        expect($voucher->store()->coupons[(int) $voucher->id]['balance'])->toBe(
            5000
        );
    });

    it('is refused once empty', function (): void {
        $voucher = InMemoryCoupon::voucher(5000);
        $voucher->balance = 0;
        [$cart] = makeCart();

        expect($voucher->refusal($cart))->toBe(CouponRefusal::Empty);
    });
});

describe('the cart', function (): void {
    it(
        'puts a voucher code in its own slot, beside the discount',
        function (): void {
            [$voucher, $code] = voucherOf(2000);
            $percent = InMemoryCoupon::percentage(10);
            $percent->keptIn($percent->store());
            $discount = FakeDiscountCode::forCoupon($percent, 'SUMMER10');

            $storage = new InMemoryCartStorage();
            $cart = new CodeLookupCart(
                new Shop(new InMemoryAttributeStorage()),
                $storage,
                new FakePayment(),
                new GuestUserResolver(),
                new InMemoryPaymentLedger(new Dispatcher()),
                new FakeRedirector()
            );
            $cart->storedIn($storage)->knowing($code)->knowing($discount);
            $cart->add(new FakeBuyable('1', 10000));

            expect($cart->applyCode('summer10'))->toBeNull();
            expect($cart->applyCode(' gift '))->toBeNull();

            expect($cart->getDiscount())->toBe($discount);
            expect($cart->getVoucher())->toBe($code);
            expect($storage->getVoucher())->toBe($code);

            // It takes nothing off: the percentage alone does.
            expect($cart->getReduction())->toBe(1000);
            expect($cart->getTotal())->toBe(9000);

            // It pays: its balance, up to the total.
            expect($cart->getVoucherPayment())->toBe(2000);
            expect($cart->getAmountDue())->toBe(7000);

            // Typed again, nothing changes.
            expect($cart->applyCode('GIFT'))->toBeNull();
            expect($cart->lookups)->toBe(2);

            $cart->removeVoucher();

            expect($cart->getVoucher())->toBeNull();
            expect($cart->getDiscount())->toBe($discount);
            expect($cart->getVoucherPayment())->toBe(0);
            expect($cart->getAmountDue())->toBe(9000);
        }
    );

    it('pays no more than the total', function (): void {
        [$cart, , , , $storage] = voucherCheckout(25000, new FakePayment());

        expect($cart->getVoucherPayment())->toBe(10000);
        expect($cart->getAmountDue())->toBe(0);
    });

    it('pays nothing with an empty voucher', function (): void {
        [$voucher, $code] = voucherOf(2000);
        $voucher->balance = 0;
        [$cart, $storage] = makeCart();
        $cart->add(new FakeBuyable('1', 10000));
        $storage->setVoucher($code);

        expect($cart->getVoucher())->toBeNull();
        expect($cart->getVoucherPayment())->toBe(0);
        expect($cart->getAmountDue())->toBe(10000);
    });

    it('refuses a voucher code without a slot for it', function (): void {
        [, $code] = voucherOf(2000);

        $cart = new class (
            new Shop(new InMemoryAttributeStorage()),
            new NoVoucherCartStorage(),
            new FakePayment(),
            new GuestUserResolver(),
            new InMemoryPaymentLedger(new Dispatcher()),
            new FakeRedirector()
        ) extends Cart {
            public ?DiscountCode $code = null;

            protected function findCode(string $code): ?DiscountCode
            {
                return $this->code;
            }
        };
        $cart->code = $code;

        expect(fn() => $cart->applyCode('GIFT'))->toThrow(
            LogicException::class,
            'The cart cannot hold a voucher: its storage, ' .
                NoVoucherCartStorage::class .
                ', does not implement Tnt\Ecommerce\Contracts\HoldsVoucherInterface.'
        );
        expect($cart->getDiscount())->toBeNull();
        expect($cart->getVoucherPayment())->toBe(0);
    });
});

describe('placing', function (): void {
    it(
        'pays an order the voucher covers, with no gateway at all',
        function (): void {
            $payment = new FakePayment();
            [$cart, $ledger, $voucher, $dispatcher] = voucherCheckout(
                15000,
                $payment
            );
            $paid = countPaid($dispatcher);

            $order = new InMemoryOrder();
            $placement = $cart->placeWithoutRedirect($order);

            expect($payment->paid)->toBe([]);
            expect($ledger->kinds())->toBe(['captured']);

            $take = $ledger->written[0];
            expect($take->provider)->toBe(PaymentLedger::PROVIDER_VOUCHER);
            expect($take->getAmount())->toBe(10000);
            expect($take->getMethod())->toBe('voucher');
            expect($take->getCouponId())->toBe((int) $voucher->id);
            expect($take->payment_id)->toBe($take->reference);

            expect($ledger->voucherBalances[(int) $voucher->id])->toBe(5000);
            expect($order->getPaymentStatus())->toBe(PaymentStatus::Paid);
            expect($order->payment_id)->toBeNull();
            expect($order->getPaymentMethod())->toBe('voucher');
            expect($paid->count)->toBe(1);

            // The existing outcome, with the voucher's report.
            expect($placement->outcome)->toBeInstanceOf(PaymentSettled::class);
            assert($placement->outcome instanceof PaymentSettled);
            expect($placement->outcome->report->paymentId)->toBe(
                $take->payment_id
            );
            expect($placement->outcome->report->movements)->toEqual([
                new Movement(
                    EntryKind::Captured,
                    (string) $take->reference,
                    10000
                ),
            ]);
            expect($placement->redirectUrl())->toBeNull();

            // An order paid by voucher alone is not re-placeable.
            expect($order->isRePlaceable())->toBeFalse();
        }
    );

    it(
        'takes part, and the gateway charges what is still due',
        function (): void {
            [$cart, $ledger, $voucher, $dispatcher] = voucherCheckout(
                3000,
                new NullPayment()
            );
            $paid = countPaid($dispatcher);

            $cart->checkout();
            $order = $cart->placed();

            expect($ledger->voucherBalances[(int) $voucher->id])->toBe(0);
            expect($ledger->kinds())->toBe([
                'captured',
                'attempt_started',
                'captured',
                'status_reported',
            ]);
            expect($ledger->written[0]->getAmount())->toBe(3000);
            expect($ledger->written[2]->provider)->toBe('null');
            expect($ledger->written[2]->getAmount())->toBe(7000);
            expect($order->getPaid())->toBe(10000);
            expect($order->getPaymentStatus())->toBe(PaymentStatus::Paid);
            expect($order->getBalance())->toBe(0);
            expect($paid->count)->toBe(1);
        }
    );

    it(
        'leaves a partly paid order pending while the gateway waits',
        function (): void {
            $payment = new FakePayment();
            [$cart, $ledger, $voucher, $dispatcher] = voucherCheckout(
                3000,
                $payment
            );
            $paid = countPaid($dispatcher);

            $cart->checkout();
            $order = $cart->placed();

            expect($payment->paid)->toBe([$order]);
            expect($order->getOutstanding())->toBe(7000);
            expect($order->getPaymentStatus())->toBe(PaymentStatus::Pending);
            expect($order->hasLiveAttempt())->toBeTrue();
            expect($paid->count)->toBe(0);

            // While the payment is under way the voucher does not stop a
            // re-placement: it is given back first.
            expect($order->isPaidFor())->toBeFalse();
            expect($order->isRePlaceable())->toBeTrue();
        }
    );

    it('gives the take back when pay() throws', function (): void {
        $payment = new class implements PaymentInterface {
            public function provider(): string
            {
                return 'fake';
            }

            public function pay(OrderInterface $order): PaymentOutcome
            {
                throw new RuntimeException('The provider is down.');
            }
        };
        [$cart, $ledger, $voucher] = voucherCheckout(3000, $payment);

        expect(fn() => $cart->checkout())->toThrow(
            RuntimeException::class,
            'The provider is down.'
        );
        $order = $cart->placed();

        expect($ledger->kinds())->toBe(['captured', 'capture_reversed']);
        expect($ledger->written[1]->reference)->toBe(
            $ledger->written[0]->reference
        );
        expect($ledger->written[1]->getCouponId())->toBe((int) $voucher->id);
        expect($ledger->voucherBalances[(int) $voucher->id])->toBe(3000);
        expect($order->hasCapture())->toBeFalse();
        expect($order->getPaid())->toBe(0);
        expect($order->getBalance())->toBe(10000);
        expect($order->getPaymentStatus())->toBe(PaymentStatus::Pending);
    });

    it('gives a take back once only', function (): void {
        [$cart, $ledger, $voucher] = voucherCheckout(3000, new FakePayment());
        $order = new InMemoryOrder();
        $order->state = OrderState::Placed->value;
        $order->total = 10000;
        $order->balance = 10000;
        $order->save();

        $ledger->takeVoucher($order, $voucher);

        // A second request read the order before the first gave it back.
        $stale = clone $order;
        $stale->forgetPaymentEntries();

        $ledger->giveBackVouchers($order);
        $ledger->giveBackVouchers($order);

        expect($ledger->kinds())->toBe(['captured', 'capture_reversed']);

        // Its copy still sees the take; the table's UNIQUE refuses its
        // give-back, and the money goes back once.
        $stale->entries = [$ledger->written[0]];
        $ledger->giveBackVouchers($stale);

        expect($ledger->kinds())->toBe(['captured', 'capture_reversed']);
        expect($ledger->voucherBalances[(int) $voucher->id])->toBe(3000);
    });

    it(
        'abandons the payment under way to re-place, and takes again',
        function (): void {
            $payment = new FakePayment();
            [$cart, $ledger, $voucher] = voucherCheckout(3000, $payment);

            $cart->checkout();
            $order = $cart->placed();

            $cart->place($order);

            expect($ledger->kinds())->toBe([
                'captured',
                'attempt_started',
                'attempt_abandoned',
                'capture_reversed',
                'captured',
                'attempt_started',
            ]);
            expect($ledger->voucherBalances[(int) $voucher->id])->toBe(0);
            expect($order->getPaid())->toBe(3000);
            expect($order->getOutstanding())->toBe(7000);
            expect($order->payment_id)->toBe('tr_fake_2');
            expect($order->getPaymentStatus())->toBe(PaymentStatus::Pending);
        }
    );

    it(
        'gives the voucher back when the gateway withdraws the payment',
        function (): void {
            $gateway = new CancelingGateway();
            $gateway->reports['tr_fake_1'] = new PaymentReport(
                'tr_fake_1',
                PaymentStatus::Canceled
            );
            [$cart, $ledger, $voucher] = voucherCheckout(3000, $gateway);

            $cart->checkout();
            $order = $cart->placed();
            $cart->place($order);

            expect($gateway->canceled)->toBe(['tr_fake_1']);
            expect($ledger->kinds())->toBe([
                'captured',
                'attempt_started',
                'status_reported',
                'capture_reversed',
                'captured',
                'attempt_started',
            ]);
            expect($ledger->voucherBalances[(int) $voucher->id])->toBe(0);
            expect($order->getPaid())->toBe(3000);
        }
    );

    it(
        'keeps a voucher take when the payment under way was paid meanwhile',
        function (): void {
            $gateway = new CancelingGateway();
            $gateway->reports['tr_fake_1'] = new PaymentReport(
                'tr_fake_1',
                PaymentStatus::Paid,
                [new Movement(EntryKind::Captured, 'cap_1', 7000)]
            );
            [$cart, $ledger, $voucher] = voucherCheckout(3000, $gateway);

            $cart->checkout();
            $order = $cart->placed();

            expect(fn() => $cart->place($order))->toThrow(
                Tnt\Ecommerce\AlreadyPaid::class
            );
            expect($ledger->kinds())->toBe([
                'captured',
                'attempt_started',
                'captured',
                'status_reported',
            ]);
            expect($ledger->voucherBalances[(int) $voucher->id])->toBe(0);
            expect($order->getPaymentStatus())->toBe(PaymentStatus::Paid);
        }
    );
});

describe('the status', function (): void {
    it('reads a partial take before any attempt as pending', function (): void {
        [, $ledger, $voucher, $dispatcher] = voucherCheckout(
            3000,
            new FakePayment()
        );
        $paid = countPaid($dispatcher);
        $order = new InMemoryOrder();
        $order->state = OrderState::Placed->value;
        $order->total = 10000;
        $order->balance = 10000;
        $order->save();

        $report = $ledger->takeVoucher($order, $voucher);

        expect($report?->movements[0]->amount)->toBe(3000);
        expect($order->payment_id)->toBeNull();
        expect($order->hasCapture())->toBeTrue();
        expect($ledger->derive($order))->toBe(PaymentStatus::Pending);
        expect($order->getPaymentStatus())->toBe(PaymentStatus::Pending);
        expect($order->getBalance())->toBe(7000);
        expect($paid->count)->toBe(0);
    });

    it(
        'reads a failed attempt beside a partial take as failed',
        function (): void {
            [$cart, $ledger] = voucherCheckout(3000, new FakePayment());

            $cart->checkout();
            $order = $cart->placed();
            reportOn($ledger, $order, PaymentStatus::Failed);

            expect($order->getPaymentStatus())->toBe(PaymentStatus::Failed);
        }
    );

    it('takes nothing from a voucher that is no voucher', function (): void {
        [, $ledger] = voucherCheckout(3000, new FakePayment());
        $fixed = InMemoryCoupon::fixed(3000);
        $fixed->keptIn($fixed->store());
        $ledger->voucherBalances[(int) $fixed->id] = 3000;
        $order = new InMemoryOrder();
        $order->state = OrderState::Placed->value;
        $order->total = 10000;
        $order->balance = 10000;
        $order->save();

        expect($ledger->takeVoucher($order, $fixed))->toBeNull();
        expect($ledger->written)->toBe([]);
    });
});

it('books no take when the entry cannot be written', function (): void {
    [, , $voucher] = voucherCheckout(3000, new FakePayment());
    $ledger = new class (new Dispatcher()) extends PaymentLedger {
        public int $balance = 3000;

        protected function takeBalance(int $coupon, int $amount): int
        {
            $taken = min($this->balance, $amount);
            $this->balance -= $taken;

            return $taken;
        }

        protected function restoreBalance(int $coupon, int $amount): void
        {
            $this->balance += $amount;
        }

        protected function write(Tnt\Ecommerce\Model\PaymentEntry $entry): void
        {
            throw new DuplicateEntryException('provider_kind_reference');
        }
    };
    $order = new InMemoryOrder();
    $order->state = OrderState::Placed->value;
    $order->total = 10000;
    $order->balance = 10000;
    $order->save();

    expect(fn() => $ledger->takeVoucher($order, $voucher))->toThrow(
        DuplicateEntryException::class
    );
    expect($ledger->balance)->toBe(3000);
});
