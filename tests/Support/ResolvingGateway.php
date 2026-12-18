<?php

declare(strict_types=1);

namespace Tests\Support;

use Throwable;
use Tnt\Ecommerce\Contracts\OrderInterface;
use Tnt\Ecommerce\Contracts\PaymentGatewayInterface;
use Tnt\Ecommerce\Contracts\ResolvesPaymentIdInterface;
use Tnt\Ecommerce\Payment\PaymentOutcome;
use Tnt\Ecommerce\Payment\PaymentRedirect;
use Tnt\Ecommerce\Payment\PaymentReport;
use Tnt\Ecommerce\Payment\PaymentStatus;

/**
 * An in-memory provider with payment links: pay() redirects to a fresh link
 * (`pl_fake_N`), and a payment made through one posts its own id. resolvePaymentId()
 * records what it was asked and answers the link the test scripted for that
 * id, or the id unchanged; or throws what the test scripted, a provider that
 * cannot be asked. reportOf() answers what the test scripted per id.
 */
final class ResolvingGateway implements
    PaymentGatewayInterface,
    ResolvesPaymentIdInterface
{
    /**
     * How many links were created — the counter behind the ids.
     */
    public int $created = 0;

    /**
     * The link each payment id was made through.
     *
     * @var array<string, string>
     */
    public array $links = [];

    /**
     * The payment ids resolvePaymentId() was asked about, in order.
     *
     * @var list<string>
     */
    public array $asked = [];

    /**
     * What resolvePaymentId() throws instead of answering; null to answer.
     */
    public ?Throwable $failure = null;

    /**
     * The payment ids reportOf() was asked about, in order.
     *
     * @var list<string>
     */
    public array $reported = [];

    /**
     * What the "provider" says of each id.
     *
     * @var array<string, PaymentReport>
     */
    public array $reports = [];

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
        $paymentId = 'pl_fake_' . ++$this->created;

        return new PaymentRedirect(
            $paymentId,
            'https://pay.example/link/' . $paymentId
        );
    }

    /**
     * @param string $paymentId
     * @return string
     */
    public function resolvePaymentId(string $paymentId): string
    {
        $this->asked[] = $paymentId;

        if ($this->failure !== null) {
            throw $this->failure;
        }

        return $this->links[$paymentId] ?? $paymentId;
    }

    /**
     * @param string $paymentId
     * @return PaymentReport
     */
    public function reportOf(string $paymentId): PaymentReport
    {
        $this->reported[] = $paymentId;

        return $this->reports[$paymentId] ??
            new PaymentReport($paymentId, PaymentStatus::Pending);
    }
}
