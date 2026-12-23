<?php

/**
 * The repositories on a clock the test sets, in microseconds. Load it in a
 * separate process, before a repository is used.
 */

declare(strict_types=1);

namespace BCC\Core\Repositories;

final class CacheNumberClock
{
    public static int $us = 0;
    /** How far the clock moves by itself on each look. */
    public static int $step = 0;
    /** Runs once, right after the next look at the clock. */
    public static ?\Closure $meanwhile = null;
}

function microtime(bool $asFloat = false): float
{
    CacheNumberClock::$us += CacheNumberClock::$step;
    $us = CacheNumberClock::$us;
    if (($meanwhile = CacheNumberClock::$meanwhile) !== null) {
        CacheNumberClock::$meanwhile = null;
        $meanwhile();
    }

    return $us / 1_000_000;
}
