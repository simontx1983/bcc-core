<?php
/**
 * PeepSoHashtagRepository — read-only access to PeepSo's hashtag table.
 *
 * Backing table: {prefix}peepso_hashtags. PeepSo owns the WRITE path
 * (it increments `ht_count` as posts carrying a hashtag are created /
 * removed via its own maintenance jobs). This repository ONLY reads —
 * we never duplicate PeepSo's counter into a parallel BCC table (§11).
 *
 * PeepSo's schema (verified 2026-06-09):
 *   - ht_id     PK
 *   - ht_name   the tag text WITHOUT the leading '#' (PeepSo stores it bare)
 *   - ht_count  number of posts PeepSo has counted for the tag
 *
 * No SELECT *. No writes. Every read is bounded by a hard LIMIT.
 *
 * @package BCC\Core\Repositories
 * @since V1 (2026-06, trending-hashtags surface)
 */

namespace BCC\Core\Repositories;

use BCC\Core\Feed\GroupSyndicationGate;
use BCC\Core\Feed\PostVisibilityLevel;

if (!defined('ABSPATH')) {
    exit;
}

final class PeepSoHashtagRepository
{
    private const TABLE_SUFFIX = 'peepso_hashtags';

    /**
     * Explicit SELECT list — only the two columns the trending surface
     * needs. No SELECT * (§2).
     */
    private const COLUMNS = 'ht_name, ht_count';

    /** Hard ceiling on the trending slice — mirrors the endpoint's max. */
    private const MAX_LIMIT = 20;

    private static function table(): string
    {
        global $wpdb;
        return $wpdb->prefix . self::TABLE_SUFFIX;
    }

    /**
     * "This post carries #tag", by PeepSo's own rule
     * (`PeepSo::hashtags_query_where`): the content is wrapped in spaces,
     * tab / CR / LF / NBSP read as spaces, and the tag must stand as a whole
     * word: `LIKE '% #tag %'`.
     *
     * ONE definition for every BCC reader that asks the question: the public
     * trending recount ({@see getPublicTrending()}) and the tag feed
     * (PeepSoActivityRepository::getActivities' `$hashtag`). F-268: the tag
     * feed used a bare `LIKE '%#tag%'`, so `#eth` also matched `#ethereum`,
     * `#eth2` and `#ethics`, the feed never agreed with the trending count,
     * and `tag=039` matched every post with an apostrophe (stored as `&#039;`).
     *
     * @param string $contentColumn a trusted SQL column reference, e.g. `p.post_content`
     * @return string SQL with exactly ONE `%s` placeholder; bind {@see matchParam()}
     */
    public static function matchSql(string $contentColumn): string
    {
        return "CONCAT(' ', REPLACE(REPLACE(REPLACE(REPLACE({$contentColumn}, CHAR(9), ' '), CHAR(13), ' '), CHAR(10), ' '), CHAR(194, 160 USING utf8mb4), ' '), ' ') LIKE %s";
    }

    /**
     * The value bound to {@see matchSql()}'s placeholder. `esc_like` keeps a
     * `_` or `%` inside a tag literal.
     *
     * @param string $tag tag text WITHOUT the leading '#'
     */
    public static function matchParam(string $tag): string
    {
        global $wpdb;
        return '% #' . $wpdb->esc_like($tag) . ' %';
    }

    /**
     * Most-used hashtags, ordered by usage descending. Used by
     * GET /bcc/v1/hashtags/trending.
     *
     * `$limit` is defensively clamped to [1, MAX_LIMIT] here regardless
     * of what the caller passes — the repository is the last line of
     * defense for the bound (§4).
     *
     * Only tags with `ht_count > 0` are returned: PeepSo can leave a
     * zero-count row behind after a tag's posts are all deleted, and a
     * "trending" tag with zero uses is meaningless.
     *
     * @return list<object{ht_name: string, ht_count: int|numeric-string}>
     * @phpstan-return list<object{ht_name: string, ht_count: int|numeric-string}>
     */
    public static function getTrending(int $limit): array
    {
        global $wpdb;

        $limit = max(1, min(self::MAX_LIMIT, $limit));

        /** @phpstan-var list<object{ht_name: string, ht_count: int|numeric-string}>|null $rows */
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT ' . self::COLUMNS . '
               FROM ' . self::table() . '
              WHERE ht_count > 0
              ORDER BY ht_count DESC, ht_id DESC
              LIMIT %d',
            $limit
        ));

        return $rows ?: [];
    }

    /** How many of the most-used tags are recounted publicly (F-168). */
    public const PUBLIC_CANDIDATES = 50;

    /**
     * Transient holding the publicly recounted ranking (the full MAX_LIMIT
     * slice), when it was counted, and the bust stamp it was counted under.
     * `_v2` because that stored shape is new: neither version ever reads the
     * other's entry, during a rollout or a rollback.
     */
    public const PUBLIC_CACHE_KEY = 'bcc_core_trending_public_v2';

    /**
     * The same, for a ranking counted with the caller's `$exclusions`. A key
     * of its own, so a ranking counted without them is never served to a
     * caller that passes them, in whichever order the plugins are updated.
     */
    public const PUBLIC_CACHE_KEY_FEEDS = 'bcc_core_trending_public_v3';

    /** Seconds a ranking stays fresh. */
    public const PUBLIC_CACHE_TTL = 600;

    /**
     * Seconds a DEGRADED ranking stays fresh: one counted while the non-open
     * group lookup could not answer (a fail-closed undercount).
     */
    public const DEGRADED_CACHE_TTL = 60;

    /**
     * Seconds a ranking is kept after it stops being fresh. In that window
     * one request recounts while every other request is served the stale
     * copy, so an expiry never sends every concurrent request into the
     * aggregate at once.
     */
    public const STALE_GRACE = 300;

    /**
     * Transient holding the bust stamp: a new unique value at every
     * bustPublicTrendingCache(). A ranking is stored with the stamp read
     * BEFORE it was counted, and served only while that is still the stamp.
     * It sits in the same store as the ranking, so wherever a ranking can be
     * cached, its stamp is checked against a bust that is cached too.
     *
     * Two kinds of read (see bustStamp() and currentBustStamp()): the one
     * that decides whether to SERVE a stored ranking is an ordinary
     * transient read, and every one that decides whether to STORE or fall
     * back bypasses this request's copy of the stamp.
     */
    public const PUBLIC_BUST_KEY = 'bcc_core_trending_public_bust';

    /**
     * The refresh lock: whoever adds this key recounts a stale ranking.
     * Not released after the recount. A success leaves a fresh ranking,
     * so nobody needs the lock, and a failure keeps the lock for
     * REFRESH_LOCK_TTL, so a failing database sees one recount per
     * REFRESH_LOCK_TTL instead of one per request. Same shape as
     * bcc-trust's AdminDashboardRepository overview lock. Without a
     * persistent object cache, `wp_cache_add` cannot see another request's
     * lock, so every request that finds the ranking stale recounts, as
     * every request that found it expired did before this lock existed.
     */
    public const REFRESH_LOCK       = 'trending_public_refresh';
    public const REFRESH_LOCK_GROUP = 'bcc_core:hashtags';
    public const REFRESH_LOCK_TTL   = 30;

    /**
     * Counts one recount may run. A bust that lands mid-count voids that
     * count, and the next one counts against the new group privacy.
     */
    private const RECOUNT_ATTEMPTS = 2;

    /**
     * Trending hashtags counted over posts ANYONE can see (F-168).
     *
     * `ht_count` is PeepSo's own counter, and PeepSo counts every published
     * `peepso-post`: closed and secret group posts, members-only and private
     * posts, posts by authors whose profile is private. Ranking on it tells a
     * logged-out visitor a tag is hot when every post behind it is hidden
     * from them, and lists a hidden-only tag at all. `getTrending()` is kept
     * unchanged; the public surface uses this instead:
     *
     *   1. candidates = the PUBLIC_CANDIDATES tags with the highest
     *      `ht_count` (bounded);
     *   2. every candidate is recounted in ONE aggregate pass over the posts
     *      an anonymous viewer may see, with PeepSo's own match predicate
     *      (`PeepSo::hashtags_query_where`: content wrapped in spaces; tab,
     *      CR, LF and NBSP read as spaces; `LIKE '% #tag %'`);
     *   3. zero counts are dropped, the rest ordered by public count (ties
     *      by tag name) and cut to `$limit`.
     *
     * PeepSo's own counter decides only WHICH tags are recounted (step 1),
     * never a count or a place in the list. A tag outside its first
     * PUBLIC_CANDIDATES is not listed, however many public posts it has:
     * counting every tag would not be bounded.
     *
     * "Anyone can see" is the rule an anonymous reader of the global feed
     * gets:
     *   - a published `peepso-post`;
     *   - not group-tagged, or group-tagged AND marked `public_all`
     *     (PeepSoActivityRepository's global-feed gate);
     *   - allowed by GroupSyndicationGate (F-23, Gate 12): a post of a group
     *     that is NOW closed or secret is dropped, unless it was made
     *     public_all while the group was already non-open, and only while
     *     the group is published (open or not); an unreadable non-open
     *     group set fails closed;
     *   - effective access public: the STRICTER of the post's `act_access`
     *     (`<= 0` is public, as BCC's writer and PeepSo both treat it) and
     *     the author's `usr_profile_acc` (F-02) is `<= 10`, the feed's range
     *     ladder, across EVERY activity row backing the post. One row above
     *     10 hides the post;
     *   - not left out of the feeds by `$exclusions`, when it is given.
     *
     * `$exclusions` answers which authors and activities a signed-out
     * reader's feeds leave out. That rule is the caller's (bcc-trust owns
     * it); this class only applies the lists, as
     * PeepSoActivityRepository::getActivities() does. It is called once per
     * recount, never for a stored ranking, and must answer with complete
     * lists, read for this call: a list this request read earlier may be
     * from before a bust. Null, or a throw, means the lists could not be
     * read; that is a failed read (below), logged once per recount. Every
     * caller that passes a rule must pass the same one, because they share
     * one ranking (PUBLIC_CACHE_KEY_FEEDS).
     *
     * Counted as one ranking; `$limit` only slices it. The ranking is fresh
     * for PUBLIC_CACHE_TTL seconds (DEGRADED_CACHE_TTL for a ranking counted
     * while the non-open group lookup could not answer: a fail-closed
     * undercount, served but soon recounted).
     *
     * Once it is stale, ONE request (the one that takes REFRESH_LOCK)
     * recounts, and the others are served the stale copy for up to
     * STALE_GRACE seconds. With no copy (the first read, a copy past its
     * grace, or after a bust), the request counts at once, without the
     * lock: an empty rail would be cached downstream (the frontend's
     * shared page data), so there is nothing to serve in its place.
     *
     * A failed read is never cached. With no copy, trending fails closed
     * (an empty rail) and recovers on the next request; with a stale copy,
     * that copy is served if no bust has happened since it was counted.
     *
     * A bust (a group's privacy changed) voids every ranking counted
     * before it: a request that reads the stamp after the bust is never
     * served one from the store (storedRanking()). A count that the bust
     * interrupts is neither stored nor returned, and every count reads the
     * group deny list from the database after reading the stamp, so a
     * ranking stored under a stamp was counted with group privacy at least
     * as new as that stamp (recountAndStore()). What a request already past
     * those checks answers is what it would have answered an instant before
     * the bust.
     *
     * @param (callable(): (array{author_ids: list<int>, activity_ids: list<int>}|null))|null $exclusions
     * @return list<object{ht_name: string, ht_count: int}>
     */
    public static function getTrendingPubliclyVisible(int $limit, ?callable $exclusions = null): array
    {
        $limit = max(1, min(self::MAX_LIMIT, $limit));

        $copy = self::storedRanking(self::cacheKey($exclusions));
        if ($copy !== null) {
            $freshFor = $copy['cacheable'] ? self::PUBLIC_CACHE_TTL : self::DEGRADED_CACHE_TTL;
            if (time() - $copy['built_at'] < $freshFor
                || wp_cache_add(self::REFRESH_LOCK, 1, self::REFRESH_LOCK_GROUP, self::REFRESH_LOCK_TTL) === false
            ) {
                return array_slice($copy['ranking'], 0, $limit);
            }

            // This request holds the lock and recounts.
            $ranking = self::recountAndStore($exclusions);
            if ($ranking !== null) {
                return array_slice($ranking, 0, $limit);
            }
            // The recount's read failed: the stale copy, unless a bust has
            // landed since it was read above (checked against the store,
            // not this request's copy of the stamp). An unreadable stamp
            // fails closed without an object cache; with one it reads as
            // "no stamp" (see currentBustStamp()).
            return self::currentBustStamp() === $copy['bust'] ? array_slice($copy['ranking'], 0, $limit) : [];
        }

        $ranking = self::recountAndStore($exclusions);
        return $ranking === null ? [] : array_slice($ranking, 0, $limit);
    }

    /**
     * Drop the cached public rankings, so the next read recounts.
     *
     * Wired in bcc-core.php to bcc-trust's events for a change in what a
     * signed-out reader's feeds show (`bcc_trust_activity_visibility_changed`,
     * `bcc_user_suspension_changed`, `bcc_public_exclusion_changed`; all
     * fire after the write; a profile's visibility and an author's reach
     * follow with the next recount instead), and to the
     * `peepso_group_privacy` post-meta write
     * hooks, beside PeepSoGroupRepository::bustNonOpenGroupIdsCache(): a
     * group turning closed or secret takes its posts out of what ANYONE can
     * see, and a cached ranking would keep counting them (keep a tag trending
     * whose only posts are now hidden) for up to PUBLIC_CACHE_TTL seconds.
     * A group opening up is the same in reverse. Public and static for the
     * same reason as that bust: the hook registers against the class.
     *
     * The stamp is written FIRST, then the copy deleted. A recount whose
     * after-count stamp read comes later sees the new stamp and neither
     * stores nor returns its count. One that already passed that read may
     * still write a copy, under the old stamp, which storedRanking() never
     * serves to a request that reads the stamp after the bust.
     *
     * Both group callers bump the group deny list's generation before calling
     * this, and the privacy row is written before either, so a recount
     * that reads this stamp and then the deny list from the database
     * counts with privacy at least as new as the stamp.
     *
     * A failed stamp write is logged, not refused: the delete still runs,
     * so the bust then behaves as it did before stamps existed (a recount
     * already in flight may store its ranking, served until it expires).
     */
    public static function bustPublicTrendingCache(): void
    {
        if (!set_transient(self::PUBLIC_BUST_KEY, uniqid('', true))) {
            \BCC\Core\Log\Logger::warning(
                '[trending] the bust stamp could not be written; a recount already running may store its ranking',
                ['key' => self::PUBLIC_BUST_KEY]
            );
        }
        delete_transient(self::PUBLIC_CACHE_KEY);
        delete_transient(self::PUBLIC_CACHE_KEY_FEEDS);
    }

    /** Where a ranking counted with, or without, `$exclusions` is stored. */
    private static function cacheKey(?callable $exclusions): string
    {
        return $exclusions === null ? self::PUBLIC_CACHE_KEY : self::PUBLIC_CACHE_KEY_FEEDS;
    }

    /**
     * The bust stamp through an ordinary transient read; '' before the
     * first bust (or after the store dropped it).
     *
     * For storedRanking() only: the one read that decides whether a stored
     * ranking may be served, made once per request. A request's first read
     * comes from the store. With a persistent object cache, a re-read in the
     * same request would come from the request's in-memory copy; without
     * one, every read comes from the options this request loaded when it
     * started. Neither is used to decide a write: see currentBustStamp().
     */
    private static function bustStamp(): string
    {
        $stamp = get_transient(self::PUBLIC_BUST_KEY);
        return is_string($stamp) ? $stamp : '';
    }

    /**
     * The bust stamp as the store holds it NOW, bypassing this request's
     * copy; '' when none is stored.
     *
     * An unreadable stamp: without a persistent object cache the row read
     * fails and this answers null (the caller fails closed). With one, the
     * drop-in answers false for a failed read as for a missing key, so it
     * reads as '' ("no stamp"). That is safe: a ranking counted then is
     * stored under '', which no request that reads an actual stamp is
     * served, and the stale fallback serves a copy only if it too was
     * counted under ''.
     *
     * get_transient() cannot answer this. With a persistent object cache,
     * WordPress reads a transient with an unforced wp_cache_get(), which the
     * drop-in answers from this request's in-memory copy once the key has
     * been read (CONVENTIONS trap 23), so a bust that another request wrote
     * since would be invisible. The read is forced, the guard bcc-search's
     * CacheGeneration::publishWithoutRegressing() uses for the same trap.
     * Without a persistent object cache the stamp is an autoloaded option,
     * which get_transient() answers from the options this request loaded
     * when it started, so the option row itself is read.
     */
    private static function currentBustStamp(): ?string
    {
        if (wp_using_ext_object_cache()) {
            $stamp = wp_cache_get(self::PUBLIC_BUST_KEY, 'transient', true);
            return is_string($stamp) ? $stamp : '';
        }

        global $wpdb;
        $rows = self::trustedRows($wpdb->prepare(
            'SELECT option_value FROM ' . $wpdb->options . ' WHERE option_name = %s LIMIT 1',
            '_transient_' . self::PUBLIC_BUST_KEY
        ));
        if ($rows === null) {
            return null;
        }
        return isset($rows[0]->option_value) ? (string) $rows[0]->option_value : '';
    }

    /**
     * Count the ranking and store it, unless a bust lands while it counts.
     *
     * The stamp is read from the store (currentBustStamp()) before the count
     * and again after it. The count reads the group deny list from the
     * database AFTER the first read (computePublicRanking()), never from
     * this request's cache, so it is at least as new as that stamp: the
     * bust bumps the deny list before it writes the stamp. If the two
     * stamp reads differ, a bust landed in between and the count may have
     * used the group privacy from before it: it is neither stored nor
     * returned, and the next attempt counts again, with a deny list read
     * after the new stamp. A
     * bust during every attempt fails closed (an empty rail, nothing
     * stored), and so does a stamp that cannot be read. A bust that lands
     * after the second read (before the write) cannot void this request's
     * answer; its copy carries the old stamp and is never served.
     *
     * With `$exclusions` there is ONE attempt: the caller's lists may come
     * from its own cache, and a second read in this request would be
     * answered from the request's in-memory copy, from before the bust. The
     * next request counts again.
     *
     * @param (callable(): (array{author_ids: list<int>, activity_ids: list<int>}|null))|null $exclusions
     * @return list<object{ht_name: string, ht_count: int}>|null null = a read failed (nothing stored)
     */
    private static function recountAndStore(?callable $exclusions): ?array
    {
        $attempts = $exclusions === null ? self::RECOUNT_ATTEMPTS : 1;
        for ($attempt = 0; $attempt < $attempts; $attempt++) {
            $stamp = self::currentBustStamp();
            if ($stamp === null) {
                return null;
            }
            $cacheable = true;
            $ranking   = self::computePublicRanking($cacheable, $exclusions);
            if ($ranking === null) {
                return null;
            }
            if (self::currentBustStamp() !== $stamp) {
                continue;
            }

            $toCache = [];
            foreach ($ranking as $r) {
                $toCache[] = [$r->ht_name, $r->ht_count];
            }
            // A degraded ranking (see DEGRADED_CACHE_TTL) is fresh only
            // briefly: long enough that a persistent lookup failure cannot
            // make every anonymous request rerun the aggregate, short enough
            // not to pin the undercount for PUBLIC_CACHE_TTL.
            set_transient(
                self::cacheKey($exclusions),
                [
                    'ranking'   => $toCache,
                    'built_at'  => time(),
                    'cacheable' => $cacheable,
                    'bust'      => $stamp,
                ],
                ($cacheable ? self::PUBLIC_CACHE_TTL : self::DEGRADED_CACHE_TTL) + self::STALE_GRACE
            );
            return $ranking;
        }

        return [];
    }

    /**
     * The stored ranking, or null when there is none this code may serve:
     * none stored, another shape (another version's entry), or one counted
     * under an older bust stamp (a write that raced a bust).
     *
     * @return array{ranking: list<object{ht_name: string, ht_count: int}>, built_at: int, cacheable: bool, bust: string}|null
     */
    private static function storedRanking(string $key): ?array
    {
        $stored = get_transient($key);
        if (!is_array($stored)
            || !isset($stored['ranking'], $stored['built_at'], $stored['cacheable'], $stored['bust'])
            || !is_array($stored['ranking'])
            || !is_int($stored['built_at'])
            || !is_bool($stored['cacheable'])
            || !is_string($stored['bust'])
        ) {
            return null;
        }
        if ($stored['bust'] !== self::bustStamp()) {
            return null;
        }
        $ranking = self::rankingFromCache($stored['ranking']);
        if ($ranking === null) {
            return null;
        }
        return [
            'ranking'   => $ranking,
            'built_at'  => $stored['built_at'],
            'cacheable' => $stored['cacheable'],
            'bust'      => $stored['bust'],
        ];
    }

    /**
     * @param array<mixed> $cached
     * @return list<object{ht_name: string, ht_count: int}>|null null = not a ranking this version wrote
     */
    private static function rankingFromCache(array $cached): ?array
    {
        $out = [];
        foreach ($cached as $entry) {
            if (!is_array($entry) || !isset($entry[0], $entry[1]) || !is_string($entry[0]) || !is_int($entry[1])) {
                return null;
            }
            $out[] = (object) ['ht_name' => $entry[0], 'ht_count' => $entry[1]];
        }
        return $out;
    }

    /**
     * @param bool $cacheable set false when the result is a fail-closed
     *        degradation (the non-open group lookup could not answer) that
     *        is correct to serve but may only be cached briefly
     * @param (callable(): (array{author_ids: list<int>, activity_ids: list<int>}|null))|null $exclusions
     * @return list<object{ht_name: string, ht_count: int}>|null null = a read failed
     */
    private static function computePublicRanking(bool &$cacheable, ?callable $exclusions): ?array
    {
        global $wpdb;

        $candidates = self::trustedRows($wpdb->prepare(
            'SELECT ht_name
               FROM ' . self::table() . '
              WHERE ht_count > 0
              ORDER BY ht_count DESC, ht_id DESC
              LIMIT %d',
            self::PUBLIC_CANDIDATES
        ));
        if ($candidates === null) {
            return null;
        }

        $names = [];
        foreach ($candidates as $row) {
            $name = isset($row->ht_name) ? (string) $row->ht_name : '';
            if ($name !== '') {
                $names[] = $name;
            }
        }
        if ($names === []) {
            return [];
        }

        $leftOut = $exclusions === null ? ['author_ids' => [], 'activity_ids' => []] : self::leftOutOfTheFeeds($exclusions);
        if ($leftOut === null) {
            return null;
        }

        // PeepSo's match predicate, shared with the tag feed (F-268).
        $match = self::matchSql('p.post_content');

        $sums   = [];
        $params = [];
        foreach ($names as $i => $name) {
            $sums[]   = "COALESCE(SUM({$match}), 0) AS c{$i}";
            $params[] = self::matchParam($name);
        }

        $acts  = $wpdb->prefix . 'peepso_activities';
        // The feed's §F-02 effective level, from its one home. Public
        // trending admits only the PUBLIC rung.
        $level  = static fn (string $a): string => PostVisibilityLevel::sqlEffective("{$a}.act_access", 'pu.usr_profile_acc');
        $public = PostVisibilityLevel::PUBLIC;

        // F-23 / Gate 12: the SAME syndication rule as the global feed. A
        // public_all post of a now-closed/secret group drops unless it was
        // made while the group was already non-open, and only while the group
        // is published (open or not). So the predicate is never empty,
        // whatever the set is. null (lookup can't answer) fails closed inside
        // it, and that run's ranking is cached only for DEGRADED_CACHE_TTL by
        // the caller.
        //
        // FRESH: from the database, never this request's cache. The caller
        // read the bust stamp just before this; a cached list could be from
        // before the bust whose stamp it read (the cache key's generation
        // can come from this request's own copy), and the ranking would be
        // stored under the new stamp with the old privacy.
        $nonOpen = PeepSoGroupRepository::getNonOpenGroupIdsStrict(fresh: true);
        if ($nonOpen === null) {
            $cacheable = false;
        }
        $syndication = GroupSyndicationGate::sqlPredicate($wpdb->postmeta, $nonOpen, 'p');

        // The global feed's marker, from its one home: in no group, or
        // EVERY visibility row is public_all (strictest-wins). Per-post
        // subqueries, not joins: this is a SUM, and a post with two rows of
        // a meta key would be counted twice through a join.
        // `peepso_users` is joined because usr_id is its primary key (one
        // row at most).
        $publicAll = GroupSyndicationGate::publicAllPredicate($wpdb->postmeta, 'p');

        // The same two predicates the feeds use (PeepSoActivityRepository::
        // getActivities()): the post's author, and the activity row.
        $authors = $leftOut['author_ids'] === []
            ? ''
            : ' AND p.post_author NOT IN (' . implode(',', array_fill(0, count($leftOut['author_ids']), '%d')) . ')';
        $activities = $leftOut['activity_ids'] === []
            ? ''
            : ' AND a_pub.act_id NOT IN (' . implode(',', array_fill(0, count($leftOut['activity_ids']), '%d')) . ')';

        $sql = 'SELECT ' . implode(', ', $sums) . '
                  FROM ' . $wpdb->posts . ' p
                  LEFT JOIN ' . $wpdb->prefix . 'peepso_users pu
                    ON pu.usr_id = p.post_author
                 WHERE p.post_type   = \'peepso-post\'
                   AND p.post_status = \'publish\'
                   AND p.post_content LIKE \'%%#%%\''
                   . $authors . '
                   AND ' . $publicAll['where'] . '
                   AND ' . $syndication['where'] . '
                   AND EXISTS (SELECT 1 FROM ' . $acts . ' a_pub
                                WHERE a_pub.act_external_id = p.ID
                                  AND ' . $level('a_pub') . ' <= ' . $public . $activities . ')
                   AND NOT EXISTS (SELECT 1 FROM ' . $acts . ' a_hid
                                    WHERE a_hid.act_external_id = p.ID
                                      AND ' . $level('a_hid') . ' > ' . $public . ')';
        // WHERE placeholders follow the SELECT's LIKE placeholders, in
        // clause order: the authors, the public_all marker, the syndication
        // rule, then the activities.
        foreach (array_merge($leftOut['author_ids'], $publicAll['params'], $syndication['params'], $leftOut['activity_ids']) as $param) {
            $params[] = $param;
        }

        $rows = self::trustedRows($wpdb->prepare($sql, ...$params));
        if ($rows === null || !isset($rows[0])) {
            return null;
        }
        $totals = (array) $rows[0];

        $ranking = [];
        foreach ($names as $i => $name) {
            $count = (int) ($totals['c' . $i] ?? 0);
            if ($count > 0) {
                $ranking[] = ['name' => $name, 'count' => $count];
            }
        }
        // Ties by name, compared as text: a place in the list must not follow
        // PeepSo's raw counter, which also counts posts nobody here may see.
        usort($ranking, static fn (array $a, array $b): int => $b['count'] <=> $a['count'] ?: strcmp($a['name'], $b['name']));

        $out = [];
        foreach (array_slice($ranking, 0, self::MAX_LIMIT) as $r) {
            $out[] = (object) ['ht_name' => $r['name'], 'ht_count' => $r['count']];
        }
        return $out;
    }

    /**
     * What `$exclusions` leaves out; null when that could not be read
     * (logged here, once per recount, with the error's class only).
     *
     * @param callable(): (array{author_ids: list<int>, activity_ids: list<int>}|null) $exclusions
     * @return array{author_ids: list<int>, activity_ids: list<int>}|null
     */
    private static function leftOutOfTheFeeds(callable $exclusions): ?array
    {
        $error = '';
        try {
            $leftOut = $exclusions();
        } catch (\Throwable $e) {
            $leftOut = null;
            $error   = get_class($e);
        }
        if ($leftOut === null) {
            \BCC\Core\Log\Logger::warning(
                '[trending] what the feeds leave out could not be read; the ranking was not recounted',
                ['error' => $error]
            );
        }

        return $leftOut;
    }

    /**
     * Run a SELECT and return its rows only when they can be TRUSTED.
     *
     * `query()` is called explicitly (not via `get_results($sql)`) because
     * wpdb has failure paths that return false without setting `last_error`
     * and before `flush()`, leaving the PREVIOUS query's rows in
     * `last_result` (see PeepSoBlockRepository). Both signals are read.
     *
     * @return list<object>|null null = the read failed
     */
    private static function trustedRows(string $sql): ?array
    {
        global $wpdb;

        self::clearLastError();
        $ok = $wpdb->query($sql);
        if ($ok === false || self::lastReadFailed()) {
            return null;
        }
        $rows = $wpdb->last_result;
        return is_array($rows) ? array_values($rows) : [];
    }

    /** A named helper so PHPStan does not narrow `last_error` to '' across the query. */
    private static function clearLastError(): void
    {
        global $wpdb;
        $wpdb->last_error = '';
    }

    private static function lastReadFailed(): bool
    {
        global $wpdb;
        return (string) $wpdb->last_error !== '';
    }
}
