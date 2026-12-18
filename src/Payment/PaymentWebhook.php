<?php

declare(strict_types=1);

namespace Tnt\Ecommerce\Payment;

use Tnt\Ecommerce\Contracts\PaymentGatewayInterface;
use Tnt\Ecommerce\Contracts\ResolvesPaymentIdInterface;
use Tnt\Ecommerce\Model\Order;
use Tnt\Ecommerce\Order\OrderLock;
use Tnt\Ecommerce\Repository\PaymentEntryRepository;
use Tnt\Ecommerce\UnknownPayment;

/**
 * The package's half of a payment webhook: finds the order through the
 * ledger's attempt for the posted payment id, asks the gateway for its
 * report, and hands it to {@see PaymentLedger} under the order's lock
 * ({@see OrderLock}). Any attempt the shop ever started resolves, not only
 * the current one. An id no attempt carries is put to a gateway that
 * translates ids ({@see ResolvesPaymentIdInterface}) before it counts as
 * unknown. The route itself is the project's to register. See
 * docs/payment.md.
 */
class PaymentWebhook
{
    /**
     * @var PaymentGatewayInterface
     */
    private PaymentGatewayInterface $gateway;

    /**
     * @var PaymentLedger
     */
    private PaymentLedger $ledger;

    private ?OrderLock $lock;

    /**
     * @param PaymentGatewayInterface $gateway The configured gateway — only
     *        bound under this name when `ecommerce.payment` names a class
     *        that implements it, so a shop on a synchronous gateway fails
     *        to resolve this handler rather than half-working.
     * @param PaymentLedger $ledger
     * @param OrderLock|null $lock The container's lock, the report applied
     *                             under it. Without it the report is
     *                             applied unlocked.
     */
    public function __construct(
        PaymentGatewayInterface $gateway,
        PaymentLedger $ledger,
        ?OrderLock $lock = null
    ) {
        $this->gateway = $gateway;
        $this->ledger = $ledger;
        $this->lock = $lock;
    }

    /**
     * Handle one webhook call. Deliberately not answering the HTTP request —
     * what a provider expects back is the project's route's business. The
     * gateway is asked before the lock is taken, so the row is never held
     * while the provider answers; the report is applied to the order as
     * read under the lock.
     *
     * When no attempt carries the posted id and the gateway translates ids,
     * the id it translates to is looked up instead, and used for the report
     * and its entries. The gateway is not asked about an id the ledger
     * knows.
     *
     * @param string $paymentId The id the provider posted.
     * @return void
     *
     * @throws UnknownPayment If no attempt carries the id, nor the id it
     *                        translates to — after writing one
     *                        `unknown_payment` entry about the posted id.
     */
    public function handle(string $paymentId): void
    {
        $provider = $this->gateway->provider();
        $posted = $paymentId;
        $order = $this->findOrder($provider, $paymentId);

        if (
            $order === null &&
            $this->gateway instanceof ResolvesPaymentIdInterface
        ) {
            $paymentId = $this->gateway->resolvePaymentId($posted);

            if ($paymentId !== $posted) {
                $order = $this->findOrder($provider, $paymentId);
            }
        }

        if ($order === null) {
            $this->ledger->unknown($provider, $posted);

            throw UnknownPayment::id($posted);
        }

        $report = $this->gateway->reportOf($paymentId);

        if ($this->lock === null) {
            $this->ledger->apply($order, $provider, $report);

            return;
        }

        $this->lock->run($order, function (Order $locked) use (
            $provider,
            $report
        ): void {
            $this->ledger->apply($locked, $provider, $report);
        });
    }

    /**
     * The order whose attempt carries a payment id. A protected seam, like
     * `Cart::newOrder()`: a test overrides it to answer from memory.
     *
     * @param string $provider
     * @param string $paymentId
     * @return Order|null
     */
    protected function findOrder(string $provider, string $paymentId): ?Order
    {
        return PaymentEntryRepository::create()
            ->forPayment($provider, $paymentId)
            ->onOrders()
            ->firstOrNull()?->order;
    }
}
