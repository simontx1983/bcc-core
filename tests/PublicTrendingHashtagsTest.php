<?php

declare(strict_types=1);

namespace BCC\Core\Tests\Repositories;

use BCC\Core\Repositories\PeepSoGroupRepository;
use BCC\Core\Repositories\PeepSoHashtagRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversMethod;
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
 *
 * A bust here is what really happens when a group turns secret in another
 * request: the database changes, the group deny list's generation is
 * bumped, then the trending stamp is written; this request's in-memory
 * copies see none of it (trap 23). Where it matters, the aggregate's answer
 * comes from the statement it is given (countsBySql()), so a ranking is only
 * right when the count really excluded the secret group.
 */
#[CoversClass(PeepSoHashtagRepository::class)]
#[CoversMethod(PeepSoGroupRepository::class, 'getNonOpenGroupIdsStrict')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class PublicTrendingHashtagsTest extends TestCase
{
    /** The group that turns secret in this file's busts. */
    private const SECRET_GROUP = 42;

    protected function setUp(): void
    {
        require_once __DIR__ . '/Stubs/public-trending-stubs.php';
        require_once __DIR__ . '/Stubs/nonopen-groups-seed.php';
        \BccTestPersistentCache::reset();
        bcc_test_seed_nonopen_groups([]); // no non-open group unless a test says so
        $GLOBALS['wpdb'] = new \PublicTrendingFakeWpdb();
        $GLOBALS['__pt'] = [
            'transients'  => [],
            'local'       => [],
            'local_oc'    => [],
            'ttl'         => [],
            'results'     => [],
            'sql'         => [],
            'nonopen_db'  => [], // the database agrees with the seed: no non-open group
            'nonopen_sql' => [],
        ];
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
    private static function storeCopy(array $pairs, int $ageSeconds, bool $cacheable = true, string $bust = '', string $key = PeepSoHashtagRepository::PUBLIC_CACHE_KEY): void
    {
        $GLOBALS['__pt']['transients'][$key] = [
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

    /**
     * Group SECRET_GROUP turns secret in ANOTHER request, in the order both
     * real callers use (bcc-core.php's privacy-meta closure and
     * PeepSoGroupRepository::bustOnGroupStatusChange()): the privacy write
     * reaches the database, the deny list's generation is bumped, then the
     * trending stamp is written. Only the database and the shared store see
     * it; this request's in-memory copies keep what they held.
     */
    private static function bustInAnotherRequest(): void
    {
        bcc_test_pt_in_another_request(static function (): void {
            if (!in_array(self::SECRET_GROUP, $GLOBALS['__pt']['nonopen_db'], true)) {
                $GLOBALS['__pt']['nonopen_db'][] = self::SECRET_GROUP;
            }
            PeepSoGroupRepository::bustNonOpenGroupIdsCache();
            PeepSoHashtagRepository::bustPublicTrendingCache();
        });
    }

    /**
     * Groups $ids are non-open, as an earlier request left it: the database
     * holds them and the deny list's cache holds the same list.
     *
     * @param list<int> $ids
     */
    private static function nonOpenGroups(array $ids): void
    {
        bcc_test_seed_nonopen_groups($ids);
        $GLOBALS['__pt']['nonopen_db'] = $ids;
    }

    /**
     * The aggregate's answer, from the statement it is given. Tag
     * `secretish` has 5 public_all posts, all in group SECRET_GROUP; tag
     * `open` has 1 post outside any group. The group's posts count only
     * while the statement neither lists the group in its syndication gate
     * nor uses the gate's fail-closed form.
     */
    private static function countsBySql(): \Closure
    {
        return static function (string $sql): array {
            $gated      = str_contains($sql, 'gsg_at.');
            $listed     = preg_match("/gsg_s\.meta_value IN \([^)]*'" . self::SECRET_GROUP . "'/", $sql) === 1;
            $failClosed = $gated && !str_contains($sql, 'gsg_s.meta_value IN');
            return self::totals([$listed || $failClosed ? 0 : 5, 1]);
        };
    }

    /** The next request starts: nothing is in its in-memory copies yet. */
    private static function newRequest(): void
    {
        $GLOBALS['__pt']['local']    = [];
        $GLOBALS['__pt']['local_oc'] = [];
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
            if (in_array($key, [PeepSoHashtagRepository::PUBLIC_CACHE_KEY, PeepSoHashtagRepository::PUBLIC_CACHE_KEY_FEEDS], true)) {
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

    /** By name, as text, never in PeepSo's order; '1e1' and '10' are two names, not one number. */
    public function testATieIsOrderedByName(): void
    {
        $GLOBALS['__pt']['results'] = [self::candidates(['zeta', '1e1', 'alpha', '10', 'top']), self::totals([4, 4, 4, 4, 5])];

        self::assertSame([['top', 5], ['10', 4], ['1e1', 4], ['alpha', 4], ['zeta', 4]], self::pairs(PeepSoHashtagRepository::getTrendingPubliclyVisible(10)));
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

    public function testNoNonOpenGroupAsksOnlyWhetherTheGroupIsPublished(): void
    {
        $GLOBALS['__pt']['results'] = [self::candidates(['a']), self::totals([1])];

        PeepSoHashtagRepository::getTrendingPubliclyVisible(5);

        $published = \BCC\Core\Repositories\PeepSoGroupRepository::everyGroupPublishedSql('wp_postmeta', 'p');
        self::assertStringContainsString(' AND ' . $published . ' AND EXISTS (SELECT 1 FROM wp_peepso_activities a_pub', $GLOBALS['__pt']['sql'][1]);
        self::assertStringNotContainsString('gsg_s.meta_value IN', $GLOBALS['__pt']['sql'][1]);
        self::assertStringNotContainsString('gsg_at', $GLOBALS['__pt']['sql'][1]);
    }

    /**
     * A post of a group that is not published is never counted, whether no
     * group is non-open, some are, or that can't be read. The text is written
     * out here, not taken from the helper that builds it. What it decides for
     * each group status is executed in GroupFactsAllRowSqlTest.
     */
    public function testEveryCountAsksWhetherThePostsGroupsArePublished(): void
    {
        require_once __DIR__ . '/Stubs/throttle-logger-stub.php';
        $asks = "SELECT 1 FROM wp_postmeta gsg_s LEFT JOIN wp_posts gsg_p ON gsg_p.ID = CAST(gsg_s.meta_value AS UNSIGNED)"
            . " AND gsg_p.post_type = 'peepso-group' AND gsg_p.post_status = 'publish'"
            . " WHERE gsg_s.post_id = p.ID AND gsg_s.meta_key = 'peepso_group_id' AND ";
        $fails = 'CAST(gsg_s.meta_value AS SIGNED) > 0 AND gsg_p.ID IS NULL';
        $next  = ' AND EXISTS (SELECT 1 FROM wp_peepso_activities a_pub';

        // [non-open groups (null = can't be read), the gate's start, its end]
        foreach ([
            'none'       => [[], 'AND NOT EXISTS (' . $asks . $fails . ')', $fails . ')' . $next],
            'one'        => [[7], 'AND (NOT EXISTS (' . $asks . "(gsg_s.meta_value IN ('7') OR (" . $fails . '))) OR (', ' AND NOT EXISTS (' . $asks . $fails . ')))' . $next],
            'unreadable' => [null, "AND (NOT EXISTS (SELECT 1 FROM wp_postmeta gsg_g WHERE gsg_g.post_id = p.ID AND gsg_g.meta_key = 'peepso_group_id') OR (", ' AND NOT EXISTS (' . $asks . $fails . ')))' . $next],
        ] as $case => [$groups, $start, $end]) {
            self::newRequest();
            $GLOBALS['__pt']['transients']   = [];
            $GLOBALS['__pt']['sql']          = [];
            $GLOBALS['__pt']['nonopen_fail'] = $groups === null;
            self::nonOpenGroups($groups ?? []);
            $GLOBALS['__pt']['results'] = [self::candidates(['a']), self::totals([1])];

            PeepSoHashtagRepository::getTrendingPubliclyVisible(5);

            $sql = $GLOBALS['__pt']['sql'][1] ?? '';
            self::assertStringContainsString($start, $sql, $case);
            self::assertStringContainsString($end, $sql, $case);
        }
    }

    /**
     * F-23 / Gate 12: the shared GroupSyndicationGate predicate, its params
     * bound after the LIKE ones. The list comes from the database (newest
     * group first, as its ORDER BY asks), not the cache.
     */
    public function testTheSharedSyndicationGateIsAppliedWithItsParams(): void
    {
        self::nonOpenGroups([7, 9]);
        $GLOBALS['__pt']['results'] = [self::candidates(['a']), self::totals([1])];

        PeepSoHashtagRepository::getTrendingPubliclyVisible(5);

        $gate = \BCC\Core\Feed\GroupSyndicationGate::sqlPredicate('wp_postmeta', [9, 7], 'p');
        $rendered = (new \PublicTrendingFakeWpdb())->prepare($gate['where'], ...$gate['params']);
        self::assertStringContainsString('AND ' . $rendered . ' AND EXISTS (SELECT 1 FROM wp_peepso_activities a_pub', $GLOBALS['__pt']['sql'][1]);
        self::assertStringContainsString("IN ('9','7')", $GLOBALS['__pt']['sql'][1]);
        self::assertCount(1, $GLOBALS['__pt']['nonopen_sql'], 'one deny-list read per count');
    }

    /**
     * The non-open lookup cannot answer → the gate's fail-closed form (only
     * made-while-non-open group posts pass). A list in the cache is no
     * fallback: setUp cached "no non-open group", and it is not used.
     */
    public function testAnUnanswerableNonOpenLookupFailsClosed(): void
    {
        require_once __DIR__ . '/Stubs/throttle-logger-stub.php';
        $GLOBALS['__pt']['nonopen_fail'] = true;
        $GLOBALS['__pt']['results'] = [self::candidates(['a']), self::totals([1])];

        self::assertSame([['a', 1]], self::pairs(PeepSoHashtagRepository::getTrendingPubliclyVisible(5)));

        $gate = \BCC\Core\Feed\GroupSyndicationGate::sqlPredicate('wp_postmeta', null, 'p');
        $rendered = vsprintf(str_replace('%s', "'%s'", $gate['where']), $gate['params']);
        self::assertStringContainsString('AND ' . (string) preg_replace('/\s+/', ' ', $rendered) . ' AND EXISTS', $GLOBALS['__pt']['sql'][1]);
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
        require_once __DIR__ . '/Stubs/throttle-logger-stub.php';
        self::assertLessThan(PeepSoHashtagRepository::PUBLIC_CACHE_TTL, PeepSoHashtagRepository::DEGRADED_CACHE_TTL);

        $GLOBALS['__pt']['nonopen_fail'] = true; // the lookup's query fails
        $GLOBALS['__pt']['results'] = [self::candidates(['a']), self::totals([1])];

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

        // The short entry expires and the lookup answers again: the next
        // request recounts and caches for the full TTL.
        unset($GLOBALS['__pt']['transients'][PeepSoHashtagRepository::PUBLIC_CACHE_KEY]);
        self::newRequest();
        $GLOBALS['__pt']['nonopen_fail'] = false;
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

    // ── What the feeds leave out ──────────────────────────────────────

    /**
     * The rule the caller passes, and how often it was asked.
     *
     * @param list<int> $authorIds
     * @param list<int> $activityIds
     */
    private static function leavesOut(array $authorIds, array $activityIds, int &$asked = 0): \Closure
    {
        return static function () use ($authorIds, $activityIds, &$asked): array {
            ++$asked;
            return ['author_ids' => $authorIds, 'activity_ids' => $activityIds];
        };
    }

    /** The feeds' two predicates, in the one recount, with their values bound in place. */
    public function testTheRecountLeavesOutWhatTheFeedsLeaveOut(): void
    {
        self::nonOpenGroups([7]);
        $GLOBALS['__pt']['results'] = [self::candidates(['a', 'b']), self::totals([0, 1])];
        $asked = 0;

        $rows = PeepSoHashtagRepository::getTrendingPubliclyVisible(5, self::leavesOut([5, 8], [41, 42], $asked));

        self::assertSame([['b', 1]], self::pairs($rows));
        self::assertSame(1, $asked);
        self::assertCount(2, $GLOBALS['__pt']['sql'], 'candidates and ONE recount');
        $recountSql = $GLOBALS['__pt']['sql'][1];
        self::assertStringContainsString("AND p.post_content LIKE '%#%' AND p.post_author NOT IN (5,8) AND (", $recountSql);
        self::assertStringContainsString(' <= 10 AND a_pub.act_id NOT IN (41,42)) AND NOT EXISTS', $recountSql);
        self::assertStringContainsString("IN ('7')", $recountSql, 'the group rule keeps its own values');
    }

    public function testNothingLeftOutAddsNoClause(): void
    {
        $GLOBALS['__pt']['results'] = [self::candidates(['a']), self::totals([1]), self::candidates(['a']), self::totals([1])];

        PeepSoHashtagRepository::getTrendingPubliclyVisible(5, self::leavesOut([], []));
        PeepSoHashtagRepository::bustPublicTrendingCache();
        PeepSoHashtagRepository::getTrendingPubliclyVisible(5);

        self::assertSame($GLOBALS['__pt']['sql'][3], $GLOBALS['__pt']['sql'][1], 'the statement without a rule');
        self::assertStringNotContainsString('act_id NOT IN', $GLOBALS['__pt']['sql'][1]);
    }

    public function testAStoredRankingIsServedWithoutAskingTheRule(): void
    {
        self::storeCopy([['a', 2]], 5, key: PeepSoHashtagRepository::PUBLIC_CACHE_KEY_FEEDS);
        $asked = 0;

        self::assertSame([['a', 2]], self::pairs(PeepSoHashtagRepository::getTrendingPubliclyVisible(5, self::leavesOut([], [], $asked))));
        self::assertSame(0, $asked);
    }

    /**
     * A ranking counted without the rule (by the bcc-trust that does not pass
     * one yet) is never the answer to a caller that passes it, nor the
     * reverse; and a bust drops both.
     */
    public function testRankingsWithAndWithoutTheRuleAreKeptApart(): void
    {
        self::storeCopy([['old', 9]], 5);
        $GLOBALS['__pt']['results'] = [self::candidates(['a']), self::totals([1])];

        self::assertSame([['a', 1]], self::pairs(PeepSoHashtagRepository::getTrendingPubliclyVisible(5, self::leavesOut([3], []))));
        self::assertSame([['old', 9]], self::pairs(PeepSoHashtagRepository::getTrendingPubliclyVisible(5)));

        self::newRequest();
        self::assertSame([['a', 1]], self::pairs(PeepSoHashtagRepository::getTrendingPubliclyVisible(5, self::leavesOut([3], []))), 'from the store');
        self::assertCount(2, $GLOBALS['__pt']['sql'], 'one count in all');

        PeepSoHashtagRepository::bustPublicTrendingCache();
        self::assertArrayNotHasKey(PeepSoHashtagRepository::PUBLIC_CACHE_KEY, $GLOBALS['__pt']['transients']);
        self::assertArrayNotHasKey(PeepSoHashtagRepository::PUBLIC_CACHE_KEY_FEEDS, $GLOBALS['__pt']['transients']);
    }

    /** @return iterable<string, array{0: bool, 1: string}> */
    public static function unreadableRules(): iterable
    {
        yield 'null'    => [false, ''];
        yield 'a throw' => [true, 'RuntimeException'];
    }

    /** Unreadable: nothing is counted or stored, the last ranking is served while it is valid, and one line is logged. */
    #[\PHPUnit\Framework\Attributes\DataProvider('unreadableRules')]
    public function testAnUnreadableRuleKeepsTheLastRankingAndIsLoggedOnce(bool $throws, string $error): void
    {
        $rule = static fn (): ?array => $throws ? throw new \RuntimeException('no list') : null;
        $log = self::captureLog();
        self::storeCopy([['a', 2]], PeepSoHashtagRepository::PUBLIC_CACHE_TTL + 1, key: PeepSoHashtagRepository::PUBLIC_CACHE_KEY_FEEDS);
        $GLOBALS['__pt']['results'] = [self::candidates(['a', 'b'])];

        self::assertSame([['a', 2]], self::pairs(PeepSoHashtagRepository::getTrendingPubliclyVisible(5, $rule)));

        self::assertCount(1, $GLOBALS['__pt']['sql'], 'no recount');
        self::assertSame([], self::rankingWrites());
        $logged = (string) file_get_contents($log);
        @unlink($log);
        self::assertSame(1, substr_count($logged, 'what the feeds leave out could not be read'));
        self::assertStringContainsString($error, $logged);
        self::assertStringNotContainsString('no list', $logged, 'the class only, not the message');
    }

    /** With no ranking to keep, or one from before a bust, the answer is empty and not stored. */
    public function testAnUnreadableRuleWithoutAValidRankingAnswersEmpty(): void
    {
        $log  = self::captureLog();
        $rule = static fn (): ?array => null;
        self::storeCopy([['a', 2]], 5, true, 'before', PeepSoHashtagRepository::PUBLIC_CACHE_KEY_FEEDS);
        self::seedStamp('after');
        $GLOBALS['__pt']['results'] = [self::candidates(['a'])];

        self::assertSame([], PeepSoHashtagRepository::getTrendingPubliclyVisible(5, $rule));
        self::assertSame([], self::rankingWrites());
        @unlink($log);
    }

    /**
     * The caller's lists may come from its cache, so a bust mid-count is not
     * counted again in the same request: nothing is stored, and the next
     * request counts.
     */
    public function testABustDuringACountWithARuleLeavesTheCountToTheNextRequest(): void
    {
        $asked = 0;
        $GLOBALS['__pt']['results'] = [
            self::candidates(['a']),
            static function (): array {
                self::bustInAnotherRequest();
                return self::totals([1]);
            },
            self::candidates(['a']),
            self::totals([1]),
        ];

        self::assertSame([], PeepSoHashtagRepository::getTrendingPubliclyVisible(5, self::leavesOut([], [], $asked)));
        self::assertSame(1, $asked);
        self::assertSame([], self::rankingWrites());

        self::newRequest();
        self::assertSame([['a', 1]], self::pairs(PeepSoHashtagRepository::getTrendingPubliclyVisible(5, self::leavesOut([], [], $asked))));
        self::assertSame(2, $asked);
    }

    /** Point the real Logger at a file of this test's own. */
    private static function captureLog(): string
    {
        $log = (string) tempnam(sys_get_temp_dir(), 'bcctrend');
        foreach (['initialised' => true, 'log_file' => $log] as $name => $value) {
            $p = new \ReflectionProperty(\BCC\Core\Log\Logger::class, $name);
            $p->setAccessible(true);
            $p->setValue(null, $value);
        }
        return $log;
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
        $GLOBALS['__pt']['results'] = [self::candidates(['secretish', 'open']), self::countsBySql()];
        self::assertSame([['secretish', 5], ['open', 1]], self::pairs(PeepSoHashtagRepository::getTrendingPubliclyVisible(10)));
        self::holdLock();

        self::bustInAnotherRequest();

        self::newRequest();
        $GLOBALS['__pt']['results'] = [self::candidates(['secretish', 'open']), self::countsBySql()];
        self::assertSame([['open', 1]], self::pairs(PeepSoHashtagRepository::getTrendingPubliclyVisible(10)));
    }

    public function testARecountThatABustInterruptsIsNotStoredAndCountsAgain(): void
    {
        self::seedStamp('before');
        $GLOBALS['__pt']['results'] = [
            self::candidates(['secretish', 'open']),
            // The group turns secret in another request WHILE the aggregate
            // runs: this count, made with the deny list from before, still
            // includes its posts.
            static function (string $sql): array {
                self::bustInAnotherRequest();
                return (self::countsBySql())($sql);
            },
            self::candidates(['secretish', 'open']),
            // The retry: its statement must exclude the group, or it counts
            // the secret posts again and stores them under the new stamp.
            self::countsBySql(),
        ];

        self::assertSame([['open', 1]], self::pairs(PeepSoHashtagRepository::getTrendingPubliclyVisible(10)), 'not returned');

        $writes = self::rankingWrites();
        self::assertCount(1, $writes, 'the interrupted count was never stored');
        self::assertSame([['open', 1]], $writes[0]['ranking'], 'the retry counted with the deny list as of the bust');
        self::assertNotSame('before', self::sharedStamp());
        self::assertSame(self::sharedStamp(), $writes[0]['bust'], 'stored under the stamp of the bust it was counted after');
        self::assertCount(2, $GLOBALS['__pt']['nonopen_sql'], 'each attempt read the deny list from the database');
    }

    /**
     * The attempt-1 case: this request read the deny list earlier (the feed
     * does, through the cache), so its in-memory copy holds the list and its
     * generation from before another request's bust. The count that starts
     * after the bust must not use that copy.
     */
    public function testADenyListReadEarlierInTheRequestIsNotUsedByTheCount(): void
    {
        self::seedStamp('before');
        self::assertSame([], PeepSoGroupRepository::getNonOpenGroupIdsStrict(), 'read earlier in this request, through the cache');

        self::bustInAnotherRequest();
        self::assertSame([], PeepSoGroupRepository::getNonOpenGroupIdsStrict(), 'this request\'s copy still says no group is non-open');

        $GLOBALS['__pt']['results'] = [self::candidates(['secretish', 'open']), self::countsBySql()];

        self::assertSame([['open', 1]], self::pairs(PeepSoHashtagRepository::getTrendingPubliclyVisible(10)));
        self::assertSame([['open', 1]], self::storedCopy()['ranking']);
        self::assertSame(self::sharedStamp(), self::storedCopy()['bust']);
    }

    /**
     * `fresh: true` queries the database even with a list in the cache, and
     * leaves the cache, shared and in-request, as it found it. The default
     * read is unchanged: a cached list is served without a query.
     */
    public function testAFreshDenyListReadQueriesPastTheCacheAndWritesNothingToIt(): void
    {
        self::nonOpenGroups([7]);
        $GLOBALS['__pt']['nonopen_db'] = [7, self::SECRET_GROUP]; // the database has moved on; the cache has not

        self::assertSame([7], PeepSoGroupRepository::getNonOpenGroupIdsStrict(), 'the default read is the cache');
        self::assertSame([], $GLOBALS['__pt']['nonopen_sql'], 'a cache hit runs no query');

        $shared = \BccTestPersistentCache::$store;
        $mine   = $GLOBALS['__pt']['local_oc'];

        self::assertSame([self::SECRET_GROUP, 7], PeepSoGroupRepository::getNonOpenGroupIdsStrict(fresh: true));
        self::assertCount(1, $GLOBALS['__pt']['nonopen_sql'], 'the fresh read queried');
        self::assertSame($shared, \BccTestPersistentCache::$store, 'it wrote nothing to the shared cache');
        self::assertSame($mine, $GLOBALS['__pt']['local_oc'], 'nor to this request\'s copy');

        self::assertSame([7], PeepSoGroupRepository::getNonOpenGroupIdsStrict(), 'and the default read is still the cache');
    }

    /**
     * Only the trending recount asks for a fresh list: every other caller in
     * this plugin still passes no `fresh` (the default, cached read). The
     * callers in bcc-trust are listed on the PR; this test cannot see them.
     */
    public function testOnlyTheTrendingRecountAsksForAFreshDenyList(): void
    {
        $calls = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__) . '/src', \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            foreach (self::callArguments((string) file_get_contents($file->getPathname()), 'getNonOpenGroupIdsStrict') as $args) {
                $calls[] = [$file->getFilename(), $args];
            }
        }

        $byFile = [];
        foreach ($calls as [$fileName, $args]) {
            $byFile[$fileName][] = $args;
        }
        self::assertSame(['fresh:true'], $byFile['PeepSoHashtagRepository.php'] ?? null, 'the recount, once, fresh');
        self::assertArrayHasKey('ActivityFeedService.php', $byFile, 'the scan sees the known callers');
        self::assertArrayHasKey('PeepSoActivityRepository.php', $byFile, 'the scan sees the known callers');
        foreach ($byFile as $fileName => $argLists) {
            if ($fileName === 'PeepSoHashtagRepository.php') {
                continue;
            }
            foreach ($argLists as $args) {
                self::assertStringNotContainsString('fresh', $args, $fileName);
                self::assertStringNotContainsString(',', $args, $fileName . ': no second argument');
            }
        }
    }

    /**
     * The argument text (code tokens only, no whitespace or comments) of
     * every static call to $method in $php; the declaration is skipped.
     *
     * @return list<string>
     */
    private static function callArguments(string $php, string $method): array
    {
        $tokens = token_get_all($php);
        $count  = count($tokens);
        $out    = [];
        for ($i = 0; $i < $count; $i++) {
            $t = $tokens[$i];
            if (!is_array($t) || $t[0] !== T_STRING || $t[1] !== $method) {
                continue;
            }
            $before = $i - 1;
            while ($before >= 0 && is_array($tokens[$before]) && $tokens[$before][0] === T_WHITESPACE) {
                $before--;
            }
            if ($before < 0 || !is_array($tokens[$before]) || $tokens[$before][0] !== T_DOUBLE_COLON) {
                continue; // the declaration, or not a static call
            }
            $j = $i + 1;
            while ($j < $count && is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) {
                $j++;
            }
            if ($j >= $count || $tokens[$j] !== '(') {
                continue;
            }
            $depth = 0;
            $args  = '';
            for (; $j < $count; $j++) {
                $u    = $tokens[$j];
                $text = is_array($u) ? $u[1] : $u;
                if (is_array($u) && in_array($u[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                    continue;
                }
                if ($text === '(') {
                    $depth++;
                    if ($depth === 1) {
                        continue;
                    }
                } elseif ($text === ')') {
                    $depth--;
                    if ($depth === 0) {
                        break;
                    }
                }
                $args .= $text;
            }
            $out[] = $args;
        }
        return $out;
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
        $GLOBALS['__pt']['results'] = [self::candidates(['secretish', 'open']), self::countsBySql()];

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
            static function (string $sql): array {
                self::bustInAnotherRequest();
                return (self::countsBySql())($sql);
            },
            self::stampRow(),
            self::stampRow(),
            self::candidates(['secretish', 'open']),
            self::countsBySql(),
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
