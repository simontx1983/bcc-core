<?php

declare(strict_types=1);

namespace BCC\Core\Tests\Repositories;

use BCC\Core\Repositories\PeepSoHashtagRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * F-168: the public trending list ranks tags by how many posts ANYONE can
 * see carry them, not by PeepSo's `ht_count` (which counts closed/secret
 * group posts, members-only and private posts too).
 *
 * The SQL's meaning (a hidden-only tag is absent, a mixed tag's count drops
 * the hidden posts) is proven against real MySQL in bcc-trust's integration
 * suite, which loads this repository. This file pins what a fake $wpdb can:
 * the bound candidate read, the visibility predicates present in the
 * statement, the ranking/zero-drop/limit logic, the cache and fail-closed.
 */
#[CoversClass(PeepSoHashtagRepository::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class PublicTrendingHashtagsTest extends TestCase
{
    protected function setUp(): void
    {
        require_once __DIR__ . '/Stubs/public-trending-stubs.php';
        require_once __DIR__ . '/Stubs/nonopen-groups-seed.php';
        \BccTestPersistentCache::reset();
        bcc_test_seed_nonopen_groups([]); // no non-open group unless a test says so
        $GLOBALS['wpdb'] = new \PublicTrendingFakeWpdb();
        $GLOBALS['__pt'] = ['transients' => [], 'local' => [], 'ttl' => [], 'results' => [], 'sql' => []];
    }

    /** @param list<string> $names */
    private static function candidates(array $names): array
    {
        return array_map(static fn (string $n): object => (object) ['ht_name' => $n], $names);
    }

    /** @param list<int> $counts */
    private static function totals(array $counts): array
    {
        $row = [];
        foreach ($counts as $i => $c) {
            $row['c' . $i] = (string) $c; // MySQL hands SUMs back as strings
        }
        return [(object) $row];
    }

    /** @return list<array{0: string, 1: int}> */
    private static function pairs(array $rows): array
    {
        return array_map(static fn (object $r): array => [$r->ht_name, $r->ht_count], $rows);
    }

    /** @return array<string, mixed> the stored ranking entry, as written */
    private static function storedCopy(): array
    {
        $copy = $GLOBALS['__pt']['transients'][PeepSoHashtagRepository::PUBLIC_CACHE_KEY] ?? null;
        self::assertIsArray($copy, 'a ranking is stored');
        return $copy;
    }

    /**
     * Store a ranking counted $ageSeconds ago, under bust stamp $bust.
     *
     * @param list<array{0: string, 1: int}> $pairs
     */
    private static function storeCopy(array $pairs, int $ageSeconds, bool $cacheable = true, string $bust = ''): void
    {
        $GLOBALS['__pt']['transients'][PeepSoHashtagRepository::PUBLIC_CACHE_KEY] = [
            'ranking'   => $pairs,
            'built_at'  => time() - $ageSeconds,
            'cacheable' => $cacheable,
            'bust'      => $bust,
        ];
    }

    private static function lockKey(): string
    {
        return PeepSoHashtagRepository::REFRESH_LOCK_GROUP . ':' . PeepSoHashtagRepository::REFRESH_LOCK;
    }

    /** Another request is recounting. */
    private static function holdLock(): void
    {
        \BccTestPersistentCache::$store[self::lockKey()] = 1;
    }

    /** A bust stamp written by an EARLIER request: in the shared store only. */
    private static function seedStamp(string $stamp): void
    {
        $GLOBALS['__pt']['transients'][PeepSoHashtagRepository::PUBLIC_BUST_KEY] = $stamp;
        \BccTestPersistentCache::$store['transient:' . PeepSoHashtagRepository::PUBLIC_BUST_KEY] = $stamp;
    }

    /** The stamp the shared store holds now. */
    private static function sharedStamp(): mixed
    {
        return $GLOBALS['__pt']['transients'][PeepSoHashtagRepository::PUBLIC_BUST_KEY] ?? null;
    }

    /** A group's privacy changes in ANOTHER request: only the shared store sees it. */
    private static function bustInAnotherRequest(): void
    {
        bcc_test_pt_in_another_request(static function (): void {
            PeepSoHashtagRepository::bustPublicTrendingCache();
        });
    }

    /** The next request starts: nothing is in its in-memory copy yet. */
    private static function newRequest(): void
    {
        $GLOBALS['__pt']['local'] = [];
    }

    /**
     * A scripted answer to the stamp's option-row read (no persistent object
     * cache): the row as the shared store holds it when the query runs.
     */
    private static function stampRow(): \Closure
    {
        return static function (): array {
            $stamp = $GLOBALS['__pt']['transients'][PeepSoHashtagRepository::PUBLIC_BUST_KEY] ?? null;
            return is_string($stamp) ? [(object) ['option_value' => $stamp]] : [];
        };
    }

    /** @return list<mixed> every ranking value written, in order */
    private static function rankingWrites(): array
    {
        $out = [];
        foreach ($GLOBALS['__pt']['sets'] ?? [] as [$key, $value]) {
            if ($key === PeepSoHashtagRepository::PUBLIC_CACHE_KEY) {
                $out[] = $value;
            }
        }
        return $out;
    }

    public function testRanksByPublicCountAndDropsTagsWithNoPublicPost(): void
    {
        // PeepSo's order: hidden (most ht_count, every post hidden), mixed, small.
        $GLOBALS['__pt']['results'] = [self::candidates(['hidden', 'mixed', 'small']), self::totals([0, 2, 3])];

        $rows = PeepSoHashtagRepository::getTrendingPubliclyVisible(10);

        self::assertSame([['small', 3], ['mixed', 2]], self::pairs($rows));
    }

    public function testATieKeepsPeepSosOrder(): void
    {
        $GLOBALS['__pt']['results'] = [self::candidates(['first', 'second']), self::totals([4, 4])];

        self::assertSame([['first', 4], ['second', 4]], self::pairs(PeepSoHashtagRepository::getTrendingPubliclyVisible(10)));
    }

    public function testTheCandidateReadIsBoundedAndTheRecountIsOneGatedStatement(): void
    {
        $GLOBALS['__pt']['results'] = [self::candidates(['a_b', 'c']), self::totals([1, 1])];

        PeepSoHashtagRepository::getTrendingPubliclyVisible(5);

        self::assertCount(2, $GLOBALS['__pt']['sql'], 'one candidate read + ONE recount, not a query per tag');
        [$candidateSql, $recountSql] = $GLOBALS['__pt']['sql'];

        self::assertStringContainsString('LIMIT ' . PeepSoHashtagRepository::PUBLIC_CANDIDATES, $candidateSql);
        self::assertStringContainsString("WHERE ht_count > 0", $candidateSql);

        // PeepSo's match: wrapped in spaces, LIKE '% #tag %', wildcards escaped.
        self::assertStringContainsString("LIKE '% #a\\_b %'), 0) AS c0", $recountSql);
        self::assertStringContainsString("LIKE '% #c %'), 0) AS c1", $recountSql);
        self::assertStringContainsString("CONCAT(' ', REPLACE(REPLACE(REPLACE(REPLACE(p.post_content, CHAR(9), ' '), CHAR(13), ' '), CHAR(10), ' '), CHAR(194, 160 USING utf8mb4), ' '), ' ')", $recountSql);
        // The visibility gate, every part of it.
        foreach ([
            "p.post_type = 'peepso-post'",
            "p.post_status = 'publish'",
            "(NOT EXISTS (SELECT 1 FROM wp_postmeta gx_pm WHERE gx_pm.post_id = p.ID AND gx_pm.meta_key = 'peepso_group_id') OR (EXISTS (SELECT 1 FROM wp_postmeta vis_pm WHERE vis_pm.post_id = p.ID AND vis_pm.meta_key = '_bcc_post_visibility' AND CAST(vis_pm.meta_value AS BINARY) IN ('public_all')) AND NOT EXISTS (SELECT 1 FROM wp_postmeta vis_pm_x WHERE vis_pm_x.post_id = p.ID AND vis_pm_x.meta_key = '_bcc_post_visibility' AND (vis_pm_x.meta_value IS NULL OR CAST(vis_pm_x.meta_value AS BINARY) NOT IN ('public_all')))))",
            'FROM wp_posts p LEFT JOIN wp_peepso_users pu ON pu.usr_id = p.post_author WHERE',
            'COALESCE(pu.usr_profile_acc, 10)',
            'IF(a_pub.act_access IS NULL OR a_pub.act_access <= 0, 10, a_pub.act_access)',
            'NOT EXISTS (SELECT 1 FROM wp_peepso_activities a_hid',
            // Each subquery reads its OWN alias. A mix-up (a_hid's level
            // built on a_pub) would only fail on MySQL, at runtime.
            'IF(a_hid.act_access IS NULL OR a_hid.act_access <= 0, 10, a_hid.act_access)',
            // The feed's range ladder: <= 10 is public, anything above hides.
            ' <= 10) AND NOT EXISTS',
            ') > 10)',
        ] as $fragment) {
            self::assertStringContainsString($fragment, $recountSql);
        }
    }

    public function testNoNonOpenGroupAddsNoSyndicationClause(): void
    {
        $GLOBALS['__pt']['results'] = [self::candidates(['a']), self::totals([1])];

        PeepSoHashtagRepository::getTrendingPubliclyVisible(5);

        self::assertStringNotContainsString('gsg_', $GLOBALS['__pt']['sql'][1]);
    }

    /** F-23 / Gate 12: the shared GroupSyndicationGate predicate, its params bound after the LIKE ones. */
    public function testTheSharedSyndicationGateIsAppliedWithItsParams(): void
    {
        bcc_test_seed_nonopen_groups([7, 9]);
        $GLOBALS['__pt']['results'] = [self::candidates(['a']), self::totals([1])];

        PeepSoHashtagRepository::getTrendingPubliclyVisible(5);

        $gate = \BCC\Core\Feed\GroupSyndicationGate::sqlPredicate('wp_postmeta', [7, 9], 'p');
        $rendered = (new \PublicTrendingFakeWpdb())->prepare($gate['where'], ...$gate['params']);
        self::assertStringContainsString('AND ' . $rendered . ' AND EXISTS (SELECT 1 FROM wp_peepso_activities a_pub', $GLOBALS['__pt']['sql'][1]);
        self::assertStringContainsString("IN ('7','9')", $GLOBALS['__pt']['sql'][1]);
    }

    /** The non-open lookup cannot answer → the gate's fail-closed form (only made-while-non-open group posts pass). */
    public function testAnUnanswerableNonOpenLookupFailsClosed(): void
    {
        \BccTestPersistentCache::reset(); // cache miss → the lookup queries, and that query fails
        $GLOBALS['__pt']['results'] = [self::candidates(['a']), false, self::totals([1])];

        self::assertSame([['a', 1]], self::pairs(PeepSoHashtagRepository::getTrendingPubliclyVisible(5)));

        $gate = \BCC\Core\Feed\GroupSyndicationGate::sqlPredicate('wp_postmeta', null, 'p');
        $rendered = vsprintf(str_replace('%s', "'%s'", $gate['where']), $gate['params']);
        self::assertStringContainsString('AND ' . (string) preg_replace('/\s+/', ' ', $rendered) . ' AND EXISTS', $GLOBALS['__pt']['sql'][2]);
    }

    /**
     * The fail-closed ranking above is an UNDERCOUNT (open groups' public_all
     * posts drop too): served, and cached only for DEGRADED_CACHE_TTL. That
     * short cache still absorbs a burst (a persistent lookup failure must not
     * rerun the aggregate per request); once it expires and the lookup
     * answers, the recount is cached for the full PUBLIC_CACHE_TTL.
     */
    public function testARankingCountedWithoutTheNonOpenSetIsCachedOnlyBriefly(): void
    {
        self::assertLessThan(PeepSoHashtagRepository::PUBLIC_CACHE_TTL, PeepSoHashtagRepository::DEGRADED_CACHE_TTL);

        \BccTestPersistentCache::reset(); // cache miss → the lookup queries, and that query fails
        $GLOBALS['__pt']['results'] = [self::candidates(['a']), false, self::totals([1])];

        self::assertSame([['a', 1]], self::pairs(PeepSoHashtagRepository::getTrendingPubliclyVisible(5)));
        self::assertSame(
            PeepSoHashtagRepository::DEGRADED_CACHE_TTL + PeepSoHashtagRepository::STALE_GRACE,
            $GLOBALS['__pt']['ttl'][PeepSoHashtagRepository::PUBLIC_CACHE_KEY],
            'the degraded ranking is cached, but only briefly'
        );
        self::assertFalse(self::storedCopy()['cacheable']);

        // Within that window: served from the cache, no aggregate rerun.
        $before = count($GLOBALS['__pt']['sql']);
        self::assertSame([['a', 1]], self::pairs(PeepSoHashtagRepository::getTrendingPubliclyVisible(5)));
        self::assertCount($before, $GLOBALS['__pt']['sql'], 'a repeat request inside the short TTL does not recount');

        // The short entry expires and the lookup answers again (seeded): the
        // next request recounts and caches for the full TTL.
        unset($GLOBALS['__pt']['transients'][PeepSoHashtagRepository::PUBLIC_CACHE_KEY]);
        self::newRequest();
        bcc_test_seed_nonopen_groups([]);
        $GLOBALS['__pt']['results'] = [self::candidates(['a', 'b']), self::totals([1, 2])];

        self::assertSame([['b', 2], ['a', 1]], self::pairs(PeepSoHashtagRepository::getTrendingPubliclyVisible(5)));
        self::assertCount($before + 2, $GLOBALS['__pt']['sql'], 'recounted');
        self::assertSame(PeepSoHashtagRepository::PUBLIC_CACHE_TTL + PeepSoHashtagRepository::STALE_GRACE, $GLOBALS['__pt']['ttl'][PeepSoHashtagRepository::PUBLIC_CACHE_KEY]);
        self::assertTrue(self::storedCopy()['cacheable']);
    }

    public function testTheRankingIsCachedOnceAndTheLimitOnlySlicesIt(): void
    {
        $GLOBALS['__pt']['results'] = [self::candidates(['x', 'y', 'z']), self::totals([3, 2, 1])];

        self::assertSame([['x', 3]], self::pairs(PeepSoHashtagRepository::getTrendingPubliclyVisible(1)));
        self::assertSame(
            PeepSoHashtagRepository::PUBLIC_CACHE_TTL + PeepSoHashtagRepository::STALE_GRACE,
            $GLOBALS['__pt']['ttl'][PeepSoHashtagRepository::PUBLIC_CACHE_KEY],
            'kept for the grace after it goes stale'
        );

        $queries = count($GLOBALS['__pt']['sql']);
        self::assertSame([['x', 3], ['y', 2], ['z', 1]], self::pairs(PeepSoHashtagRepository::getTrendingPubliclyVisible(20)));
        self::assertCount($queries, $GLOBALS['__pt']['sql'], 'served from the cache');
    }

    public function testTheLimitIsClamped(): void
    {
        $names = array_map(static fn (int $i): string => 't' . $i, range(0, 29));
        $GLOBALS['__pt']['results'] = [self::candidates($names), self::totals(array_fill(0, 30, 1))];

        self::assertCount(20, PeepSoHashtagRepository::getTrendingPubliclyVisible(500));
        self::assertCount(1, PeepSoHashtagRepository::getTrendingPubliclyVisible(0));
    }

    /** @return iterable<string, array{0: list<mixed>}> */
    public static function failures(): iterable
    {
        yield 'candidate read fails'               => [[false]];
        yield 'candidate read sets last_error'     => [[['error' => 'gone away']]];
        yield 'recount fails (stale last_result)'  => [[self::candidates(['a']), false]];
        yield 'recount sets last_error'            => [[self::candidates(['a']), ['error' => 'gone away']]];
    }

    /** @param list<mixed> $results */
    #[\PHPUnit\Framework\Attributes\DataProvider('failures')]
    public function testAFailedReadFailsClosedAndIsNotCached(array $results): void
    {
        $GLOBALS['__pt']['results'] = $results;

        self::assertSame([], PeepSoHashtagRepository::getTrendingPubliclyVisible(10));
        self::assertArrayNotHasKey(PeepSoHashtagRepository::PUBLIC_CACHE_KEY, $GLOBALS['__pt']['transients']);
    }

    public function testABustDropsTheCachedRankingSoTheNextReadRecounts(): void
    {
        // A group's privacy changed: the cached ranking still counts its posts.
        $GLOBALS['__pt']['results'] = [self::candidates(['secretish', 'open']), self::totals([5, 1])];
        self::assertSame([['secretish', 5], ['open', 1]], self::pairs(PeepSoHashtagRepository::getTrendingPubliclyVisible(10)));

        PeepSoHashtagRepository::bustPublicTrendingCache();

        self::assertArrayNotHasKey(PeepSoHashtagRepository::PUBLIC_CACHE_KEY, $GLOBALS['__pt']['transients']);
        $GLOBALS['__pt']['results'] = [self::candidates(['secretish', 'open']), self::totals([0, 1])];
        self::assertSame([['open', 1]], self::pairs(PeepSoHashtagRepository::getTrendingPubliclyVisible(10)), 'recounted, not served stale');
    }

    public function testACacheEntryOfAnotherShapeIsRecomputed(): void
    {
        $GLOBALS['__pt']['transients'][PeepSoHashtagRepository::PUBLIC_CACHE_KEY] = [['ht_name' => 'old', 'ht_count' => '9']];
        $GLOBALS['__pt']['results'] = [self::candidates(['new']), self::totals([1])];

        self::assertSame([['new', 1]], self::pairs(PeepSoHashtagRepository::getTrendingPubliclyVisible(10)));
    }

    public function testAVersionOneEntryIsNotReadAsARanking(): void
    {
        // The v1 shape: a bare list of [name, count] pairs.
        $GLOBALS['__pt']['transients'][PeepSoHashtagRepository::PUBLIC_CACHE_KEY] = [['old', 9]];
        $GLOBALS['__pt']['results'] = [self::candidates(['new']), self::totals([1])];

        self::assertSame([['new', 1]], self::pairs(PeepSoHashtagRepository::getTrendingPubliclyVisible(10)));
    }

    // ── Serve-stale with one recount (B5c-1) ──────────────────────────

    public function testAFreshCopyIsServedWithoutACountOrTheLock(): void
    {
        self::storeCopy([['a', 2]], PeepSoHashtagRepository::PUBLIC_CACHE_TTL - 5);

        self::assertSame([['a', 2]], self::pairs(PeepSoHashtagRepository::getTrendingPubliclyVisible(10)));
        self::assertSame([], $GLOBALS['__pt']['sql']);
        self::assertArrayNotHasKey(self::lockKey(), \BccTestPersistentCache::$store);
    }

    public function testAStaleCopyIsServedWhileAnotherRequestRecounts(): void
    {
        self::storeCopy([['a', 2]], PeepSoHashtagRepository::PUBLIC_CACHE_TTL + 1);
        self::holdLock();

        self::assertSame([['a', 2]], self::pairs(PeepSoHashtagRepository::getTrendingPubliclyVisible(10)));
        self::assertSame([], $GLOBALS['__pt']['sql'], 'no second recount while one runs');
        self::assertSame([], self::rankingWrites());
    }

    public function testTheRequestThatTakesTheLockRecountsAStaleCopy(): void
    {
        self::storeCopy([['a', 2]], PeepSoHashtagRepository::PUBLIC_CACHE_TTL + 1);
        $GLOBALS['__pt']['results'] = [self::candidates(['a', 'b']), self::totals([2, 7])];

        self::assertSame([['b', 7], ['a', 2]], self::pairs(PeepSoHashtagRepository::getTrendingPubliclyVisible(10)));
        self::assertCount(2, $GLOBALS['__pt']['sql']);
        self::assertArrayHasKey(self::lockKey(), \BccTestPersistentCache::$store, 'the recounting request took the lock');
        self::assertGreaterThanOrEqual(time() - 1, self::storedCopy()['built_at'], 'the new ranking is fresh');
        self::assertSame([['b', 7], ['a', 2]], self::storedCopy()['ranking']);
    }

    public function testADegradedCopyGoesStaleAfterTheShortTtl(): void
    {
        self::storeCopy([['a', 1]], PeepSoHashtagRepository::DEGRADED_CACHE_TTL - 5, false);
        self::assertSame([['a', 1]], self::pairs(PeepSoHashtagRepository::getTrendingPubliclyVisible(10)));
        self::assertSame([], $GLOBALS['__pt']['sql'], 'still fresh');

        // A later request, once that copy is past the short TTL.
        self::newRequest();
        self::storeCopy([['a', 1]], PeepSoHashtagRepository::DEGRADED_CACHE_TTL + 1, false);
        $GLOBALS['__pt']['results'] = [self::candidates(['a', 'b']), self::totals([1, 3])];
        self::assertSame([['b', 3], ['a', 1]], self::pairs(PeepSoHashtagRepository::getTrendingPubliclyVisible(10)));
        self::assertTrue(self::storedCopy()['cacheable']);
    }

    public function testAFailedRecountServesTheStaleCopyStoresNothingAndKeepsTheLock(): void
    {
        self::storeCopy([['a', 2]], PeepSoHashtagRepository::PUBLIC_CACHE_TTL + 1);
        $GLOBALS['__pt']['results'] = [false];

        self::assertSame([['a', 2]], self::pairs(PeepSoHashtagRepository::getTrendingPubliclyVisible(10)));
        self::assertSame([], self::rankingWrites(), 'a failed read is never cached');
        self::assertArrayHasKey(self::lockKey(), \BccTestPersistentCache::$store, 'kept: one retry per lock TTL, not one per request');
    }

    public function testAMissCountsEvenWhileAnotherRequestHoldsTheLock(): void
    {
        self::holdLock();
        $GLOBALS['__pt']['results'] = [self::candidates(['a']), self::totals([4])];

        self::assertSame([['a', 4]], self::pairs(PeepSoHashtagRepository::getTrendingPubliclyVisible(10)), 'no copy to serve, so no empty rail');
    }

    // ── A bust voids every count it can reach ─────────────────────────
    //
    // Each bust below comes from ANOTHER request (trap 48): it writes only
    // the shared store, never this request's in-memory copy of the stamp.
    // Most start from a stamp an earlier bust left, which this request has
    // already read into its copy: the case an ordinary transient re-read
    // cannot see (trap 23).

    public function testAfterABustTheNextRequestRecountsEvenWhileTheLockIsHeld(): void
    {
        $GLOBALS['__pt']['results'] = [self::candidates(['secretish', 'open']), self::totals([5, 1])];
        PeepSoHashtagRepository::getTrendingPubliclyVisible(10);
        self::holdLock();

        self::bustInAnotherRequest();

        self::newRequest();
        $GLOBALS['__pt']['results'] = [self::candidates(['secretish', 'open']), self::totals([0, 1])];
        self::assertSame([['open', 1]], self::pairs(PeepSoHashtagRepository::getTrendingPubliclyVisible(10)));
    }

    public function testARecountThatABustInterruptsIsNotStoredAndCountsAgain(): void
    {
        self::seedStamp('before');
        $GLOBALS['__pt']['results'] = [
            self::candidates(['secretish', 'open']),
            // The group turns secret in another request WHILE the aggregate
            // runs: this count still includes its posts.
            static function (): array {
                self::bustInAnotherRequest();
                return self::totals([5, 1]);
            },
            self::candidates(['secretish', 'open']),
            self::totals([0, 1]),
        ];

        self::assertSame([['open', 1]], self::pairs(PeepSoHashtagRepository::getTrendingPubliclyVisible(10)), 'not returned');

        $writes = self::rankingWrites();
        self::assertCount(1, $writes, 'the interrupted count was never stored');
        self::assertSame([['open', 1]], $writes[0]['ranking']);
        self::assertNotSame('before', self::sharedStamp());
        self::assertSame(self::sharedStamp(), $writes[0]['bust'], 'stored under the stamp of the bust it was counted after');
    }

    public function testABustDuringEveryAttemptFailsClosedAndStoresNothing(): void
    {
        self::seedStamp('before');
        $interrupted = static function (): array {
            self::bustInAnotherRequest();
            return self::totals([5]);
        };
        $GLOBALS['__pt']['results'] = [self::candidates(['secretish']), $interrupted, self::candidates(['secretish']), $interrupted];

        self::assertSame([], PeepSoHashtagRepository::getTrendingPubliclyVisible(10));
        self::assertSame([], self::rankingWrites());
    }

    public function testAStaleCopyIsNotServedWhenABustLandsDuringItsFailedRecount(): void
    {
        self::seedStamp('before');
        self::storeCopy([['secretish', 5]], PeepSoHashtagRepository::PUBLIC_CACHE_TTL + 1, true, 'before');
        $GLOBALS['__pt']['results'] = [
            static function (): bool {
                self::bustInAnotherRequest();
                return false; // and the candidate read fails
            },
        ];

        self::assertSame([], PeepSoHashtagRepository::getTrendingPubliclyVisible(10));
    }

    public function testARecountStoresUnderTheStampCurrentWhenItStarts(): void
    {
        // This request reads the stale copy (and its stamp); another request
        // busts before this one's recount starts.
        self::seedStamp('before');
        self::storeCopy([['secretish', 5]], PeepSoHashtagRepository::PUBLIC_CACHE_TTL + 1, true, 'before');
        $GLOBALS['__pt']['on_lock'] = static function (): void {
            self::bustInAnotherRequest();
        };
        $GLOBALS['__pt']['results'] = [self::candidates(['secretish', 'open']), self::totals([0, 1])];

        self::assertSame([['open', 1]], self::pairs(PeepSoHashtagRepository::getTrendingPubliclyVisible(10)));
        self::assertSame(self::sharedStamp(), self::storedCopy()['bust'], 'counted after the bust, so stored under its stamp');

        // So the next request is served it, with no second count.
        self::newRequest();
        $queries = count($GLOBALS['__pt']['sql']);
        self::assertSame([['open', 1]], self::pairs(PeepSoHashtagRepository::getTrendingPubliclyVisible(10)));
        self::assertCount($queries, $GLOBALS['__pt']['sql']);
    }

    public function testACopyCountedBeforeTheLatestBustIsNeverServed(): void
    {
        // A recount passed its check, then a bust landed before its write:
        // the copy carries the stamp from before the bust.
        self::storeCopy([['secretish', 5]], 1, true, 'before');
        self::seedStamp('after');
        $GLOBALS['__pt']['results'] = [self::candidates(['secretish', 'open']), self::totals([0, 1])];

        self::assertSame([['open', 1]], self::pairs(PeepSoHashtagRepository::getTrendingPubliclyVisible(10)));
        self::assertSame('after', self::storedCopy()['bust']);
    }

    // ── Without a persistent object cache: the stamp's own row ────────

    public function testWithoutAPersistentObjectCacheTheStampIsReadFromItsRow(): void
    {
        $GLOBALS['__pt']['ext'] = false;
        self::seedStamp('before');
        // The autoloaded stamp, as this request loaded its options at start.
        $GLOBALS['__pt']['local'][PeepSoHashtagRepository::PUBLIC_BUST_KEY] = 'before';
        $GLOBALS['__pt']['results'] = [
            self::stampRow(),
            self::candidates(['secretish', 'open']),
            static function (): array {
                self::bustInAnotherRequest();
                return self::totals([5, 1]);
            },
            self::stampRow(),
            self::stampRow(),
            self::candidates(['secretish', 'open']),
            self::totals([0, 1]),
            self::stampRow(),
        ];

        self::assertSame([['open', 1]], self::pairs(PeepSoHashtagRepository::getTrendingPubliclyVisible(10)));
        self::assertCount(1, self::rankingWrites());
        self::assertSame(
            "SELECT option_value FROM wp_options WHERE option_name = '_transient_" . PeepSoHashtagRepository::PUBLIC_BUST_KEY . "' LIMIT 1",
            $GLOBALS['__pt']['sql'][0]
        );
    }

    public function testAStampThatCannotBeReadFailsClosed(): void
    {
        $GLOBALS['__pt']['ext'] = false;
        $GLOBALS['__pt']['results'] = [false, self::candidates(['open']), self::totals([1]), self::stampRow()];

        self::assertSame([], PeepSoHashtagRepository::getTrendingPubliclyVisible(10));
        self::assertSame([], self::rankingWrites());
        self::assertCount(1, $GLOBALS['__pt']['sql'], 'nothing is counted without a stamp to store it under');
    }

    // ── The bust itself ───────────────────────────────────────────────

    public function testEveryBustWritesANewStamp(): void
    {
        PeepSoHashtagRepository::bustPublicTrendingCache();
        $first = $GLOBALS['__pt']['transients'][PeepSoHashtagRepository::PUBLIC_BUST_KEY];
        PeepSoHashtagRepository::bustPublicTrendingCache();

        self::assertIsString($first);
        self::assertNotSame($first, $GLOBALS['__pt']['transients'][PeepSoHashtagRepository::PUBLIC_BUST_KEY]);
    }

    public function testAFailedStampWriteIsLoggedAndTheCopyIsStillDropped(): void
    {
        $log = (string) tempnam(sys_get_temp_dir(), 'bcctrend');
        foreach (['initialised' => true, 'log_file' => $log] as $name => $value) {
            $p = new \ReflectionProperty(\BCC\Core\Log\Logger::class, $name);
            $p->setAccessible(true);
            $p->setValue(null, $value);
        }
        self::storeCopy([['a', 1]], 1);
        $GLOBALS['__pt']['fail_set'][PeepSoHashtagRepository::PUBLIC_BUST_KEY] = true;

        PeepSoHashtagRepository::bustPublicTrendingCache();

        self::assertArrayNotHasKey(PeepSoHashtagRepository::PUBLIC_CACHE_KEY, $GLOBALS['__pt']['transients'], 'the bust still drops the copy');
        $logged = (string) file_get_contents($log);
        @unlink($log);
        self::assertStringContainsString('WARNING', $logged);
        self::assertStringContainsString('the bust stamp could not be written', $logged);
    }
}
