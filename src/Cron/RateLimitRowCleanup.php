<?php

namespace BCC\Core\Cron;

use BCC\Core\Repositories\OptionCleanupRepository;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Garbage-collects expired rate-limit rows from wp_options — the body of
 * the `bcc_core_rl_cleanup` cron (every 30 minutes, under an advisory lock
 * the caller holds).
 *
 * F-126: this never deleted anything. It selected rows with a range,
 * `option_name >= prefix AND < prefix.'~'`, assuming `~` sorts above every
 * letter and digit. Under wp_options' utf8mb4_unicode_ci / unicode_520_ci
 * collation `~` sorts BELOW the hex digits every bucket key continues
 * with, so the range matched no bucket row. Every rate-limit row ever written
 * stayed. Rows are now selected with an escaped prefix LIKE, which is
 * collation-proof and still an index range scan on option_name.
 *
 * It also never covered `_transient_timeout_bcc_rl_*`: the companion row
 * bcc-trust's RateLimitRepository writes for every fresh bucket. WordPress's
 * own delete_expired_transients() only reaps a main row and its timeout row
 * as a PAIR, so once the main row is gone the companion is never deleted.
 * Its value is a bare unix expiry, which the same expiry test reads.
 *
 * Throughput: the old loop stopped after 10 batches (10,000 rows) per range
 * per tick, a fixed ceiling that any sustained burst of fresh buckets could
 * outrun for good. The drain now runs until a short batch, a wall-clock
 * budget, or a per-prefix batch ceiling (termination does not depend on the
 * clock), and reports whether it stopped with work left.
 *
 * The same tick then takes expired wallet challenges (ChallengeRepository
 * rows nobody consumed), in what is left of the same budget. WordPress's own
 * clean-up skips the options table when a persistent object cache is in use,
 * so nothing else would delete them.
 */
final class RateLimitRowCleanup
{
    /** Option-name prefixes of every rate-limit row family. */
    public const PREFIXES = [
        // Throttle's removed wp_options fallback: no new rows, old ones linger.
        '_bcc_rl_',
        // bcc-trust RateLimiter buckets: "count|expiry".
        '_transient_bcc_rl_',
        // Their WP-transient timeout companions: bare expiry.
        '_transient_timeout_bcc_rl_',
    ];

    /**
     * Transient-key prefixes of the wallet challenges: sign-in and wallet
     * linking, and the validator memo. Not in PREFIXES: these aren't
     * rate-limit rows, and the health view counts PREFIXES.
     */
    public const CHALLENGE_KEY_PREFIXES = ['bcc_wc_', 'bcc_vmc_'];

    /** A challenge is only taken this long after it expired. */
    public const CHALLENGE_GRACE_SECONDS = 3600;

    /**
     * bcc-trust's named counters, "count|expiry", one new row per window:
     * votes per page and slow counts per window, and reports per member and
     * day. Only a row whose VALUE is a counter goes. The option
     * `bcc_trust_coord_stress_expires` starts the same way and holds a bare
     * time: WordPress caches options, so a row deleted here would leave the
     * cached value behind and the next update_option() would write nothing.
     * Not in PREFIXES: these aren't rate-limit rows, and the health view
     * counts PREFIXES.
     */
    private const COUNTER_PREFIXES = [
        'bcc_trust_coord_',
        '_transient_bcc_flag_daily_',
    ];

    public const BATCH_SIZE = 1000;

    /** Wall-clock budget for one tick, across every prefix. */
    public const TIME_BUDGET_SECONDS = 20.0;

    /** Hard ceiling per prefix per tick: 200 × 1000 = 200,000 rows. */
    public const MAX_BATCHES_PER_PREFIX = 200;

    /**
     * @param (callable(): float)|null $clock Seconds; injectable for tests.
     * @return array{deleted: int, failed: list<string>, backlog: bool}
     *         `failed`: prefixes whose DELETE errored (their loop stops,
     *         the next prefix still runs). `backlog`: the tick stopped on
     *         the budget or the ceiling with expired rows possibly left.
     */
    public static function run(?callable $clock = null): array
    {
        $clock    = $clock ?? static fn (): float => microtime(true);
        $deadline = $clock() + self::TIME_BUDGET_SECONDS;

        $deleted = 0;
        $failed  = [];
        $backlog = false;

        $families = [];
        foreach (self::PREFIXES as $prefix) {
            $families[$prefix] = static fn (): ?int => OptionCleanupRepository::deleteExpiredByPrefix($prefix, self::BATCH_SIZE);
        }
        foreach (self::COUNTER_PREFIXES as $prefix) {
            $families[$prefix] = static fn (): ?int => OptionCleanupRepository::deleteExpiredByPrefix($prefix, self::BATCH_SIZE, true);
        }
        foreach (self::CHALLENGE_KEY_PREFIXES as $keyPrefix) {
            $families['_transient_timeout_' . $keyPrefix] = static fn (): ?int => OptionCleanupRepository::deleteExpiredTransientPairs($keyPrefix, self::CHALLENGE_GRACE_SECONDS, self::BATCH_SIZE);
        }

        foreach ($families as $prefix => $deleteBatch) {
            $drained = false;
            for ($i = 0; $i < self::MAX_BATCHES_PER_PREFIX; $i++) {
                if ($clock() >= $deadline) {
                    return ['deleted' => $deleted, 'failed' => $failed, 'backlog' => true];
                }

                $n = $deleteBatch();
                if ($n === null) {
                    $failed[] = $prefix;
                    $drained  = true; // stop this prefix; not a backlog signal
                    break;
                }

                $deleted += $n;
                if ($n < self::BATCH_SIZE) {
                    $drained = true;
                    break;
                }
            }

            if (!$drained) {
                $backlog = true;
            }
        }

        return ['deleted' => $deleted, 'failed' => $failed, 'backlog' => $backlog];
    }
}
