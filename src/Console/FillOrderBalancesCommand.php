<?php

declare(strict_types=1);

namespace Tnt\Ecommerce\Console;

use Oak\Console\Command\Command;
use Oak\Console\Command\Signature;
use Oak\Contracts\Console\InputInterface;
use Oak\Contracts\Console\OutputInterface;
use Oak\Contracts\Container\ContainerInterface;
use Tnt\Ecommerce\Model\Order;
use Tnt\Ecommerce\Payment\PaymentLedger;
use Tnt\Ecommerce\Repository\OrderRepository;

/**
 * `php oak ecommerce:fill-order-balances` — write the balance of every order
 * that has none, from its payment entries, as the ledger does. Run it once
 * BEFORE migrating to the revision that makes `balance` NOT NULL: that
 * revision refuses a table still holding NULL. Safe to run again; it only
 * reaches rows still without. See docs/payment.md#the-balance.
 */
class FillOrderBalancesCommand extends Command
{
    private PaymentLedger $ledger;

    public function __construct(PaymentLedger $ledger, ContainerInterface $app)
    {
        $this->ledger = $ledger;

        parent::__construct($app);
    }

    protected function createSignature(Signature $signature): Signature
    {
        return $signature
            ->setName('ecommerce:fill-order-balances')
            ->setDescription('Write the balance of every order that has none');
    }

    /**
     * @param InputInterface $input
     * @param OutputInterface $output
     * @return void
     */
    protected function execute(InputInterface $input, OutputInterface $output)
    {
        $filled = 0;

        foreach ($this->ordersWithoutBalance() as $order) {
            $this->ledger->rebalance($order);
            $filled++;
        }

        $output->writeLine(
            sprintf(
                'Wrote the balance of %d order%s.',
                $filled,
                $filled === 1 ? '' : 's'
            ),
            OutputInterface::TYPE_INFO
        );
    }

    /**
     * The orders still without a balance — a test seam.
     *
     * @return iterable<int, Order>
     */
    protected function ordersWithoutBalance(): iterable
    {
        return OrderRepository::create()->withoutBalance()->all();
    }
}
