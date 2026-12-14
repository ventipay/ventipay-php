<?php

declare(strict_types=1);

namespace VentiPay\Internal;

/**
 * The waits between the attempts of a call. Looked up on each use, so a test
 * can put its own in their place.
 *
 * @internal
 */
final class Clock
{
    /** @var (\Closure(float): void)|null */
    public static ?\Closure $sleep = null;

    /** @var (\Closure(): float)|null From 0 to 1. */
    public static ?\Closure $jitter = null;

    public static function sleep(float $seconds): void
    {
        if (self::$sleep !== null) {
            (self::$sleep)($seconds);

            return;
        }
        usleep((int) round($seconds * 1_000_000));
    }

    public static function jitter(): float
    {
        return self::$jitter !== null ? (self::$jitter)() : random_int(0, PHP_INT_MAX) / PHP_INT_MAX;
    }
}
