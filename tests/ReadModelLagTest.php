<?php

declare(strict_types=1);

namespace BCC\Core\Tests\ReadModelLag;

use BCC\Core\Observability\ReadModelLag;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * S-075: /system/health `read_model` and /system/ping check 4 read an object
 * cache entry nothing writes, so they reported 0 and "ok" for ever. With no
 * reading they must say "not measured"; a real reading must still be honoured.
 */
#[CoversClass(ReadModelLag::class)]
final class ReadModelLagTest extends TestCase
{
    private const NOW = 1_800_000_000;

    /** @return iterable<string, array{0: mixed}> what wp_cache_get returns when the entry is absent or malformed */
    public static function noReading(): iterable
    {
        yield 'cache miss (false)' => [false];
        yield 'null'               => [null];
        yield 'a string'           => ['1700000000'];
        yield 'an integer'         => [0];
    }

    /** ⭐ The defect: an absent entry was reported as 0 dirty pages and "ok". */
    #[DataProvider('noReading')]
    public function testNoReadingIsNotMeasuredNeverZero(mixed $dirtySet): void
    {
        self::assertSame(
            ['dirty_pages' => null, 'max_age_seconds' => null, 'source' => 'not_measured'],
            ReadModelLag::snapshot($dirtySet, self::NOW)
        );
        self::assertSame('not_measured', ReadModelLag::pingCheck($dirtySet, self::NOW));
    }

    public function testARealReadingIsCountedAndAged(): void
    {
        $set = [self::NOW - 30, self::NOW - 120, self::NOW - 5];

        self::assertSame(
            ['dirty_pages' => 3, 'max_age_seconds' => 120, 'source' => 'object_cache'],
            ReadModelLag::snapshot($set, self::NOW)
        );
    }

    /** An empty list IS a reading: nothing is dirty. */
    public function testAnEmptySetIsMeasuredAsNothingDirty(): void
    {
        self::assertSame(
            ['dirty_pages' => 0, 'max_age_seconds' => 0, 'source' => 'object_cache'],
            ReadModelLag::snapshot([], self::NOW)
        );
        self::assertSame('ok', ReadModelLag::pingCheck([], self::NOW));
    }

    public function testThePingCheckSaysStuckOnlyPastTheThreshold(): void
    {
        $edge = ReadModelLag::STUCK_AFTER_SECONDS;

        self::assertSame(600, $edge, 'the ping threshold has not moved');
        self::assertSame('ok', ReadModelLag::pingCheck([self::NOW - $edge], self::NOW), 'exactly at the threshold is not yet stuck');
        self::assertSame('stuck', ReadModelLag::pingCheck([self::NOW - $edge - 1], self::NOW));
        self::assertSame('stuck', ReadModelLag::pingCheck([self::NOW - 5, self::NOW - 9000], self::NOW), 'the OLDEST entry decides');
        self::assertSame('ok', ReadModelLag::pingCheck([self::NOW - 5, self::NOW - 60], self::NOW));
    }

    /**
     * The public ping's HTTP status keeps its meaning: bcc-core.php marks the
     * probe unhealthy only on 'stuck', so 'not_measured' (which replaced the
     * old always-"ok") cannot start returning 503.
     */
    public function testTheEndpointOnlyTreatsStuckAsUnhealthy(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__) . '/bcc-core.php');

        self::assertMatchesRegularExpression(
            "/\\\$checks\['read_model_sync'\]\s*===\s*\\\\BCC\\\\Core\\\\Observability\\\\ReadModelLag::CHECK_STUCK\)\s*\{\s*\\\$healthy\s*=\s*false;/",
            $src,
            'check 4 may only flip $healthy when it reads stuck'
        );
        self::assertStringNotContainsString("'read_model_sync'] = 'ok'", $src, 'no hard-coded ok for check 4');
    }
}
