<?php

declare(strict_types=1);

namespace BCC\Core\PeepSo\Tests;

use BCC\Core\PeepSo\PeepSoMediaCache;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[CoversMethod(PeepSoMediaCache::class, 'cachedAvatarUrls')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class PeepSoCachedAvatarReadTest extends TestCase
{
    protected function setUp(): void
    {
        require_once __DIR__ . '/Stubs/object-cache-stubs.php';
        require_once __DIR__ . '/Stubs/site-url-stubs.php';
        require_once __DIR__ . '/Stubs/cached-avatar-read-stubs.php';
        \BccTestPersistentCache::reset();
        \BccTestSiteUrls::reset();
        \CachedAvatarReadProbe::$reads = [];
    }

    public function testColdReadKeepsOptionalUrlsNullWithoutInitializingOrWriting(): void
    {
        self::assertSame([31 => null, 32 => null], PeepSoMediaCache::cachedAvatarUrls([31, 32]));
        self::assertSame([], \BccTestPersistentCache::$store);
        self::assertSame([
            ['keys' => ['avatar:31', 'avatar:32'], 'group' => 'bcc_core:user_media'],
        ], \CachedAvatarReadProbe::$reads);
    }

    public function testCachedHitsReuseCanonicalOriginWithoutRewritingStoredBytes(): void
    {
        $oldOrigin = 'https://bluecollarcrypto.io/wp-content/avatar.svg';
        $thirdParty = 'https://images.example.test/avatar.jpg';
        wp_cache_set('avatar:31', $oldOrigin, 'bcc_core:user_media');
        wp_cache_set('avatar:32', $thirdParty, 'bcc_core:user_media');

        self::assertSame([
            31 => 'https://cms.bluecollarcrypto.io/wp-content/avatar.svg',
            32 => $thirdParty,
        ], PeepSoMediaCache::cachedAvatarUrls([31, 32]));
        self::assertSame($oldOrigin, \BccTestPersistentCache::raw('avatar:31', 'bcc_core:user_media'));
        self::assertCount(1, \CachedAvatarReadProbe::$reads);
    }

    public function testEmptyAndMalformedCacheValuesAreOptionalAbsence(): void
    {
        foreach ([31 => '', 32 => false, 33 => ['url' => 'not-a-string'], 34 => 123] as $id => $value) {
            wp_cache_set('avatar:' . $id, $value, 'bcc_core:user_media');
        }
        \BccTestPersistentCache::$stringifyIntsOnGet = false;

        self::assertSame(
            [31 => null, 32 => null, 33 => null, 34 => null, 35 => null],
            PeepSoMediaCache::cachedAvatarUrls([31, 32, 33, 34, 35])
        );
        self::assertCount(1, \CachedAvatarReadProbe::$reads);
    }

    public function testOneHundredRawIdsUseOneReadAndOnlyRequestedKeys(): void
    {
        wp_cache_set('avatar:101', 'https://images.example.test/unrequested.jpg', 'bcc_core:user_media');
        $ids = range(1, 100);

        self::assertSame(array_fill_keys($ids, null), PeepSoMediaCache::cachedAvatarUrls($ids));
        self::assertCount(1, \CachedAvatarReadProbe::$reads);
        self::assertCount(100, \CachedAvatarReadProbe::$reads[0]['keys']);
        self::assertNotContains('avatar:101', \CachedAvatarReadProbe::$reads[0]['keys']);
    }

    public function testValidDuplicatesDoNotMultiplyReads(): void
    {
        self::assertSame([31 => null, 32 => null], PeepSoMediaCache::cachedAvatarUrls([31, 31, 32]));
        self::assertSame(['avatar:31', 'avatar:32'], \CachedAvatarReadProbe::$reads[0]['keys']);
    }

    /** @param list<mixed> $ids */
    #[DataProvider('invalidInputs')]
    public function testInvalidOrRawOverflowInputDoesNotReadCache(array $ids): void
    {
        self::assertSame([], PeepSoMediaCache::cachedAvatarUrls($ids));
        self::assertSame([], \CachedAvatarReadProbe::$reads);
    }

    /** @return iterable<string,array{list<mixed>}> */
    public static function invalidInputs(): iterable
    {
        yield 'empty' => [[]];
        yield 'zero' => [[0]];
        yield 'negative' => [[-1]];
        yield 'numeric string' => [['31']];
        yield 'float' => [[31.0]];
        yield 'null' => [[null]];
        yield 'boolean' => [[true]];
        yield 'invalid after valid' => [[31, '32']];
        yield 'unique raw overflow' => [range(1, 101)];
        yield 'duplicate raw overflow' => [array_fill(0, 101, 31)];
    }
}
