<?php

declare(strict_types=1);

namespace BCC\Core\Repositories\Tests;

use BCC\Core\Repositories\PeepSoGroupRepository;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * Regression pins for the 2026-07-21 admin-audit P1 (bcc-core site):
 * the non-open-groups generation counter must tolerate NUMERIC STRINGS
 * from the object cache.
 *
 * Persistent backends (Redis/Predis, memcached) serialize with
 * maybe_serialize(), so an integer generation written by one PHP
 * process reads back as a numeric string in every other process. The
 * old strict `is_int(...)` guards (a) reset the generation to 0 on
 * every cross-process nonOpenCacheKey() read and (b) re-initialized
 * the counter to 0 inside bustNonOpenGroupIdsCache() before the
 * increment — so privacy-change busts never invalidated
 * getNonOpenGroupIdsStrict() caches.
 *
 * The wp_cache_* shims below simulate the cross-process view (ints
 * stringify on read; Redis INCR semantics). Each test runs in its own
 * subprocess so the shims never leak into the main process. Same
 * simulation lives in bcc-trust's tests/Stubs/object-cache-stubs.php
 * for the sibling fixes (HiddenActivityRepository,
 * BlogChainTagRepository).
 */
#[CoversMethod(PeepSoGroupRepository::class, 'nonOpenCacheKey')]
#[CoversMethod(PeepSoGroupRepository::class, 'bustNonOpenGroupIdsCache')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class PeepSoGroupNonOpenCacheGenTest extends TestCase
{
    private const NUMBER = 1_000_000_000_000_006;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/Stubs/object-cache-stubs.php';
        \BccTestPersistentCache::reset();
    }

    private static function genKeyName(): string
    {
        $ref = new \ReflectionClassConstant(PeepSoGroupRepository::class, 'NONOPEN_CACHE_KEY_GEN');
        $val = $ref->getValue();
        self::assertIsString($val);
        return $val;
    }

    private static function cacheGroupName(): string
    {
        $ref = new \ReflectionClassConstant(PeepSoGroupRepository::class, 'NONOPEN_CACHE_GROUP');
        $val = $ref->getValue();
        self::assertIsString($val);
        return $val;
    }

    private static function nonOpenCacheKey(int $limit): string
    {
        $ref = new ReflectionMethod(PeepSoGroupRepository::class, 'nonOpenCacheKey');
        $ref->setAccessible(true);
        $out = $ref->invoke(null, $limit);
        self::assertIsString($out);
        return $out;
    }

    public function testCacheKeySurvivesStringRoundTrip(): void
    {
        wp_cache_set(self::genKeyName(), self::NUMBER, self::cacheGroupName());
        // Cross-process view: the stub returns a string.
        self::assertSame((string) self::NUMBER, wp_cache_get(self::genKeyName(), self::cacheGroupName()));
        self::assertStringEndsWith(':' . self::NUMBER, self::nonOpenCacheKey(50));
    }

    public function testCacheKeyReadDoesNotResetGeneration(): void
    {
        wp_cache_set(self::genKeyName(), self::NUMBER, self::cacheGroupName());
        self::nonOpenCacheKey(50);
        self::assertStringEndsWith(':' . self::NUMBER, self::nonOpenCacheKey(50));
        self::assertSame(self::NUMBER, \BccTestPersistentCache::raw(self::genKeyName(), self::cacheGroupName()));
    }

    /** A stored number the clock has not reached yet: the bust goes on from it, also when it reads back as a string. */
    public function testBustGoesOnFromAHigherStoredNumber(): void
    {
        $ahead = self::NUMBER * 9;
        wp_cache_set(self::genKeyName(), $ahead, self::cacheGroupName());
        PeepSoGroupRepository::bustNonOpenGroupIdsCache();
        self::assertStringEndsWith(':' . ($ahead + 1), self::nonOpenCacheKey(50));
    }

    public function testBustOnColdCacheStoresAClockNumber(): void
    {
        PeepSoGroupRepository::bustNonOpenGroupIdsCache();
        $stored = (int) \BccTestPersistentCache::raw(self::genKeyName(), self::cacheGroupName());
        self::assertEqualsWithDelta(time(), $stored / 1_000_000, 60);
        self::assertStringEndsWith(':' . $stored, self::nonOpenCacheKey(50));
    }

    /** A cache that keeps nothing: every read gets a number of its own, so no list is found under it. */
    public function testACacheThatRefusesTheNumberGivesNoSharedKey(): void
    {
        \BccTestPersistentCache::$refuseAdds = true;
        $first = self::nonOpenCacheKey(50);
        usleep(10);
        self::assertNotSame($first, self::nonOpenCacheKey(50));
        self::assertStringEndsNotWith(':0', $first);
    }
}
