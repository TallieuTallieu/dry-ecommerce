<?php

declare(strict_types=1);

namespace Tnt\Ecommerce\Clock;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;

/**
 * Whatever {@see Clock} holds, asked at each call — what a service built
 * without a clock falls back to, so `Clock::set()` reaches it as it reaches
 * the models. See docs/installation.md#the-clock.
 */
final class HeldClock implements ClockInterface
{
    /**
     * @return DateTimeImmutable
     */
    public function now(): DateTimeImmutable
    {
        return Clock::now();
    }
}
