<?php

declare(strict_types=1);

namespace Tests\Support;

use Tnt\Ecommerce\Contracts\CancelsPaymentInterface;
use Tnt\Ecommerce\Contracts\OrderInterface;
use Tnt\Ecommerce\Contracts\PaymentInterface;
use Tnt\Ecommerce\Payment\PaymentOutcome;
use Tnt\Ecommerce\Payment\PaymentRedirect;
use Tnt\Ecommerce\Payment\PaymentReport;

/**
 * A gateway that can withdraw a payment: pay() redirects to a fresh
 * payment, cancel() records what it was asked and answers whatever the test
 * scripted for that id, or null — a provider that says nothing.
 */
final class CancelingGateway implements
    PaymentInterface,
    CancelsPaymentInterface
{
    /**
     * How many payments were created — the counter behind the ids.
     */
    public int $created = 0;

    /**
     * The payment ids cancel() was asked about, in order.
     *
     * @var list<string>
     */
    public array $canceled = [];

    /**
     * What the "provider" answers to a cancel, per payment id.
     *
     * @var array<string, PaymentReport>
     */
    public array $reports = [];

    /**
     * @param string $provider
     */
    public function __construct(private string $provider = 'fake') {}

    /**
     * @return string
     */
    public function provider(): string
    {
        return $this->provider;
    }

    /**
     * @param OrderInterface $order
     * @return PaymentOutcome
     */
    public function pay(OrderInterface $order): PaymentOutcome
    {
        $paymentId = 'tr_fake_' . ++$this->created;

        return new PaymentRedirect(
            $paymentId,
            'https://pay.example/checkout/' . $paymentId
        );
    }

    /**
     * @param string $paymentId
     * @return PaymentReport|null
     */
    public function cancel(string $paymentId): ?PaymentReport
    {
        $this->canceled[] = $paymentId;

        return $this->reports[$paymentId] ?? null;
    }
}
