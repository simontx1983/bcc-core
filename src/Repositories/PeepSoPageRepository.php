<?php

namespace BCC\Core\Repositories;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Read-only access to PeepSo page ownership, per kind of page.
 *
 * Backing tables:
 *   - {prefix}peepso_page_members  (pm_user_id, pm_page_id, pm_user_status)
 *   - {prefix}posts                (post_type='peepso-page')
 *   - {prefix}postmeta             (`_bcc_page_type`: the page's stored kind)
 *
 * The ownership predicate is `pm_user_status = 'member_owner'` — the
 * canonical "this user is the page's owner" flag PeepSo uses internally.
 *
 * The kind of a page is OUR stored `_bcc_page_type`, the mark its card,
 * its score, the page lists and search read too. PeepSo's page categories
 * are not read: nothing in our code sets one, so an owned page without one
 * had no badge and its owner was missing from the type filter. A page has
 * exactly one kind, so the per-type counts never add up to more than
 * `owned_pages_count`.
 *
 * No SELECT *. Queries bounded by user_id IN (...) on caller-paginated
 * sets. No writes — PeepSo owns the write path.
 *
 * Same-name sibling: this class shares its short name with
 * {@see \BCC\PeepSo\Repositories\PeepSoPageRepository}, which reads the
 * shadow-CPT category-relation rows. Different responsibility — that
 * class supports the shadow-CPT sync layer; this class is the trust
 * read-side for page ownership and categorization. Do not collapse —
 * see docs/pattern-registry.md "Same-name-different-class index".
 */
final class PeepSoPageRepository
{
    /** The post meta holding a page's stored kind. */
    private const KIND_META = '_bcc_page_type';

    /**
     * What a page without a stored kind (or with an empty one) stands for:
     * pages written before the meta existed are project pages. The same
     * default as bcc-trust's `PageTypeMap::effectivePageType()` and
     * bcc-search's `SearchRepository::UNTYPED_PAGE_TYPE`.
     */
    private const UNTYPED_KIND = 'builder';

    /**
     * Type slug on the wire → the stored kind that counts as it. 'dao' has
     * no stored kind, so it stays 0 and lists nobody; the key stays because
     * the contract's `owned_pages_by_type` has it.
     *
     * Adding a type requires (a) a new entry here, (b) a key in
     * ZERO_TYPE_COUNTS, (c) a contract amendment to MemberSummary
     * `owned_pages_by_type`.
     */
    private const TYPE_TO_STORED_KIND = [
        'validator' => 'validator',
        'project'   => 'builder',
        'nft'       => 'nft',
        'dao'       => null,
    ];

    /**
     * Default-zero record shape returned for every requested user_id,
     * even when they own no pages. Frontends key on this shape and
     * render a typed badge per non-zero entry.
     */
    private const ZERO_TYPE_COUNTS = [
        'validator' => 0,
        'project'   => 0,
        'nft'       => 0,
        'dao'       => 0,
    ];

    /**
     * Whether `$type` is a canonical type slug accepted by the
     * directory filter. Endpoint validators short-circuit on false.
     */
    public static function isValidType(string $type): bool
    {
        return array_key_exists($type, self::TYPE_TO_STORED_KIND);
    }

    /**
     * A WHERE condition that is TRUE when the page whose id is `$idColumn`
     * may be counted or listed: a published `peepso-page` that is not
     * secret.
     *
     * Every page-ownership count and owner list puts this in its WHERE, so
     * a count never includes a page that the page lists would not show.
     * Rationale: F-427 (private tracker).
     *
     * The secret half is {@see PeepSoPagePrivacy::notSecretSql()}, the one
     * rule every page list uses, so an owner's count and the pages a viewer
     * can find always agree. That includes the owner themselves: lists never
     * show a secret page, to anyone.
     *
     * The fragment contains no `%` and no placeholders, so it can go into a
     * string that is later passed to `$wpdb->prepare()`.
     *
     * @param string $idColumn a column reference such as `pm.pm_page_id`, never input
     * @throws \InvalidArgumentException when `$idColumn` is not a column reference
     */
    public static function listablePageSql(string $idColumn): string
    {
        // Validates $idColumn (throws) before it is used below.
        $notSecret = PeepSoPagePrivacy::notSecretSql($idColumn);

        global $wpdb;

        return "EXISTS (SELECT 1 FROM {$wpdb->posts} bcc_listable_pg"
            . " WHERE bcc_listable_pg.ID = {$idColumn}"
            . " AND bcc_listable_pg.post_type = 'peepso-page'"
            . " AND bcc_listable_pg.post_status = 'publish')"
            . " AND {$notSecret}";
    }

    /**
     * The kind of the page `pm.pm_page_id`, as a SQL expression: the first
     * `_bcc_page_type` by meta_id, which is what
     * get_post_meta($id, '_bcc_page_type', true) returns, with the default
     * for a page that has none. A scalar subquery rather than a join, so a
     * page with two rows is still counted once. Compared byte for byte
     * (CAST … AS BINARY), as PHP compares the kind on the page's card.
     *
     * No `%` and no placeholders: it goes into prepared statements.
     */
    private static function kindSql(): string
    {
        global $wpdb;

        return "COALESCE(NULLIF((SELECT CAST(bcc_kind.meta_value AS BINARY) FROM {$wpdb->postmeta} bcc_kind"
            . " WHERE bcc_kind.post_id = pm.pm_page_id"
            . " AND bcc_kind.meta_key = '" . self::KIND_META . "'"
            . " ORDER BY bcc_kind.meta_id ASC LIMIT 1), ''), '" . self::UNTYPED_KIND . "')";
    }

    /**
     * Batched typed-count lookup: for a set of user_ids, returns the
     * count of `member_owner` pages per canonical type. A page whose
     * stored kind we don't know doesn't contribute to any bucket (it
     * still counts toward `getOwnedPageCountsForUsers` though).
     *
     * Empty `$userIds` short-circuits — no SQL.
     *
     * @param int[] $userIds Bounded by caller (directory `per_page`
     *                       cap, e.g. 50). The IN clause scales
     *                       linearly with the bound.
     * @return array<int, array{validator: int, project: int, nft: int, dao: int}>
     */
    public static function getOwnedPageTypeCountsForUsers(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }

        // Sanitize + dedupe — same pattern as the other batched repo
        // methods. Reject zero/negative ids before SQL.
        $clean = [];
        foreach ($userIds as $id) {
            $intVal = (int) $id;
            if ($intVal > 0) {
                $clean[$intVal] = true;
            }
        }
        if ($clean === []) {
            return [];
        }
        $idList = array_keys($clean);

        global $wpdb;
        $placeholders = implode(',', array_fill(0, count($idList), '%d'));

        // Single GROUP BY scan over the ownership rows of these users, one
        // indexed postmeta look-up per page for its kind. Only published,
        // non-secret pages count (listablePageSql, F-427).
        $kind     = self::kindSql();
        $listable = self::listablePageSql('pm.pm_page_id');
        /** @var list<array{user_id: string, stored_kind: string, c: string}> $rows */
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT pm.pm_user_id AS user_id,
                        {$kind} AS stored_kind,
                        COUNT(*) AS c
                   FROM {$wpdb->prefix}peepso_page_members pm
                  WHERE pm.pm_user_id IN ({$placeholders})
                    AND pm.pm_user_status = 'member_owner'
                    AND {$listable}
                  GROUP BY pm.pm_user_id, stored_kind",
                ...$idList
            ),
            ARRAY_A
        );

        // Initialize every requested user with the default-zero shape.
        // Callers can read `result[$userId]` without a presence guard.
        $out = [];
        foreach ($idList as $id) {
            $out[$id] = self::ZERO_TYPE_COUNTS;
        }

        foreach (($rows ?: []) as $row) {
            $userId   = (int) $row['user_id'];
            $count    = (int) $row['c'];
            $typeKey  = array_search((string) $row['stored_kind'], self::TYPE_TO_STORED_KIND, true);
            if ($typeKey === false) {
                // A stored kind we don't know: skipped. A new kind needs a
                // contract bump, not a runtime fallback bucket.
                continue;
            }
            $out[$userId][$typeKey] += $count;
        }

        // Materialize the declared `array{validator,project,nft,dao}`
        // struct shape with explicit literal keys so PHPStan can prove
        // the return type. Variable-key mutation in the loop above
        // widens the inferred shape to `array<string,int>`; this final
        // rewrite collapses it back to the contract — every $idList
        // entry was initialised with ZERO_TYPE_COUNTS so the `??` is a
        // belt-and-braces no-op at runtime.
        $result = [];
        foreach ($out as $id => $counts) {
            $result[$id] = [
                'validator' => $counts['validator'] ?? 0,
                'project'   => $counts['project']   ?? 0,
                'nft'       => $counts['nft']       ?? 0,
                'dao'       => $counts['dao']       ?? 0,
            ];
        }
        return $result;
    }

    /**
     * IDs of users who own at least one `member_owner` page of the
     * canonical type. Drives the `/members?type=...` filter
     * — the endpoint pre-resolves the matching user_id list and
     * passes it to `WP_User_Query` via `include`.
     *
     * Unknown types short-circuit to an empty list so the endpoint's
     * fallback behavior (return no rows) is the safer of two failure
     * modes when a future client passes a yet-to-be-released type.
     *
     * One read over the ownership rows, GROUP BY user: the set of users
     * with at least one owned page of the requested type, decided by the
     * same kindSql() the counts use. A type without a stored kind ('dao')
     * lists nobody and reads nothing.
     *
     * Only published, non-secret pages count (listablePageSql, F-427).
     *
     * @param string $type Canonical type slug (validate via `isValidType`).
     * @return list<int>
     */
    public static function getUserIdsOwningPagesOfType(string $type): array
    {
        $storedKind = self::TYPE_TO_STORED_KIND[$type] ?? null;
        if ($storedKind === null) {
            return [];
        }

        global $wpdb;
        $kind     = self::kindSql();
        $listable = self::listablePageSql('pm.pm_page_id');

        /** @var list<array{user_id: string}> $rows */
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT pm.pm_user_id AS user_id
                   FROM {$wpdb->prefix}peepso_page_members pm
                  WHERE pm.pm_user_status = 'member_owner'
                    AND {$kind} = %s
                    AND {$listable}
                  GROUP BY pm.pm_user_id",
                $storedKind
            ),
            ARRAY_A
        );

        $out = [];
        foreach (($rows ?: []) as $row) {
            $userId = (int) $row['user_id'];
            if ($userId > 0) {
                $out[] = $userId;
            }
        }
        return $out;
    }

    /**
     * Reverse owner-to-pages lookup: given a set of user_ids, return
     * the `member_owner` page_ids they own. Caller-paginated set;
     * result is capped defensively (default 500).
     *
     * Drives §O2.1 EXTERNAL-slot resolver in HighlightsService, which
     * needs "pages owned by everyone the viewer follows" before
     * querying score_events on those pages. The viewer's watchlist is
     * user-keyed; the score-event stream is page-keyed — this method
     * is the bridge.
     *
     * Empty `$userIds` short-circuits (no SQL). The ordering by
     * `pm_id DESC` keeps newest memberships first so the most recently
     * established ownership pages surface earlier when the caller's
     * downstream LIMIT clips the list.
     *
     * @param list<int> $userIds Bounded by caller (typical 200 follows
     *                           from PeepSoFollowerRepository::getFollowing).
     * @param int       $limit   Defensive cap on returned page_ids.
     * @return list<int>
     */
    public static function getPageIdsOwnedByUsers(array $userIds, int $limit = 500): array
    {
        if ($userIds === []) {
            return [];
        }

        $clean = [];
        foreach ($userIds as $id) {
            $i = (int) $id;
            if ($i > 0) {
                $clean[$i] = true;
            }
        }
        if ($clean === []) {
            return [];
        }
        $idList = array_keys($clean);

        $cappedLimit = min(max($limit, 1), 1000);

        global $wpdb;
        $placeholders = implode(',', array_fill(0, count($idList), '%d'));

        /** @var list<array{page_id: string}> $rows */
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT pm_page_id AS page_id
                   FROM {$wpdb->prefix}peepso_page_members
                  WHERE pm_user_id IN ({$placeholders})
                    AND pm_user_status = 'member_owner'
                  ORDER BY pm_id DESC
                  LIMIT %d",
                ...array_merge($idList, [$cappedLimit])
            ),
            ARRAY_A
        );

        $out = [];
        foreach (($rows ?: []) as $row) {
            $pid = (int) $row['page_id'];
            if ($pid > 0) {
                $out[] = $pid;
            }
        }
        return $out;
    }
}
