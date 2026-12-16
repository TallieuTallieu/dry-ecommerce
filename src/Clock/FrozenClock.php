<?php

declare(strict_types=1);

namespace Tnt\Ecommerce\Clock;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;

/**
 * A clock that always answers the moment it was built with — for tests, and
 * for a project replaying something at a known time.
 */
final class FrozenClock implements ClockInterface
{
    /**
     * @param DateTimeImmutable $now
     */
    public function __construct(private readonly DateTimeImmutable $now) {}

    /**
     * @return DateTimeImmutable
     */
    public function now(): DateTimeImmutable
    {
        return $this->now;
    }
}
