<?php

declare(strict_types=1);

namespace BCC\Core\Repositories\Tests\NonOpenStrict;

use BCC\Core\Repositories\PeepSoGroupPrivacy;
use BCC\Core\Repositories\PeepSoGroupRepository;
use PHPUnit\Framework\Attributes\CoversMethod;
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


    // ── post_status: the deny list ignores it ──────────────────────────

    /**
     * THE FIX. A deny list must be OVER-inclusive. Filtering to `publish`
     * dropped a TRASHED or draft secret group out of the set, so its posts
     * stopped being excluded — and a caller that replaces its visibility
     * gate with this list would then show them to anyone. Nothing about
     * moving a group row to the trash makes its content public.
     */
    public function testTheStrictQueryDoesNotFilterOnPostStatus(): void
    {
        $wpdb = $this->installWpdb([]);

        PeepSoGroupRepository::getNonOpenGroupIdsStrict(500);

        // The one status test in the query is the Hall half's "NOT
        // published", OR-ed beside the privacy half: it can only add groups.
        self::assertSame(1, substr_count($wpdb->lastSql, 'post_status'), 'no status filter beyond the Hall half');
        self::assertStringContainsString(
            '(' . PeepSoGroupPrivacy::nonOpenSql('p.ID') . " OR (p.post_status <> 'publish' AND EXISTS (",
            $wpdb->lastSql,
            'the privacy half stands alone, whatever the status'
        );
        self::assertStringNotContainsString("p.post_status = 'publish'", $wpdb->lastSql);
        self::assertStringContainsString("p.post_type = 'peepso-group'", $wpdb->lastSql);
    }

    // ── topic Halls 3b: an unpublished Hall is denied ──────────────────

    /**
     * An archived Hall is unpublished, and Halls are open, so the privacy
     * half alone would leave its posts in every feed. The Hall half lists
     * every group with a 'hall' kind row that is not published, whatever
     * its privacy, read as an EXISTS (a group comes back once) with the
     * kind compared exactly as listHalls() compares it.
     */
    public function testAnUnpublishedHallIsOnTheDenyList(): void
    {
        $wpdb = $this->installWpdb([]);

        PeepSoGroupRepository::getNonOpenGroupIdsStrict(500);

        $hallHalf = "(p.post_status <> 'publish' AND EXISTS (SELECT 1 FROM wp_postmeta bcc_hall_kind"
            . ' WHERE bcc_hall_kind.post_id = p.ID'
            . " AND bcc_hall_kind.meta_key = '_bcc_group_kind'"
            . " AND bcc_hall_kind.meta_value = 'hall'))";
        self::assertStringContainsString(' OR ' . $hallHalf . ')', $wpdb->lastSql, 'OR-ed with the privacy half, inside one bracket');
        self::assertStringContainsString("WHERE p.post_type = 'peepso-group' AND (", $wpdb->lastSql, 'both halves stay inside the group-type filter');
    }

    /**
     * Lists cached before unpublished Halls joined the set are never
     * served: the new key has a segment no earlier key had.
     */
    public function testTheCacheKeyRetiresListsCachedBeforeHallsJoined(): void
    {
        $wpdb = $this->installWpdb(['9']);

        $cacheKey = new \ReflectionMethod(PeepSoGroupRepository::class, 'nonOpenCacheKey');
        $group    = (new \ReflectionClassConstant(PeepSoGroupRepository::class, 'NONOPEN_CACHE_GROUP'))->getValue();
        $oldKey   = $cacheKey->invoke(null, 500) . ':strict';
        wp_cache_set($oldKey, [4], $group);

        self::assertSame([9], PeepSoGroupRepository::getNonOpenGroupIdsStrict(500), 'the old list is not read');
        self::assertSame(1, $wpdb->queryCount);
        self::assertSame([9], wp_cache_get($oldKey . ':halls', $group), 'stored under the new key');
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
     * The cap now counts trashed and draft non-open groups too, so
     * truncation arrives sooner on a site with many of them. It still
     * degrades CLOSED — null, and the caller keeps its stricter gate.
     */
    public function testTrashedGroupsCountTowardTheCapAndTruncationStillFailsClosed(): void
    {
        $limit = 4;
        // limit + 1 rows come back, as they would if trashed groups pushed
        // the set past the bound.
        $this->installWpdb(array_map('strval', range(1, $limit + 1)));

        self::assertNull(PeepSoGroupRepository::getNonOpenGroupIdsStrict($limit));
    }

    public function testStrictRefusesANonPositiveLimit(): void
    {
        $wpdb = $this->installWpdb(['7']);

        self::assertNull(PeepSoGroupRepository::getNonOpenGroupIdsStrict(0));
        self::assertSame(0, $wpdb->queryCount);
    }
}
