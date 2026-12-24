<?php

declare(strict_types=1);

namespace BCC\Core\Repositories\Tests\NonOpenStrict;

use BCC\Core\Repositories\PeepSoGroupPrivacy;
use BCC\Core\Repositories\PeepSoGroupRepository;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * `$wpdb` double that models REAL WPDB failure behaviour.
 *
 * ⚠ The previous version of this double declared `get_col(): ?array` and
 * returned null to mean "the query failed". Real WPDB never does that, and
 * the double's lie is what let a broken `=== null` failure check pass its
 * own tests. wp-includes/class-wpdb.php:3114-3121 builds
 * `$new_array = array()`, fills it only `if ($this->last_result)`, and
 * returns it unconditionally — so an errored query yields `[]`, identical
 * to a legitimately empty result.
 *
 * This double therefore reproduces what WPDB actually does on error:
 *
 *   - `query()` returns FALSE (documented `int|bool`, "false on error");
 *     on success it returns the row count, which is 0 for an empty result
 *     and must NOT be mistaken for failure.
 *   - `last_error` is set to a non-empty string, and `query()` clears it
 *     first (real WPDB clears it in flush()).
 *   - `get_col()` returns an ARRAY, always — `[]` after a failure.
 *
 * Any failure detection that works against this double works against
 * WordPress.
 */
final class ColWpdb
{
    public string $posts    = 'wp_posts';
    public string $postmeta = 'wp_postmeta';
    public string $prefix   = 'wp_';

    public string $last_error = '';

    /** The statement the last query received, as MySQL would see it. */
    public string $lastSql = '';

    public int $queryCount = 0;

    /** Rows the next successful query yields. */
    public array $next = [];

    /** When true, the next query ERRORS the way WPDB errors. */
    public bool $fail = false;

    /** @var list<string> */
    private array $lastResult = [];

    /** @param mixed ...$args */
    public function prepare(string $query, ...$args): string
    {
        $next = 0;
        $sql  = preg_replace_callback(
            '/%[ds]/',
            static function (array $m) use (&$next, $args): string {
                $value = $args[$next++] ?? '<<UNBOUND>>';

                return $m[0] === '%d' ? (string) (int) $value : "'" . (string) $value . "'";
            },
            $query
        );

        return (string) preg_replace('/\s+/', ' ', (string) $sql);
    }

    /**
     * @param string $sql
     * @return int|false row count, or false on error — exactly as WPDB
     */
    public function query($sql)
    {
        ++$this->queryCount;
        $this->lastSql = (string) $sql;

        // flush(): last_error and last_result are cleared first.
        $this->last_error = '';
        $this->lastResult = [];

        if ($this->fail) {
            $this->last_error = 'WordPress database error: simulated failure';

            return false;
        }

        $this->lastResult = array_values($this->next);

        return count($this->lastResult);
    }

    /**
     * ALWAYS an array, like the real thing. With a null $sql it reads the
     * already-fetched last_result without re-querying.
     *
     * @param string|null $sql
     * @return list<string>
     */
    public function get_col($sql = null): array
    {
        if ($sql !== null && $sql !== '') {
            $this->query($sql);
        }

        return $this->lastResult;
    }
}

/**
 * The non-open group list is the deny list a group-visibility gate is
 * built on, so its FAILURE MODES are security behaviour, not ergonomics.
 *
 * getNonOpenGroupIdsStrict must return NULL rather than a partial or
 * empty-looking answer, for both failure and truncation, and cache neither,
 * so a caller that uses the list as its gate can fail closed. A genuinely
 * empty answer is real and is cached.
 */
#[CoversMethod(PeepSoGroupRepository::class, 'getNonOpenGroupIdsStrict')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class NonOpenGroupIdsStrictTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/Stubs/object-cache-stubs.php';
        \BccTestPersistentCache::reset();
        require_once __DIR__ . '/Stubs/throttle-logger-stub.php';
        $GLOBALS['__thr'] = ['logged' => [], 'context' => []];
    }

    /** @param list<string> $next */
    private function installWpdb(array $next, bool $fail = false): ColWpdb
    {
        $wpdb            = new ColWpdb();
        $wpdb->next      = $next;
        $wpdb->fail      = $fail;
        $GLOBALS['wpdb'] = $wpdb;

        return $wpdb;
    }

    /**
     * A genuinely EMPTY result is cached — that is a real answer ("the
     * query ran and no group is non-open"), and the caching behaviour must
     * not regress for it.
     */
    public function testAGenuinelyEmptyResultIsStillCached(): void
    {
        $wpdb = $this->installWpdb([]);

        self::assertSame([], PeepSoGroupRepository::getNonOpenGroupIdsStrict(500));
        self::assertSame(1, $wpdb->queryCount);

        $wpdb->next = ['7'];

        self::assertSame([], PeepSoGroupRepository::getNonOpenGroupIdsStrict(500), 'served from cache');
        self::assertSame(1, $wpdb->queryCount, 'an empty answer is cacheable');
    }


    public function testStrictReturnsNullOnAFailedQuery(): void
    {
        $this->installWpdb([], true);

        self::assertNull(PeepSoGroupRepository::getNonOpenGroupIdsStrict(500));
    }

    /**
     * Truncation is detected by asking for limit+1 and seeing the extra
     * row, not by guessing from a full-looking page. The underlying query
     * orders by ID DESC, so a truncated list drops the OLDEST non-open
     * groups — established private communities — and under-restricting
     * is the leaking direction.
     */
    public function testStrictReturnsNullWhenMoreRowsExistThanTheLimit(): void
    {
        $limit = 5;
        // limit + 1 rows come back ⇒ row 6 is the detector.
        $this->installWpdb(array_map('strval', range(1, $limit + 1)));

        self::assertNull(PeepSoGroupRepository::getNonOpenGroupIdsStrict($limit));
    }

    public function testStrictReturnsTheListWhenExactlyAtTheLimit(): void
    {
        $limit = 5;
        $this->installWpdb(array_map('strval', range(1, $limit)));

        self::assertSame([1, 2, 3, 4, 5], PeepSoGroupRepository::getNonOpenGroupIdsStrict($limit));
    }

    /**
     * An empty strict answer is TRUSTWORTHY: the query ran and no group
     * is non-open. That is what lets a caller treat [] as "restricted
     * from nothing" instead of "I do not know".
     */
    public function testStrictEmptyMeansTheQueryRanAndFoundNothing(): void
    {
        $this->installWpdb([]);

        self::assertSame([], PeepSoGroupRepository::getNonOpenGroupIdsStrict(500));
    }

    public function testStrictDoesNotCacheAFailure(): void
    {
        $wpdb = $this->installWpdb([], true);

        self::assertNull(PeepSoGroupRepository::getNonOpenGroupIdsStrict(500));
        self::assertSame(1, $wpdb->queryCount);

        $wpdb->fail = false;
        $wpdb->next = ['7'];

        self::assertSame([7], PeepSoGroupRepository::getNonOpenGroupIdsStrict(500));
        self::assertSame(2, $wpdb->queryCount, 'a cached failure would have skipped this query');
    }

    public function testStrictDoesNotCacheATruncatedAnswer(): void
    {
        $limit = 3;
        $wpdb  = $this->installWpdb(array_map('strval', range(1, $limit + 1)));

        self::assertNull(PeepSoGroupRepository::getNonOpenGroupIdsStrict($limit));

        $wpdb->next = ['1', '2'];

        self::assertSame([1, 2], PeepSoGroupRepository::getNonOpenGroupIdsStrict($limit));
        self::assertSame(2, $wpdb->queryCount, 'a truncated answer must never be served again');
    }


    // ── post_status: it only ever adds groups ──────────────────────────

    /**
     * A deny list must be OVER-inclusive: a closed or secret group is listed
     * whatever its status, and an unpublished group whatever its privacy or
     * its kind. PeepSoGroupPrivacyReadTest executes the statement; this pins
     * its shape.
     */
    public function testTheStatusTestStandsBesideThePrivacyHalfAndOnlyAdds(): void
    {
        $wpdb = $this->installWpdb([]);

        PeepSoGroupRepository::getNonOpenGroupIdsStrict(500);

        self::assertStringContainsString(
            "WHERE p.post_type = 'peepso-group' AND ("
                . PeepSoGroupPrivacy::nonOpenSql('p.ID')
                . " OR p.post_status <> 'publish') ORDER BY",
            $wpdb->lastSql,
            'two halves, OR-ed inside one bracket, both inside the group-type filter'
        );
        self::assertSame(1, substr_count($wpdb->lastSql, 'post_status'), 'no other status filter');
        self::assertStringNotContainsString('_bcc_group_kind', $wpdb->lastSql, 'the kind of group does not matter');
    }

    /** @return array<string, array{string}> the key endings used before every unpublished group was listed */
    public static function retiredKeyEndings(): array
    {
        return ['before Halls joined' => [':strict'], 'when only Halls had joined' => [':strict:halls']];
    }

    /**
     * Lists cached before every unpublished group joined the set are never
     * served: the new key has a segment no earlier key had.
     */
    #[DataProvider('retiredKeyEndings')]
    public function testTheCacheKeyRetiresEarlierLists(string $ending): void
    {
        $wpdb = $this->installWpdb(['9']);

        $cacheKey = new \ReflectionMethod(PeepSoGroupRepository::class, 'nonOpenCacheKey');
        $group    = (new \ReflectionClassConstant(PeepSoGroupRepository::class, 'NONOPEN_CACHE_GROUP'))->getValue();
        $base     = $cacheKey->invoke(null, 500);
        wp_cache_set($base . $ending, [4], $group);

        self::assertSame([9], PeepSoGroupRepository::getNonOpenGroupIdsStrict(500), 'the old list is not read');
        self::assertSame(1, $wpdb->queryCount);
        self::assertSame([9], wp_cache_get($base . ':strict:unpublished', $group), 'stored under the new key');
    }

    /**
     * ONE PREDICATE. The deny list asks PeepSoGroupPrivacy::nonOpenSql(),
     * which reads the value with the same `CAST … AS UNSIGNED` as
     * notSecretSql() and privacyForGroup(), so every reader agrees on every
     * stored value. PeepSoGroupPrivacyReadTest executes it on SQLite and
     * MySQL; this pins that it keeps no string compare or JOIN of its own.
     */
    public function testTheDenyListUsesTheSharedCastPredicateAndNoStringCompare(): void
    {
        $wpdb = $this->installWpdb([]);

        PeepSoGroupRepository::getNonOpenGroupIdsStrict(500);
        self::assertStringContainsString(PeepSoGroupPrivacy::nonOpenSql('p.ID'), $wpdb->lastSql);
        self::assertStringNotContainsString("meta_value IN ('", $wpdb->lastSql);
        self::assertStringNotContainsString('JOIN', $wpdb->lastSql, 'a JOIN returns a group once per matching row');
    }

    /**
     * Placeholder/argument parity after removing one bound value. The
     * double asserts every bound argument has a placeholder, so a stale
     * `$params` entry would surface here rather than as a silently
     * shifted WHERE clause in production.
     */
    public function testEveryBoundArgumentStillHasAPlaceholder(): void
    {
        $wpdb = $this->installWpdb(['7']);

        self::assertSame([7], PeepSoGroupRepository::getNonOpenGroupIdsStrict(500));
        self::assertStringNotContainsString('<<UNBOUND>>', $wpdb->lastSql);
    }

    /**
     * The cap counts unpublished groups too, so truncation arrives sooner
     * on a site with many of them. It still degrades CLOSED — null, and the
     * caller keeps its stricter gate.
     */
    public function testUnpublishedGroupsCountTowardTheCapAndTruncationStillFailsClosed(): void
    {
        $limit = 4;
        // limit + 1 rows come back, as they would if unpublished groups
        // pushed the set past the bound.
        $this->installWpdb(array_map('strval', range(1, $limit + 1)));

        self::assertNull(PeepSoGroupRepository::getNonOpenGroupIdsStrict($limit));
    }

    /**
     * Both reasons answer null, but only one of them passes by itself. The
     * log tells them apart, once per reason, with counts and no group.
     */
    public function testTheLogTellsAFailedReadFromAListOverItsLimit(): void
    {
        $wpdb = $this->installWpdb([], true);
        PeepSoGroupRepository::getNonOpenGroupIdsStrict(3);
        PeepSoGroupRepository::getNonOpenGroupIdsStrict(3);
        self::assertSame([['reason' => 'read_failed', 'limit' => 3]], $GLOBALS['__thr']['context']);

        $wpdb->fail = false;
        $wpdb->next = ['11', '12', '13', '14'];
        PeepSoGroupRepository::getNonOpenGroupIdsStrict(3);
        PeepSoGroupRepository::getNonOpenGroupIdsStrict(3);
        self::assertSame(
            [['reason' => 'read_failed', 'limit' => 3], ['reason' => 'over_limit', 'limit' => 3]],
            $GLOBALS['__thr']['context']
        );
    }

    /** What a new request starts with: nothing logged in it yet, the cache as it was. */
    private function nextRequest(): void
    {
        (new \ReflectionProperty(PeepSoGroupRepository::class, 'nonOpenReported'))->setValue(null, []);
    }

    /** A list over its limit is never cached, so without the shared limit every request would log. */
    public function testManyRequestsLogOnceAnHour(): void
    {
        $this->installWpdb(['11', '12', '13', '14']);
        foreach (range(1, 3) as $request) {
            self::assertNull(PeepSoGroupRepository::getNonOpenGroupIdsStrict(3));
            $this->nextRequest();
        }

        self::assertCount(1, $GLOBALS['__thr']['logged']);
        self::assertSame([3600], array_values(array_filter(\BccTestPersistentCache::$addTtl)), 'the list\'s own number has no lifetime');

        // The other reason has a limit of its own, and the hour ends.
        $this->installWpdb([], true);
        PeepSoGroupRepository::getNonOpenGroupIdsStrict(3);
        self::assertCount(2, $GLOBALS['__thr']['logged']);

        \BccTestPersistentCache::$store = [];
        $this->nextRequest();
        PeepSoGroupRepository::getNonOpenGroupIdsStrict(3);
        self::assertCount(3, $GLOBALS['__thr']['logged']);
    }

    /** A cache that takes no writes must not hide the warning; one request still logs once. */
    public function testACacheThatRefusesTheWriteDoesNotHideTheWarning(): void
    {
        \BccTestPersistentCache::$refuseAdds = true;
        $this->installWpdb(['11', '12', '13', '14']);
        PeepSoGroupRepository::getNonOpenGroupIdsStrict(3);
        PeepSoGroupRepository::getNonOpenGroupIdsStrict(3);
        self::assertCount(1, $GLOBALS['__thr']['logged']);

        $this->nextRequest();
        PeepSoGroupRepository::getNonOpenGroupIdsStrict(3);
        self::assertCount(2, $GLOBALS['__thr']['logged']);
    }

    public function testAnAnswerLogsNothing(): void
    {
        $this->installWpdb(['11', '12', '13']);

        PeepSoGroupRepository::getNonOpenGroupIdsStrict(3);
        self::assertSame([], $GLOBALS['__thr']['logged']);
    }

    public function testStrictRefusesANonPositiveLimit(): void
    {
        $wpdb = $this->installWpdb(['7']);

        self::assertNull(PeepSoGroupRepository::getNonOpenGroupIdsStrict(0));
        self::assertSame(0, $wpdb->queryCount);
    }
}
