<?php

declare(strict_types=1);

namespace Tnt\Ecommerce\Clock;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;

/**
 * The wall clock. Bound to {@see ClockInterface} by the service provider; a
 * test hands a service a {@see FrozenClock} instead. See docs/installation.md.
 */
final class SystemClock implements ClockInterface
{
    /**
     * @return DateTimeImmutable
     */
    public function now(): DateTimeImmutable
    {
        return new DateTimeImmutable();
    }
}
