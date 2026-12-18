<?php

declare(strict_types=1);

namespace Tests\Support;

use Tnt\Ecommerce\Contracts\CancelsPaymentInterface;
use Tnt\Ecommerce\Contracts\OrderInterface;
use Tnt\Ecommerce\Contracts\PaymentGatewayInterface;
use Tnt\Ecommerce\Contracts\SupplementsPaymentInterface;
use Tnt\Ecommerce\Payment\PaymentOutcome;
use Tnt\Ecommerce\Payment\PaymentRedirect;
use Tnt\Ecommerce\Payment\PaymentReport;
use Tnt\Ecommerce\Payment\PaymentStatus;

/**
 * An in-memory provider that can start a supplement and withdraw a payment:
 * supplement() keeps what it was asked to charge and answers a redirect to a
 * fresh payment, or the outcome the test scripted; cancel() and reportOf()
 * answer what the test scripted per payment id.
 */
final class SupplementingGateway implements
    PaymentGatewayInterface,
    CancelsPaymentInterface,
    SupplementsPaymentInterface
{
    /**
     * How many payments were created — the counter behind the ids.
     */
    public int $created = 0;

    /**
     * The cents each supplement() call was asked to charge, in order.
     *
     * @var list<int>
     */
    public array $supplemented = [];

    /**
     * How many times pay() was called: never, for a supplement.
     */
    public int $paid = 0;

    /**
     * The payment ids cancel() was asked about, in order.
     *
     * @var list<string>
     */
    public array $canceled = [];

    /**
     * What the "provider" says of each payment id, to a cancel and to
     * reportOf().
     *
     * @var array<string, PaymentReport>
     */
    public array $reports = [];

    /**
     * What supplement() answers instead of a redirect; null for a redirect.
     */
    public ?PaymentOutcome $outcome = null;

    /**
     * @return string
     */
    public function provider(): string
    {
        return 'fake';
    }

    /**
     * @param OrderInterface $order
     * @return PaymentOutcome
     */
    public function pay(OrderInterface $order): PaymentOutcome
    {
        $this->paid++;

        return $this->redirect();
    }

    /**
     * @param OrderInterface $order
     * @param int $cents
     * @return PaymentOutcome
     */
    public function supplement(
        OrderInterface $order,
        int $cents
    ): PaymentOutcome {
        $this->supplemented[] = $cents;

        return $this->outcome ?? $this->redirect();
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

    /**
     * @param string $paymentId
     * @return PaymentReport
     */
    public function reportOf(string $paymentId): PaymentReport
    {
        return $this->reports[$paymentId] ??
            new PaymentReport($paymentId, PaymentStatus::Pending);
    }

    /**
     * @return PaymentRedirect
     */
    private function redirect(): PaymentRedirect
    {
        $paymentId = 'tr_fake_' . ++$this->created;

        return new PaymentRedirect(
            $paymentId,
            'https://pay.example/checkout/' . $paymentId
        );
    }
}
