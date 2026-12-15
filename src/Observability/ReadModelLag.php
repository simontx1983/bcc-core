<?php
/**
 * ReadModelLag — what bcc-core can honestly say about read-model lag.
 *
 * The /system/health `read_model` block and /system/ping check 4 were written
 * against an object-cache entry (`bcc_rm_dirty_pages`, group `bcc_rm_sync`)
 * holding the timestamps of dirty pages. Nothing writes that entry: bcc-trust
 * keeps per-page `dirty:{id}` flags and a durable DB queue instead. So the
 * block read 0 and the ping check read "ok" for ever, which looked like a
 * measurement of a healthy read model and was not.
 *
 * This class keeps the same reading but refuses to report 0 / ok when there
 * is nothing to read: a missing or non-array entry is "not measured". The
 * signal itself is deliberately left alone, and so is when the public ping
 * answers 503 (a not-measured check never counts as unhealthy, exactly as the
 * old "ok" did not). Making the lag real — bcc-trust exposing the age of its
 * oldest dirty row through a core read interface, like
 * RecalcQueueReadInterface — is a separate, parked follow-up.
 *
 * Pure: no WordPress calls, so it is unit-tested directly.
 *
 * @package BCC\Core\Observability
 */

declare(strict_types=1);

namespace BCC\Core\Observability;

final class ReadModelLag
{
    /** Where a measured value came from. */
    public const SOURCE_OBJECT_CACHE = 'object_cache';

    /** There is no signal to read; the figures are null, never 0. */
    public const SOURCE_NOT_MEASURED = 'not_measured';

    /** Ping check values. */
    public const CHECK_OK           = 'ok';
    public const CHECK_STUCK        = 'stuck';
    public const CHECK_NOT_MEASURED = 'not_measured';

    /** Oldest dirty page older than this reads as stuck. */
    public const STUCK_AFTER_SECONDS = 600;

    /**
     * The `/system/health` `read_model` block.
     *
     * @param mixed $dirtySet The raw `bcc_rm_dirty_pages` cache value: a list of dirty-since timestamps, or false/anything else when absent.
     * @return array{dirty_pages: int|null, max_age_seconds: int|null, source: string}
     */
    public static function snapshot($dirtySet, int $now): array
    {
        if (!is_array($dirtySet)) {
            return [
                'dirty_pages'     => null,
                'max_age_seconds' => null,
                'source'          => self::SOURCE_NOT_MEASURED,
            ];
        }

        return [
            'dirty_pages'     => count($dirtySet),
            'max_age_seconds' => self::oldestAge($dirtySet, $now),
            'source'          => self::SOURCE_OBJECT_CACHE,
        ];
    }

    /**
     * `/system/ping` check 4. Only an actual reading can say "stuck"; no
     * reading is "not_measured", not "ok".
     *
     * @param mixed $dirtySet See snapshot().
     */
    public static function pingCheck($dirtySet, int $now): string
    {
        if (!is_array($dirtySet)) {
            return self::CHECK_NOT_MEASURED;
        }

        return self::oldestAge($dirtySet, $now) > self::STUCK_AFTER_SECONDS
            ? self::CHECK_STUCK
            : self::CHECK_OK;
    }

    /**
     * Age in seconds of the oldest entry; 0 for an empty set.
     *
     * @param array<mixed> $dirtySet
     */
    private static function oldestAge(array $dirtySet, int $now): int
    {
        if ($dirtySet === []) {
            return 0;
        }

        return $now - (int) min($dirtySet);
    }
}
