<?php

declare(strict_types=1);

namespace Tnt\Ecommerce\Clock;

use DateTimeImmutable;
use DateTimeZone;
use Psr\Clock\ClockInterface;

/**
 * The clock and the shop's timezone for the code the container does not
 * build — the models — and for a service built without a clock, which
 * falls back to {@see HeldClock}. The service provider points it at the
 * bound {@see ClockInterface} on boot; unset, {@see SystemClock}. The
 * timezone is `ecommerce.timezone`, which the service provider sets, else
 * PHP's default. See docs/installation.md#configuration.
 */
final class Clock
{
    private static ?ClockInterface $clock = null;

    private static ?DateTimeZone $timezone = null;

    /**
     * Static only.
     */
    private function __construct() {}

    /**
     * Swap the clock — a test's {@see FrozenClock}; null goes back to the
     * wall clock.
     *
     * @param ClockInterface|null $clock
     * @return void
     */
    public static function set(?ClockInterface $clock): void
    {
        // A HeldClock asks this class, so holding one would ask forever.
        self::$clock = $clock instanceof HeldClock ? null : $clock;
    }

    /**
     * @return DateTimeImmutable
     */
    public static function now(): DateTimeImmutable
    {
        return (self::$clock ??= new SystemClock())->now();
    }

    /**
     * Now as a Unix timestamp — what the models' integer columns hold.
     *
     * @return int
     */
    public static function time(): int
    {
        return self::now()->getTimestamp();
    }

    /**
     * The timezone a shop-day is counted in: the order number's year, a
     * coupon's last day.
     *
     * @return DateTimeZone
     */
    public static function timezone(): DateTimeZone
    {
        return self::$timezone ?? new DateTimeZone(date_default_timezone_get());
    }

    /**
     * Set the shop's timezone; null goes back to PHP's default.
     *
     * @param DateTimeZone|null $timezone
     * @return void
     */
    public static function setTimezone(?DateTimeZone $timezone): void
    {
        self::$timezone = $timezone;
    }
}
