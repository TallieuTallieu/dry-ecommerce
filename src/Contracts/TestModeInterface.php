<?php

declare(strict_types=1);

namespace Tnt\Ecommerce\Contracts;

/**
 * A {@see PaymentInterface} that can say whether it runs on its provider's
 * test environment, where no real money moves. Optional; the package never
 * asks it — a shop does, e.g. to mark its own test orders. See
 * docs/payment.md#a-gateway-in-test-mode.
 */
interface TestModeInterface
{
    /**
     * Whether payments started now run on the provider's test environment
     * (a test key, a sandbox account). Says nothing of earlier payments.
     *
     * @return bool
     */
    public function isTestMode(): bool;
}
