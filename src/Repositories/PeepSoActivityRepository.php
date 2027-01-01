<?php

namespace BCC\Core\Repositories;

use BCC\Core\Contracts\ActivityReadFailedException;
use BCC\Core\Feed\FeedItemNormalizer;
use BCC\Core\Feed\PostVisibilityLevel;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Read-only access to PeepSo activity stream rows.
 *
 * Backing table: {prefix}peepso_activities, joined to wp_posts for
 * the actor / timestamp / active-state fields that PeepSo doesn't
 * persist on the activity row itself.
 *
 * PeepSo's actual schema (verified 2026-04-30):
 *   - act_id                  PK (peepso_activities)
 *   - act_owner_id            owner of the page/wall the activity lives on
 *   - act_module_id           module id (numeric for native PeepSo modules,
 *                             string for BCC-owned modules like 'review')
 *   - act_external_id         FK into wp_posts.ID (most modules) or a
 *                             module-specific sidecar table (BCC modules)
 *   - act_access              PeepSo visibility (public/friends/private)
 *   - (no act_user_id, act_time, or act_status columns)
 *
 * Derived fields (joined in by this repository):
 *   - act_user_id  ← wp_posts.post_author    (the actor)
 *   - act_time     ← wp_posts.post_date_gmt  (when the activity happened)
 *   - act_status   ← wp_posts.post_status    ('publish' = active row)
 *
 * Activities whose act_external_id doesn't resolve to a wp_post are
 * INNER-JOIN-filtered out. Today this means BCC-owned modules like
 * 'review' (sidecar id = bcc_trust_votes.id, no backing wp_post)
 * never surface here — that gap is tracked separately on the writer.
 *
 * Cursor format: opaque to client; encoded server-side as
 *   base64({"t":"<iso8601>","id":<act_id>}). Repository accepts the decoded
 *   tuple via $cursorTime + $cursorActId for keyset pagination.
 *
 * No SELECT *. No writes — PeepSo owns the write path.
 *
 * @phpstan-type ActivityRow object{
 *   act_id: int|numeric-string,
 *   act_user_id: int|numeric-string,
 *   act_owner_id: int|numeric-string,
 *   act_module_id: string,
 *   act_external_id: int|numeric-string,
 *   act_time: string,
 *   act_access: int|numeric-string,
 *   act_status: string,
 *   act_repost_id: int|numeric-string,
 *   bcc_page_class: string
 * }
 */
final class PeepSoActivityRepository
{
    // F-275: `trustedRows()` for the opt-in fail-loud reads below.
    use ProbesReads;

    private const TABLE_SUFFIX = 'peepso_activities';

    /**
     * The §F-02 per-post visibility predicate, as reusable parts.
     *
     * ⚠⚠ ONE COPY ON PURPOSE. Two readers apply this rule — the list
     * read ({@see getActivities}) and the single-post read
     * ({@see getById}) — and a feed that hid a post while its permalink
     * served it (or the reverse) would be worse than either behaviour
     * alone. A second hand-written copy of a sixty-line privacy
     * predicate is a drift waiting to happen, so there is exactly one.
     *
     * Returns the LEFT JOIN, the WHERE fragment, and the params in
     * PLACEHOLDER ORDER. ⚠ The caller must append `params` in the same
     * position it appends `where`: the binding is POSITIONAL and a
     * mismatch is silent — it would bind a viewer id where a friend id
     * belongs and quietly change who can see what.
     *
     * The rule itself: a post is visible at the STRICTER of its own
     * `act_access` and its AUTHOR's `peepso_users.usr_profile_acc`.
     * GREATEST picks the stricter because the ladder is ordered
     * (10 < 20 < 30 < 40). `act_access <= 0` normalises to 10 — BCC's own
     * writer stores 0, and PeepSo's `is_accessible_static` also treats 0
     * as public. The viewer always sees their own posts, which must be in
     * the SQL because one page carries many authors.
     *
     * ⚠⚠ THE LADDER IS RANGE-BASED, NOT EXACT-MATCH, and that is the
     * decision rather than an accident: `<= 10` public (which covers the
     * 0 BCC's own writer stores), `<= 20` members, `<= 30` friends,
     * anything above 30 denied.
     *
     * It matters because `act_access` is NOT a validated enum. PeepSo's
     * `change_post_privacy` writes it straight from
     * `$this->_input->int('acc')` with no check against {10,20,30,40}, so
     * a value like 15 is reachable today and a future PeepSo level would
     * arrive on upgrade. Under an exact-match `CASE`, every such value
     * fell to `ELSE 0` and the post became invisible to everyone but its
     * author — silently, and site-wide on a PeepSo upgrade. A post whose
     * author chose a stray level should be treated at the nearest
     * stricter rung, not deleted from view.
     *
     * ⚠ Above 30 still DENIES, so 40 ("only me") and anything beyond it
     * are unaffected: widening never admits a post that the old ladder
     * hid at 40, only ones it hid by accident.
     *
     * ⚠ The `GREATEST`/`COALESCE` expression is spelled out three times
     * because MySQL has no statement-local binding and a derived table
     * here would defeat the index on the feed query. It is built once in
     * PHP below so the three copies cannot drift.
     *
     * @param list<int>|null $viewerFriendIds Capped at {@see VIEWER_FRIEND_IDS_MAX}; over the cap is treated as EMPTY (deny), never truncated — truncating would admit the first N friends and deny the rest with no signal, making the gate depend on array order.
     * @return array{join: string, where: string, params: list<int>}
     */
    private static function f02PostVisibilityClause(int $viewerId, ?array $viewerFriendIds): array
    {
        global $wpdb;

        $friendsClean = [];
        if (is_array($viewerFriendIds)) {
            foreach ($viewerFriendIds as $fid) {
                $f = (int) $fid;
                if ($f > 0) {
                    $friendsClean[$f] = true;
                }
            }
        }
        $friendsClean = array_keys($friendsClean);

        if (count($friendsClean) > self::VIEWER_FRIEND_IDS_MAX) {
            $friendsClean = [];
        }

        // No friends (or anonymous) => the level-30 branch is a literal 0.
        // An empty `IN ()` is a SQL syntax error, and spelling the branch
        // out keeps the CASE total rather than relying on the catch-all.
        $friendBranch = '0';
        $friendParams = [];
        if ($viewerId > 0 && $friendsClean !== []) {
            $friendBranch = 'IF(p.post_author IN ('
                . implode(',', array_fill(0, count($friendsClean), '%d'))
                . '), 1, 0)';
            $friendParams = $friendsClean;
        }

        $params = [$viewerId, $viewerId, $viewerId];
        foreach ($friendParams as $fid) {
            $params[] = $fid;
        }

        // The effective level: the STRICTER of the post's own access and
        // its author's profile level, because the ladder is ordered
        // (10 < 20 < 30 < 40). `act_access <= 0` normalises to 10 - BCC's
        // own writer stores 0, and PeepSo's `is_accessible_static` also
        // treats 0 as public.
        //
        // ⚠ PostVisibilityLevel builds both the expression and the ladder,
        // and its effective() is their PHP twin, so the rule has one home.
        // PostVisibilityLevelSqlAgreementTest runs this clause against
        // that method value by value.
        // Page content has its own required page/actor policy in the adapter.
        // A private personal profile alone does not turn its page into a person.
        $effective = 'IF(a.act_module_id IN (207,208), '
            . PostVisibilityLevel::sqlStoredLevel('a.act_access') . ', '
            . PostVisibilityLevel::sqlEffective('a.act_access', 'pu.usr_profile_acc') . ')';

        return [
            // LEFT, not INNER, so an author with no PeepSo row still
            // appears - their level then COALESCEs to 10, the column's
            // schema default.
            'join'  => ' LEFT JOIN ' . $wpdb->prefix . 'peepso_users pu'
                . ' ON pu.usr_id = p.post_author',
            // Searched CASE on RANGES, so a stray level lands on the
            // nearest stricter rung instead of vanishing. See the
            // docblock for why that is the decision.
            'where' => '(' . PostVisibilityLevel::sqlLadder('p.post_author', $effective, $friendBranch) . ') = 1',
            'params' => $params,
        ];
    }

    /**
     * Post-meta marker tying a status post to the page it was written for.
     * bcc-trust stamps it after its write gate passes; the marker is the only
     * thing the page-scoped read filters on, so a post stays on its page
     * whatever happens to the author's standing later.
     */
    public const PAGE_TARGET_META = '_bcc_page_id';

    /**
     * Ceiling on `$restrictedGroupIds` and on `$viewerMemberGroupIds`,
     * for §3 bounded queries.
     *
     * The deny list is "non-public groups minus the viewer's memberships",
     * so for an ANONYMOUS viewer it is every non-public group on the site
     * and has no natural ceiling. Past this bound the list is refused and
     * the global `public_all` gate is kept instead — degrading closed.
     *
     * ⚠ This is a DEFENSIVE bound, not the binding one. The list's source,
     * `PeepSoGroupRepository::getNonOpenGroupIdsStrict()`, already refuses
     * to answer past its own 500 ceiling, so in practice a caller using
     * that seam can never reach this check. It is kept, and set to the
     * same 500, for a caller that builds a list some other way — not as
     * the thing standing between a large site and an unbounded IN list.
     */
    public const RESTRICTED_GROUP_IDS_MAX = 500;

    /**
     * Cap on `$viewerFriendIds` for the §F-02 per-post visibility gate.
     *
     * ⚠ Over the cap the list is treated as EMPTY, which DENIES every
     * level-30 post rather than admitting them. Over-strict, never leaky -
     * the same direction `$viewerMemberGroupIds` takes over its bound, and
     * for the same reason: a visibility gate that degrades toward "show
     * more" is not a gate. A viewer with more friends than this loses
     * sight of friends-only posts until the caller pages the list, which
     * is a visible, reportable shortfall rather than a silent disclosure.
     */
    public const VIEWER_FRIEND_IDS_MAX = 500;

    /**
     * `$groupGateMode` values. Named modes rather than a boolean because a
     * boolean let `[]` — which is also what a degraded lookup yields —
     * stand for "restricted from nothing" and drop the gate. A caller must
     * now say which rule it wants, and an unrecognised value relaxes
     * nothing.
     */
    public const GROUP_GATE_VIEWER_ACCESS = 'viewer_access';

    /** @see self::GROUP_GATE_VIEWER_ACCESS */
    public const GROUP_GATE_AUTHOR_SCOPED = 'author_scoped';

    /**
     * The visibilities a NON-MEMBER of a group may read, matching what the
     * group feed passes as `$groupVisibilityIn` for a non-member. Absent
     * visibility meta is not in this set, and absent means members_only.
     *
     * @var list<string>
     */
    private const NON_MEMBER_VISIBILITY = ['public_group', 'public_all'];

    /**
     * Explicit SELECT list — peepso_activities columns plus the three
     * fields synthesized from the wp_posts JOIN. Aliases keep the row
     * shape stable for the rest of the codebase (FeedItemNormalizer,
     * downstream services) so call sites don't need to know about the
     * JOIN.
     */
    /**
     * â  `act_repost_id` is here for F-346. It is on the same row, so it
     * costs nothing to select, and it is what makes the repost ROOT
     * resolvable from one `getById()` â PeepSo always stores the ROOT in
     * this column (it calls `get_repost_root()` first), so
     * `root = act_repost_id > 0 ? act_repost_id : act_id` is exact in ONE
     * hop and no caller has to reimplement PeepSo's recursive hierarchy
     * query. Widening COLUMNS rather than adding a second read keeps a
     * single path onto this table (Â§1).
     */
    /** {@see postStatusOrUnknown()}: the read RAN and there is no such post. */
    public const POST_GONE = '';

    private const COLUMNS = 'a.act_id, p.post_author AS act_user_id, a.act_owner_id, a.act_module_id, a.act_external_id, p.post_date_gmt AS act_time, a.act_access, p.post_status AS act_status, a.act_repost_id';

    private static function table(): string
    {
        global $wpdb;
        return $wpdb->prefix . self::TABLE_SUFFIX;
    }

    /**
     * Logical affinity is deliberately broader than exact validity. A wrong
     * numeric module or noncanonical page marker must not become personal.
     */
    private static function pageAffinitySql(): string
    {
        global $wpdb;
        return "(a.act_module_id IN (207,208) OR p.post_type = 'bcc_page_post'"
            . " OR EXISTS (SELECT 1 FROM {$wpdb->postmeta} pa_pm"
            . " WHERE pa_pm.post_id = p.ID AND pa_pm.meta_key = '_bcc_activity_module'"
            . " AND pa_pm.meta_value IN ('page_status','page_announcement')))";
    }

    /**
     * All logical-key rows must carry the same exact server-written bytes.
     * Identical duplicates are harmless; absent/NULL/conflicting rows deny.
     */
    private static function exactPageModuleSql(string $module): string
    {
        global $wpdb;
        // The only callers below supply these code-owned constant values.
        return "EXISTS (SELECT 1 FROM {$wpdb->postmeta} pv_pm"
            . " WHERE pv_pm.post_id = p.ID AND pv_pm.meta_key = '_bcc_activity_module'"
            . " AND CAST(pv_pm.meta_key AS BINARY) = '_bcc_activity_module'"
            . " AND CAST(pv_pm.meta_value AS BINARY) = '{$module}')"
            . " AND NOT EXISTS (SELECT 1 FROM {$wpdb->postmeta} pc_pm"
            . " WHERE pc_pm.post_id = p.ID AND pc_pm.meta_key = '_bcc_activity_module'"
            . " AND (pc_pm.meta_value IS NULL"
            . " OR CAST(pc_pm.meta_key AS BINARY) <> '_bcc_activity_module'"
            . " OR CAST(pc_pm.meta_value AS BINARY) <> '{$module}'))";
    }

    /**
     * The posts of these authors and these pages' own posts, as a condition
     * on the post. A page's own posts are its announcements, whose page is the
     * post's parent, and the posts written for it, which carry
     * {@see self::PAGE_TARGET_META}. Whoever wrote them; what the same member
     * writes elsewhere is not the page's.
     *
     * One list of post ids, and not three conditions joined by OR: each part
     * then has its own index, while an OR over two tables reads every post
     * there is. An id that is in the list twice still gives one row.
     *
     * Binds the authors, the pages as integers for the parent, and the pages
     * once more as strings for the marker (`meta_value` is text).
     *
     * @param int<0, max>  $authors how many author ids are bound
     * @param positive-int $pages   how many page ids are bound, twice
     */
    private static function ofAuthorsOrPagesSql(int $authors, int $pages): string
    {
        global $wpdb;
        $ids      = implode(',', array_fill(0, $pages, '%d'));
        $marked   = implode(',', array_fill(0, $pages, '%s'));
        $byAuthor = $authors === 0 ? '' : "SELECT ID FROM {$wpdb->posts} WHERE post_author IN ("
            . implode(',', array_fill(0, $authors, '%d')) . ') UNION ALL ';

        return "p.ID IN (SELECT src.ID FROM ({$byAuthor}"
            . "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'bcc_announcement' AND post_parent IN ({$ids})"
            . " UNION ALL SELECT post_id FROM {$wpdb->postmeta}"
            . " WHERE meta_key = '" . self::PAGE_TARGET_META . "' AND meta_value IN ({$marked})) src)";
    }

    /** One fact template shared by list, permalink and pre-limit refusal. */
    private static function pageClassSql(): string
    {
        $topLevel = '(a.act_owner_id = 0'
            . ' AND (a.act_comment_object_id = 0 OR a.act_comment_object_id IS NULL)'
            . ' AND (a.act_comment_module_id = 0 OR a.act_comment_module_id IS NULL)'
            . ' AND (a.act_repost_id = 0 OR a.act_repost_id IS NULL))';
        return 'CASE WHEN NOT ' . self::pageAffinitySql() . " THEN 'personal'"
            . " WHEN a.act_module_id = 207 AND CAST(p.post_type AS BINARY) = 'bcc_page_post'"
            . ' AND ' . $topLevel . ' AND ' . self::exactPageModuleSql('page_status') . " THEN 'page_status'"
            . " WHEN a.act_module_id = 208 AND CAST(p.post_type AS BINARY) = 'bcc_announcement'"
            . ' AND ' . $topLevel . ' AND ' . self::exactPageModuleSql('page_announcement') . " THEN 'page_announcement'"
            . " ELSE 'invalid' END";
    }

    /**
     * Activities chronological-newest-first, optionally filtered by author set
     * and module set. Used by ActivityFeedService for `following` and `signals`
     * scopes (the `for_you` scope adds ranking on top — out of scope here).
     *
     * @param list<int>|null $authorIds         null = no author filter; [] = no posts (returns []); non-empty list = only those authors.
     * @param list<int|string>|null $moduleIds  null = all public modules; [] = no posts; non-empty list = only those modules. Each entry is a numeric module id or a module NAME ('blog', 'signal'); names are resolved through FeedItemNormalizer::moduleIdsFor() (F-392). The result is then cut down to the public feed's modules (FeedItemNormalizer::withinPublicFeedModules()), so a list can only NARROW the public feed: a non-public module such as 6 (DMs) is dropped, never queried. A list with nothing left returns no posts.
     * @param list<int>|null $excludedAuthorIds null/[] = no exclusion; non-empty list = drop these authors. Used by the feed ranker to apply §O4.1 caution/risky shadow-limit without coupling bcc-core to bcc-trust's tier concept.
     * @param list<int>|null $excludedActIds    null/[] = no exclusion; non-empty list = drop these specific act_ids. Used by §K1 Phase C moderation hide so individual posts can be suppressed without touching their author or module. Same coupling-avoidance pattern as $excludedAuthorIds — bcc-core stays unaware of WHY the ids are hidden.
     * @param int|null $onlyForGroupId          null = no group filter; positive int = only activities whose backing wp_post lives in this PeepSo group (joined via `peepso_group_id` post-meta). Used by /bcc/v1/groups/{id}/feed for the group-scoped feed; bcc-trust's caller handles the privacy gate before invoking this.
     * @param list<int>|null $excludedGroupIds  INERT for global-feed inclusion as of the per-post-visibility phase. The non-group (global) feed now syndicates a group-tagged post ONLY when it carries `_bcc_post_visibility = 'public_all'` post-meta; non-group posts (no `peepso_group_id`) are always included. The old "(non-open groups) - (viewer memberships)" exclusion-list no longer drives the WHERE — the per-post visibility gate supersedes it. The param is retained in the signature so existing callers (which still pass a computed list) keep working without churn, but it is intentionally unused in the query. Removed cleanly when the call sites stop computing the list.
     * @param list<string>|null $groupVisibilityIn Per-post visibility allow-list for the GROUP-SCOPED path. Only applies when non-null AND `$onlyForGroupId !== null`. Adds an INNER JOIN on `_bcc_post_visibility` post-meta restricting to the given values (bcc-trust passes ['public_group','public_all'] for a non-member teaser feed). INNER (not LEFT) JOIN: posts with absent `_bcc_post_visibility` meta are EXCLUDED for non-members — absent ⇒ members_only ⇒ hidden — which is the security invariant. When null (member read) the join is omitted so members see every post in the group. Ignored on the global path (`$onlyForGroupId === null`), which has its own 'public_all' gate.
     * @param ?string $hashtag Optional hashtag filter (tag text WITHOUT the leading '#'). When a non-empty string, restricts the candidate set to activities whose backing wp_post.post_content carries #tag as a whole word, by PeepSo's own predicate (`PeepSo::hashtags_query_where`, shared via PeepSoHashtagRepository::matchSql — F-268), so the filtered set is exactly what the public trending recount counts. null/'' = no hashtag filter. The filter is a pure narrowing predicate — it can never WIDEN the candidate set, so every other visibility / exclusion clause still applies in full.
     * @param ?string $hallFeed Ranked-Hall channel selector for the GROUP-SCOPED path only (Rank Phase 7, §21.3). Only applies when `$onlyForGroupId !== null`; ignored (no-op) on every global path. 'ranked' → INNER JOIN on `_bcc_ranked_feed = '1'` post-meta so ONLY ranked-channel posts surface. 'main' → LEFT JOIN + IS NULL anti-join so ranked-channel posts are EXCLUDED from the group's main feed. null = no channel filter (legacy callers unchanged). bcc-trust's FeedRankingService passes 'ranked'/'main' for /groups/{id}/feed; the write-side gate (Journeyman+ AND Neutral+ AND Hall member) lives in bcc-trust — bcc-core stays unaware of the policy, same coupling-avoidance pattern as the exclusion channels above.
     * @param int|null $onlyForPageId           null = no page filter; positive int = only activities whose backing wp_post carries {@see self::PAGE_TARGET_META} post-meta matching this page; non-positive = no posts (returns []). Used by /bcc/v1/pages/{id}/feed. INNER JOIN on the marker alone: the author's current standing is deliberately not consulted here. Pure narrowing — the global-feed visibility gate below still applies, since this path leaves `$onlyForGroupId` null.
     * @param list<int>|null $restrictedGroupIds ENFORCED group exclusion — drops any activity whose backing wp_post is in one of these PeepSo groups. null = no list supplied; [] = supplied and empty ("restricted from nothing"); the two are NOT interchangeable, see `$groupGateMode`. ⚠ Deliberately NOT the same thing as `$excludedGroupIds` above, which is INERT: that one is a no-op kept for caller compatibility, so an exclusion passed there filters NOTHING. Use THIS param when a read must actually hide group content — the profile Blog tab (`/users/{handle}/blog`) passes the viewer's restricted-group list so a blog written inside a group the viewer may not see cannot surface on a public profile. Enforced as a per-post `NOT EXISTS` subquery, NOT a join: a post carrying two `peepso_group_id` rows (one restricted, one allowed) is DROPPED, where a join plus `NOT IN` would have let the allowed row satisfy the predicate and `SELECT DISTINCT` would have collapsed it back in. A post in no group always survives. Ids are de-duplicated and integer-cast before binding. Capped at {@see self::RESTRICTED_GROUP_IDS_MAX} — a longer list is REFUSED and the global gate kept, never silently truncated. bcc-core stays unaware of WHY a group is restricted — bcc-trust computes the list, same coupling-avoidance pattern as `$excludedAuthorIds`.
     * @param string|null $groupGateMode Which group-visibility rule this read wants, in place of the global-feed `public_all` gate. null (DEFAULT, every pre-existing caller) = unchanged: a group-tagged post reaches a non-group-scoped read only when it carries `_bcc_post_visibility = 'public_all'`. {@see self::GROUP_GATE_VIEWER_ACCESS} = "can the viewer see the group", for reading SOMEONE ELSE's profile Blog tab — HONOURED ONLY when `$restrictedGroupIds` is non-null and within the cap, so a caller whose lookup degraded and passed nothing keeps the stricter gate instead of leaking; it also applies the members_only parity clause, which needs `$viewerMemberGroupIds`. It also drops a post tagged with a group that no longer exists, unless every visibility row of the post is `public_all`. {@see self::GROUP_GATE_AUTHOR_SCOPED} = the author reading their OWN rows, where no deny list is required or consulted because every row the query can return is already theirs (and stays visible to them after they leave the group). ⚠ AUTHOR_SCOPED is PROVEN, not trusted: it is honoured only when `$authorIds` is exactly one id and it equals `$viewerId`, so passing the mode on a site-wide read relaxes nothing. ⚠ An unrecognised value relaxes NOTHING — this is deliberately not a boolean, because a boolean allowed `[]` to drop the gate and `[]` is also what a failed membership lookup produces. Ignored when `$onlyForGroupId !== null`, which has its own gate.
     * @param int $viewerId The viewer this read is for. Required to make {@see self::GROUP_GATE_AUTHOR_SCOPED} stick: that mode is honoured ONLY when `$authorIds` is exactly one id AND it equals this viewer, so the repository proves the read really is confined to the viewer's own rows instead of trusting a mode string. 0 (default) means "no viewer asserted", which makes AUTHOR_SCOPED a no-op. Not used by any other mode.
     * @param list<int>|null $viewerMemberGroupIds The groups the viewer BELONGS to. Only read on the {@see self::GROUP_GATE_VIEWER_ACCESS} path, where it carries the members_only parity rule: a post in one of these groups is visible at ANY visibility, while a post in a group the viewer merely can SEE (an open group they have not joined) is visible only at `public_group` / `public_all` — matching what the group feed already does for a non-member. Absent visibility meta counts as members_only and is therefore hidden from a non-member. null/[] = treat the viewer as a member of nothing, which is correct for an anonymous reader. Bounded by {@see self::RESTRICTED_GROUP_IDS_MAX}; over the bound the membership clause is dropped, which costs a member sight of their own groups' members_only posts and leaks nothing.
     * @param list<int>|null $viewerFriendIds The authors the VIEWER is a friend of, for the level-30 branch of `$enforcePostVisibility`. ⚠ bcc-core deliberately does NOT discover this itself: friendship lives in `peepso_user_friends`, a table owned by the OPTIONAL peepso-friends plugin, and joining it would make the main feed query depend on an add-on that may not be installed - a missing table turns the most important read in the product into a SQL error. bcc-trust computes the list (it already wraps `PeepSoFriendsModel` behind `PeepSoFriendGate`) and passes it, exactly the coupling-avoidance pattern `$excludedAuthorIds`, `$excludedActIds` and `$restrictedGroupIds` already use - bcc-core stays unaware of what a "friend" is and only applies the rule. null/[] = the viewer is a friend of nobody, which is correct for an anonymous reader and makes every level-30 post invisible except the viewer's own. Ids are de-duplicated and integer-cast. Capped at {@see self::VIEWER_FRIEND_IDS_MAX}, and over the cap treated as EMPTY (deny), never truncated.
     * @param bool $enforcePostVisibility OPT-IN switch for the §F-02 per-post gate; `false` (the default, and every pre-existing caller) leaves behaviour byte-identical. When true, a post is visible only at the STRICTER of its own `act_access` and its AUTHOR's `peepso_users.usr_profile_acc`, so setting a profile to "friends" or "only me" retroactively narrows the posts already written under it. The ladder: 0 and 10 = everyone (0 is what BCC's own writer stores, and PeepSo's `is_accessible_static` also treats 0 as public); 20 = any signed-in viewer; 30 = `$viewerFriendIds`; 40 = nobody. The viewer ALWAYS sees their own posts at any level, which must be in the SQL because a feed page carries many authors. ⚠ An unrecognised level DENIES - the `CASE` has no catch-all that admits. ⚠ ADMINS are NOT exempted here: an admin read is expressed by the caller passing `false`, because encoding a capability check in a repository would put policy in the wrong layer. ⚠ A missing `peepso_users` row counts as 10 (public), matching that column's schema default and what bcc-trust's own reader returns when PeepSo is absent - not a deliberate fail-open, but say so when auditing.
     * @param bool $throwOnReadFailure F-275, OPT-IN. `false` (the default, and every pre-existing caller) keeps the historical answer, where a failed read returns `[]` exactly like "no rows". When true, a read that did not run throws {@see ActivityReadFailedException} instead, so a feed can answer "try again" rather than "nothing here". The statement is the same either way; only how its result is read differs ({@see ProbesReads::trustedRows()}). ⚠ The `[]` short-circuits above (an empty author or module list, a non-positive group or page id) are genuine "no matches" and never throw.
     * @param list<int>|null $onlyForGroupIds F-416 "My Groups": the groups the viewer is an ACTIVE member of. null (the default, and every pre-existing caller) = no such filter, byte-identical SQL. Non-null = a MEMBER read across those groups: a post qualifies when it is in at least one of them (a per-post EXISTS, so a duplicate `peepso_group_id` row cannot multiply rows) - the same admission as a group's own feed, which admits any post carrying the group, so the union of the viewer's rooms shows exactly what each room shows. The global `public_all` gate and the F-23 syndication gate are SKIPPED, as on the `$onlyForGroupId` path, because members see every post in their own groups, members_only included. ⚠ bcc-core does not check membership here: the caller passes the list (bcc-trust reads it through {@see PeepSoGroupRepository::getActiveMemberGroupIdsOrFail()}). `[]` = a member of nothing → no rows; over {@see self::RESTRICTED_GROUP_IDS_MAX} → no rows (refused, never truncated). Ignored when `$onlyForGroupId` is set. ⚠ Appended LAST: the parameters before it are passed positionally by existing callers.
     * @param list<int>|null $softExcludedAuthorIds Authors dropped EXCEPT on a post inside one of `$softExclusionExemptGroupIds` (F-416: bcc-trust's reputation shadow-limit on "My Groups", which a group's own feed lifts inside NFT holder rooms). null/[] = no such filter. Hard exclusions (blocks) belong in `$excludedAuthorIds`, which no group exempts. A channel only: bcc-core does not know why an author is listed.
     * @param list<int>|null $softExclusionExemptGroupIds Groups whose posts are exempt from `$softExcludedAuthorIds`. Per-post EXISTS. null/[] or over {@see self::RESTRICTED_GROUP_IDS_MAX} = no exemption, so the soft exclusion applies everywhere (restrictive, never leaky). Read only when `$softExcludedAuthorIds` is non-empty.
     * @param list<int>|null $orWatchedPageIds Pages whose own posts are read ALONGSIDE `$authorIds`: a post qualifies when its author is listed OR it belongs to one of these pages ({@see ofAuthorsOrPagesSql()}). Read only on the author path (`$authorIds` non-null); ignored on every other. null/[] (the default, and every pre-existing caller) = byte-identical SQL. `$authorIds === []` with pages here reads the pages alone. It widens only WHO may appear: every exclusion and visibility gate still applies to a page's post as to any other. ⚠ bcc-core does not check who may see a page: the caller passes only pages the viewer may open.
     * @return list<ActivityRow>
     * @phpstan-return list<ActivityRow>
     * @throws ActivityReadFailedException only when `$throwOnReadFailure` is true
     */
    public static function getActivities(
        ?array $authorIds = null,
        ?array $moduleIds = null,
        ?string $cursorTime = null,
        ?int $cursorActId = null,
        int $limit = 20,
        ?array $excludedAuthorIds = null,
        ?array $excludedActIds = null,
        ?int $onlyForGroupId = null,
        ?array $excludedGroupIds = null,
        ?array $groupVisibilityIn = null,
        ?string $hashtag = null,
        ?string $hallFeed = null,
        ?int $onlyForPageId = null,
        ?array $restrictedGroupIds = null,
        ?string $groupGateMode = null,
        ?array $viewerMemberGroupIds = null,
        int $viewerId = 0,
        ?array $viewerFriendIds = null,
        bool $enforcePostVisibility = false,
        bool $throwOnReadFailure = false,
        ?array $onlyForGroupIds = null,
        ?array $softExcludedAuthorIds = null,
        ?array $softExclusionExemptGroupIds = null,
        ?array $orWatchedPageIds = null
    ): array {
        global $wpdb;

        // F-392: an explicit module list is resolved to real numeric module
        // ids before anything else. act_module_id is a SMALLINT, and a module
        // NAME bound as a string ('signal', 'blog') is cast to 0 by MySQL, so
        // `IN ('signal')` matched the legacy module-0 rows the default gate
        // denies, and `IN ('blog')` never matched a blog (204). A list that
        // resolves to nothing is the empty set below, never "every module".
        //
        // ⚠ Then it is cut down to the public feed's modules, for EVERY
        // caller. A list can only narrow the public feed, never widen it:
        // without this, a caller passing [6] would read direct messages.
        // Today every explicit list is a code constant, so this is a
        // ceiling, not a filter anything currently trips. A list with
        // nothing public left is the same empty set: no rows, no query.
        if ($moduleIds !== null) {
            $moduleIds = FeedItemNormalizer::withinPublicFeedModules(
                FeedItemNormalizer::moduleIdsFor($moduleIds)
            );
        }

        // The watched pages widen the author filter and nothing else.
        $watchedPageIds = $authorIds === null ? [] : array_values(array_unique(array_filter(
            array_map('intval', $orWatchedPageIds ?? []),
            static fn (int $id): bool => $id > 0
        )));

        // Empty filter set means "no possible matches" — short-circuit before
        // building a SQL IN () clause that would otherwise be invalid.
        if (($authorIds === [] && $watchedPageIds === []) || $moduleIds === []) {
            return [];
        }
        if ($onlyForGroupId !== null && $onlyForGroupId <= 0) {
            return [];
        }
        if ($onlyForPageId !== null && $onlyForPageId <= 0) {
            return [];
        }

        // F-416 "My Groups": a MEMBER read across the viewer's own groups.
        // Ignored when $onlyForGroupId is set (that path reads one room). An
        // empty list is "a member of nothing"; a list over the cap is refused
        // rather than truncated, so it can never silently read a subset that
        // the caller did not choose.
        $onlyForGroupIdsClean = null;
        if ($onlyForGroupIds !== null && $onlyForGroupId === null) {
            $onlyForGroupIdsClean = array_values(array_unique(array_filter(
                array_map('intval', $onlyForGroupIds),
                static fn (int $id): bool => $id > 0
            )));
            if ($onlyForGroupIdsClean === [] || count($onlyForGroupIdsClean) > self::RESTRICTED_GROUP_IDS_MAX) {
                return [];
            }
        }

        // INNER JOIN wp_posts: actor + timestamp + active-state all live
        // there. post_status='publish' replaces the historical
        // (nonexistent) act_status filter — soft-deleted PeepSo activities
        // are reflected via post_status changes (trash, draft).
        //
        // Exclude comment activity rows. PeepSo writes a peepso_activities
        // row for EVERY comment (act_external_id = the comment's own
        // wp_post, act_comment_object_id = the parent post's id). Without
        // this guard those rows INNER JOIN a published wp_post and leak
        // into the feed as if they were top-level posts. This is the exact
        // inverse of the `act_comment_object_id > 0` predicate every
        // CommentRepository read uses to SELECT comments. NULL-safe in case
        // a non-comment row stores NULL rather than 0.
        $where  = [
            "p.post_status = 'publish'",
            '(a.act_comment_object_id = 0 OR a.act_comment_object_id IS NULL)',
            '(' . self::pageClassSql() . ") <> 'invalid'",
        ];
        // Personal walls/following and every group scope have no page origin.
        if ($authorIds !== null || $onlyForGroupId !== null || $onlyForGroupIdsClean !== null) {
            $where[] = 'NOT ' . self::pageAffinitySql();
        }
        // $wpdb->prepare binds placeholders strictly left-to-right against
        // the argument list. JOIN clauses render BEFORE the WHERE clause in
        // the final SQL string, so any JOIN-bound params MUST precede the
        // WHERE-bound params in the argument list. We collect JOIN params in
        // a separate bucket and prepend them at the end (see $params merge
        // before prepare()).
        $joinParams = [];
        $params     = [];

        if ($authorIds !== null) {
            $placeholders = implode(',', array_fill(0, count($authorIds), '%d'));
            $where[]      = $watchedPageIds === []
                ? "p.post_author IN ({$placeholders})"
                : self::ofAuthorsOrPagesSql(count($authorIds), count($watchedPageIds));
            foreach ($authorIds as $id) {
                $params[] = (int) $id;
            }
            array_push($params, ...$watchedPageIds, ...array_map('strval', $watchedPageIds));
        }

        if ($excludedAuthorIds !== null && $excludedAuthorIds !== []) {
            $placeholders = implode(',', array_fill(0, count($excludedAuthorIds), '%d'));
            $where[]      = "p.post_author NOT IN ({$placeholders})";
            foreach ($excludedAuthorIds as $id) {
                $params[] = (int) $id;
            }
        }

        if ($excludedActIds !== null && $excludedActIds !== []) {
            $placeholders = implode(',', array_fill(0, count($excludedActIds), '%d'));
            $where[]      = "a.act_id NOT IN ({$placeholders})";
            foreach ($excludedActIds as $id) {
                $params[] = (int) $id;
            }
        }

        // Soft author exclusion (F-416): these authors are dropped EXCEPT on
        // a post inside one of $softExclusionExemptGroupIds. bcc-trust uses
        // it for the reputation shadow-limit on "My Groups", which a group's
        // own feed lifts inside NFT holder rooms; the feed must show what the
        // room shows. A channel only: bcc-core does not know why an author or
        // a group is listed. Hard exclusions (blocks) stay in
        // $excludedAuthorIds, which no group exempts.
        //
        // The exemption is a per-post EXISTS, so a duplicate group row cannot
        // multiply rows. Over the cap the exemption list is DROPPED, which
        // applies the exclusion everywhere: restrictive, never leaky.
        if ($softExcludedAuthorIds !== null && $softExcludedAuthorIds !== []) {
            $softClean   = array_values(array_unique(array_map('intval', $softExcludedAuthorIds)));
            $exemptClean = [];
            if ($softExclusionExemptGroupIds !== null) {
                $exemptClean = array_values(array_unique(array_filter(
                    array_map('intval', $softExclusionExemptGroupIds),
                    static fn (int $id): bool => $id > 0
                )));
                if (count($exemptClean) > self::RESTRICTED_GROUP_IDS_MAX) {
                    $exemptClean = [];
                }
            }

            $softPlaceholders = implode(',', array_fill(0, count($softClean), '%d'));
            if ($exemptClean === []) {
                $where[] = "p.post_author NOT IN ({$softPlaceholders})";
            } else {
                $exemptPlaceholders = implode(',', array_fill(0, count($exemptClean), '%s'));
                $where[] = "(p.post_author NOT IN ({$softPlaceholders})"
                    . ' OR EXISTS (SELECT 1 FROM ' . $wpdb->postmeta . ' se_pm'
                    . ' WHERE se_pm.post_id = p.ID'
                    . ' AND se_pm.meta_key = \'peepso_group_id\''
                    . ' AND se_pm.meta_value IN (' . $exemptPlaceholders . ')))';
            }
            foreach ($softClean as $id) {
                $params[] = $id;
            }
            foreach ($exemptClean as $gid) {
                $params[] = (string) $gid;
            }
        }

        // "My Groups" allow-list: the post is in at least one of the viewer's
        // groups. A per-post EXISTS, so a duplicate `peepso_group_id` row
        // cannot multiply rows. ⚠ Deliberately the SAME admission as a
        // group's own feed (the `$onlyForGroupId` INNER JOIN admits any post
        // carrying that group, whatever else it carries): "My Groups" is the
        // union of the viewer's rooms and must show exactly what opening each
        // room shows. A post tagged {member group, other group} is therefore
        // shown here because its member room already shows it.
        if ($onlyForGroupIdsClean !== null) {
            $ogPlaceholders = implode(',', array_fill(0, count($onlyForGroupIdsClean), '%s'));
            $where[] = 'EXISTS (SELECT 1 FROM ' . $wpdb->postmeta . ' og_pm'
                . ' WHERE og_pm.post_id = p.ID'
                . ' AND og_pm.meta_key = \'peepso_group_id\''
                . ' AND og_pm.meta_value IN (' . $ogPlaceholders . '))';
            foreach ($onlyForGroupIdsClean as $gid) {
                $params[] = (string) $gid;
            }
        }

        // Module allowlist gate (fail-closed). A null $moduleIds
        // historically meant "no module filter", which let PeepSo-native
        // non-post modules (6 DMs, 8 group-join stream, 9 page-wall,
        // 30 polls, 111 backgrounds, 6661 peepso-blog) and any unknown
        // module leak into the public feed. The default now narrows to the
        // canonical public-feed allowlist ({@see FeedItemNormalizer::publicFeedModuleIds()}
        // — status/photo + BCC 200-range). An explicit $moduleIds list
        // (e.g. the signals scope, or the blog tab's ['blog']) binds the
        // numeric ids it resolved to above, as integers, already cut down
        // to that same allowlist.
        if ($moduleIds === null) {
            $allowedModuleIds = FeedItemNormalizer::publicFeedModuleIds();
            if ($allowedModuleIds === []) {
                return [];
            }
            $placeholders = implode(',', array_fill(0, count($allowedModuleIds), '%d'));
            $where[]      = "a.act_module_id IN ({$placeholders})";
            foreach ($allowedModuleIds as $m) {
                $params[] = $m;
            }
        } else {
            $placeholders = implode(',', array_fill(0, count($moduleIds), '%d'));
            $where[]      = "a.act_module_id IN ({$placeholders})";
            foreach ($moduleIds as $m) {
                $params[] = $m;
            }
        }

        // Keyset pagination: (post_date_gmt DESC, act_id DESC) with strict tiebreak.
        if ($cursorTime !== null && $cursorActId !== null) {
            $where[]  = '(p.post_date_gmt < %s OR (p.post_date_gmt = %s AND a.act_id < %d))';
            $params[] = $cursorTime;
            $params[] = $cursorTime;
            $params[] = $cursorActId;
        }

        // Hashtag filter — narrow the candidate set to posts that carry
        // #tag as a WHOLE WORD, by PeepSo's own predicate, shared with the
        // public trending recount (PeepSoHashtagRepository::matchSql), so
        // the tag feed shows exactly the posts trending counts. F-268: a
        // bare `LIKE '%#tag%'` here matched `#ethereum` for `#eth` and
        // `&#039;` for `039`. This is a WHERE param: it renders AFTER any
        // JOIN params and BEFORE the LIMIT, matching the strict
        // left-to-right prepare ordering — appended to $params (not
        // $joinParams) at the point its placeholder appears.
        if (is_string($hashtag) && $hashtag !== '') {
            $where[]  = PeepSoHashtagRepository::matchSql('p.post_content');
            $params[] = PeepSoHashtagRepository::matchParam($hashtag);
        }

        // Group scope: filter to activities whose backing wp_post lives in
        // a specific PeepSo group. PeepSo writes `peepso_group_id` post-meta
        // when a status / photo / GIF post is created inside a group; the
        // INNER JOIN here is the cheapest way to scope the candidate set
        // server-side (uses postmeta's (post_id, meta_key) index, which
        // is one of WP's tightest). The caller (bcc-trust GroupsService)
        // is responsible for the privacy gate — secret/closed groups must
        // never reach this filter for non-members.
        $groupJoin = '';
        if ($onlyForGroupId !== null) {
            $groupJoin = ' INNER JOIN ' . $wpdb->postmeta . ' gm_pm
                              ON gm_pm.post_id   = p.ID
                             AND gm_pm.meta_key  = \'peepso_group_id\'
                             AND gm_pm.meta_value = %s ';
            $joinParams[] = (string) $onlyForGroupId;
        }

        // Per-post visibility scope (group-scoped path only).
        //
        // When a non-member reads the group teaser, bcc-trust passes
        // $groupVisibilityIn = ['public_group','public_all']: the post must
        // carry `_bcc_post_visibility`, and EVERY row of it must be one of
        // those values (GroupSyndicationGate::everyRowIn, per post).
        //
        // A post with NO `_bcc_post_visibility` row (absent ⇒ members_only
        // ⇒ hidden) is EXCLUDED, as is one whose duplicate rows disagree
        // (strictest-wins): members_only and absent-meta posts never reach
        // a non-member. Subqueries, not a join, so nothing multiplies rows.
        //
        // Member reads pass $groupVisibilityIn = null → no clause → members
        // see every post including members_only. Only meaningful on the
        // group-scoped path; the guard requires $onlyForGroupId.
        if ($groupVisibilityIn !== null && $groupVisibilityIn !== [] && $onlyForGroupId !== null) {
            $visibilityIn = \BCC\Core\Feed\GroupSyndicationGate::everyRowIn(
                $wpdb->postmeta,
                'p',
                'vis_in_pm',
                \BCC\Core\Feed\GroupSyndicationGate::META_VISIBILITY,
                array_values(array_map('strval', $groupVisibilityIn))
            );
            $where[] = $visibilityIn['where'];
            foreach ($visibilityIn['params'] as $param) {
                $params[] = $param;
            }
        }

        // Page scope: filter to activities whose backing wp_post was written
        // for a specific page. Same INNER JOIN shape as the group scope above,
        // on a marker this codebase writes itself. Bound here, after gm_pm,
        // because that is the order the joins render in $sql.
        $pageJoin = '';
        if ($onlyForPageId !== null) {
            $pageJoin = ' INNER JOIN ' . $wpdb->postmeta . ' pg_pm
                             ON pg_pm.post_id    = p.ID
                            AND pg_pm.meta_key   = \'' . self::PAGE_TARGET_META . '\'
                            AND pg_pm.meta_value = %s ';
            $joinParams[] = (string) $onlyForPageId;
        }

        // Ranked-Hall channel filter (group-scoped path ONLY — Rank
        // Phase 7, §21.3 per-Hall second feed).
        //
        //   'ranked' → INNER JOIN on `_bcc_ranked_feed = '1'`: only
        //              posts explicitly stamped into the ranked channel
        //              surface. Absent meta ⇒ main-channel post ⇒
        //              excluded here.
        //   'main'   → LEFT JOIN + IS NULL anti-join: ranked-channel
        //              posts are excluded from the group's main feed so
        //              the two channels never double-serve a post.
        //   null     → no channel filter (legacy/global callers).
        //
        // Literal meta key/value (no placeholders) — constants, same
        // inline style as the `peepso_group_id` JOIN above. Guarded on
        // $onlyForGroupId so the global feed can never grow this JOIN.
        $rankedJoin = '';
        if ($onlyForGroupId !== null && $hallFeed === 'ranked') {
            $rankedJoin = ' INNER JOIN ' . $wpdb->postmeta . ' rk_pm
                               ON rk_pm.post_id    = p.ID
                              AND rk_pm.meta_key   = \'_bcc_ranked_feed\'
                              AND rk_pm.meta_value = \'1\' ';
        } elseif ($onlyForGroupId !== null && $hallFeed === 'main') {
            $rankedJoin = ' LEFT JOIN ' . $wpdb->postmeta . ' rk_pm
                              ON rk_pm.post_id  = p.ID
                             AND rk_pm.meta_key = \'_bcc_ranked_feed\' ';
            $where[] = 'rk_pm.post_id IS NULL';
        }

        // Global-feed visibility gate (non-group path only).
        //
        // Rule: a group-tagged post (one carrying `peepso_group_id`
        // post-meta) appears in the GLOBAL feed ONLY when it also carries
        // `_bcc_post_visibility = 'public_all'`. Posts NOT inside any
        // group (no `peepso_group_id` meta row at all) are preserved
        // unconditionally.
        //
        // Two LEFT JOINs with NULL-passthrough:
        //   - gx_pm  → the `peepso_group_id` marker. NULL ⇒ non-group post.
        //   - vis_pm → the `_bcc_post_visibility` marker. NULL ⇒ treat as
        //              members_only (no migration; absent meta is the
        //              conservative default), so a group post with no
        //              visibility meta is correctly excluded.
        //
        // WHERE: (gx_pm.meta_value IS NULL OR vis_pm.meta_value = 'public_all')
        //   - non-group post                → gx_pm NULL → included.
        //   - group post, public_all        → vis_pm matches → included.
        //   - group post, members_only/etc. → both clauses false → dropped.
        //
        // This supersedes the old `$excludedGroupIds` NOT-IN exclusion —
        // the per-post visibility marker is the single source of truth for
        // global syndication now, so the membership-derived exclude list
        // is no longer consulted (the param is kept inert in the signature
        // for caller compatibility). Skipped entirely when `$onlyForGroupId`
        // is set — that INNER JOIN already constrains to one group and the
        // group-scoped read gate (Phase 2/3) is unchanged here.
        //
        // ⚠ ALSO skipped when $groupGateMode relaxes it. That is the profile
        // Blog tab, whose rule is "can the viewer see the group", not "did
        // the author syndicate this globally". Under the 'public_all' gate a
        // members_only group blog is dropped for EVERY viewer — the group's
        // own members and the author included — so the deny list below could
        // never see those rows to judge them. Mode null (the default, every
        // pre-existing caller) keeps this gate.
        //
        // ── May the gate be relaxed? ─────────────────────────────────
        //
        // Decided here, BEFORE the gate, because dropping the gate is only
        // safe once something real takes over. The mode is an explicit
        // string rather than a boolean for one reason: a boolean made
        // `[]` — "restricted from nothing" — enough to drop the gate, and
        // `[]` is also what a degraded lookup produces. The caller must now
        // NAME which rule it wants, and an unrecognised value relaxes
        // nothing.
        //
        //   GROUP_GATE_VIEWER_ACCESS — honoured ONLY with a usable deny
        //     list (non-null, within the cap). null means "no list
        //     supplied", indistinguishable from "my lookup failed", so the
        //     gate stays. This is the mode for reading SOMEONE ELSE's
        //     profile.
        //   GROUP_GATE_AUTHOR_SCOPED — the author reading their own rows.
        //     No deny list is required or consulted, because every row the
        //     query can return is already the viewer's own. This is the
        //     ONLY way to relax the gate without a list, and it has to be
        //     asked for by name.
        //
        // Degrading always lands on the pre-existing 'public_all' gate.
        // That withholds rows a member was entitled to see; it does not
        // expose anything that was private before. (It is not strictly
        // MORE restrictive in every respect — a public_all post inside a
        // restricted group is still admitted, exactly as it is on the main
        // feed today — but nothing new becomes visible.)
        $restrictedGroupIdsClean = null;
        if ($restrictedGroupIds !== null) {
            $restrictedGroupIdsClean = array_values(array_unique(array_map('intval', $restrictedGroupIds)));
        }
        $denyListUsable = $restrictedGroupIdsClean !== null
            && count($restrictedGroupIdsClean) <= self::RESTRICTED_GROUP_IDS_MAX;

        // AUTHOR_SCOPED must PROVE it is author-scoped.
        //
        // The mode is just a string, so on its own it would let any caller
        // drop the gate on a site-wide read with no deny list and no parity
        // clause — the widest possible hole, opened by one argument. The
        // claim is only honoured when the query really is confined to the
        // viewer's own rows: exactly one author id, that id is the viewer,
        // and no watched page brings other authors in. A mismatched, absent
        // or multi-author read relaxes nothing, so the repository verifies
        // the premise instead of trusting the label.
        $authorScopedProven = $groupGateMode === self::GROUP_GATE_AUTHOR_SCOPED
            && $viewerId > 0
            && $watchedPageIds === []
            && is_array($authorIds)
            && count($authorIds) === 1
            && (int) reset($authorIds) === $viewerId;

        $gateRelaxed = match (true) {
            $authorScopedProven                              => true,
            $groupGateMode === self::GROUP_GATE_VIEWER_ACCESS => $denyListUsable,
            // null, an unproven author scope, or anything unrecognised
            // relaxes nothing.
            default                                          => false,
        };

        // ⚠ Group-scoped path with a SUPPLIED-but-unusable deny list: there
        // is no gate standing behind it here (the global 'public_all' gate
        // never applies when $onlyForGroupId is set), so skipping the
        // predicate would serve the group's rows unfiltered. A caller that
        // bothered to pass a list is asserting the read needs one, so
        // refuse the read instead of quietly widening it.
        // The "My Groups" path has no public_all gate behind it either.
        if (($onlyForGroupId !== null || $onlyForGroupIdsClean !== null) && $restrictedGroupIds !== null && !$denyListUsable) {
            return [];
        }

        $authorAccJoin = '';

        // ⚠ ALSO skipped on the "My Groups" path ($onlyForGroupIds): like a
        // group's own feed it is a MEMBER read, and members see every post in
        // their groups, members_only included. The allow-list above already
        // confines it to the viewer's own groups.
        if ($onlyForGroupId === null && $onlyForGroupIdsClean === null && !$gateRelaxed) {
            // Per post: in no group, or EVERY visibility row is public_all
            // (strictest-wins). The same predicate public trending uses.
            $publicAll = \BCC\Core\Feed\GroupSyndicationGate::publicAllPredicate($wpdb->postmeta);
            $where[]   = $publicAll['where'];
            foreach ($publicAll['params'] as $param) {
                $params[] = $param;
            }

            // F-23 + Gate 12: the shared group-syndication rule. A post in
            // a group that is closed or secret NOW drops from every read
            // behind this gate (global / hot / tag), for everyone, unless it
            // was made public_all while the group was ALREADY non-open (a
            // deliberate syndication: "public_all wins"), and only while the
            // group is published (open or not). So the predicate is never
            // empty, whatever the set is. No record = made while open =
            // dropped. Members still see everything in the group's own feed
            // ($onlyForGroupId path, never here).
            //
            // FAIL CLOSED: the strict lookup returns null when it cannot
            // answer (query error, or over its cap); the predicate then
            // admits only posts recorded as made while non-open, in a
            // published group.
            $syndication = \BCC\Core\Feed\GroupSyndicationGate::sqlPredicate(
                $wpdb->postmeta,
                PeepSoGroupRepository::getNonOpenGroupIdsStrict()
            );
            $where[] = $syndication['where'];
            foreach ($syndication['params'] as $param) {
                $params[] = $param;
            }
        }

        // ENFORCED viewer-restricted group exclusion (every path).
        //
        // ⚠ This is the live counterpart to the INERT `$excludedGroupIds`
        // param. That one is a documented no-op: an exclusion list passed
        // there filters nothing, which would read as a working gate in any
        // happy-path test. Callers that must actually hide group content
        // pass `$restrictedGroupIds` and get a real WHERE predicate.
        //
        // NOT EXISTS, decided PER POST rather than per meta row. WP
        // convention is one `peepso_group_id` row per post but nothing
        // enforces it, and a join-plus-NOT-IN would be evaluated per ROW:
        // a post carrying {restricted, allowed} would have the allowed row
        // satisfy the predicate, and SELECT DISTINCT would then collapse the
        // duplicates back into one surviving item. The subquery asks the
        // question the gate actually means — "is this post in ANY restricted
        // group" — and needs no join, so nothing here can multiply rows.
        //
        //   - post in no group      → subquery matches nothing → kept
        //   - post in allowed group → no restricted match      → kept
        //   - post in a restricted group (even alongside an allowed one)
        //                           → match → NOT EXISTS false → DROPPED
        //
        // Bound as WHERE params, so this cannot shift the
        // joinParams → params → LIMIT ordering ActivityPageScopeTest pins.
        // Cast through (int) then (string): meta_value is varchar, so an id
        // arriving as a numeric string must bind identically either way.
        if ($denyListUsable && $restrictedGroupIdsClean !== []) {
            $rgPlaceholders = implode(',', array_fill(0, count($restrictedGroupIdsClean), '%s'));
            $where[]        = 'NOT EXISTS (SELECT 1 FROM ' . $wpdb->postmeta . ' rg_pm'
                            . ' WHERE rg_pm.post_id = p.ID'
                            . ' AND rg_pm.meta_key = \'peepso_group_id\''
                            . ' AND rg_pm.meta_value IN (' . $rgPlaceholders . '))';
            foreach ($restrictedGroupIdsClean as $gid) {
                $params[] = (string) $gid;
            }
        }

        // members_only PARITY, on the viewer-access path only.
        //
        // The deny list removes groups the viewer may not SEE. It says
        // nothing about a group they can see but do not BELONG to — an
        // OPEN group — and `members_only` has to mean members_only there
        // too. The group feed already works this way: for a non-member it
        // passes $groupVisibilityIn = ['public_group','public_all'], so a
        // members_only post never reaches a non-member. Without the same
        // rule here, relaxing the gate on a profile would publish every
        // members_only post from every open group the author writes in.
        //
        // One clause, three ways for a post to qualify, each a per-post
        // subquery so a duplicate meta row cannot multiply or rescue a row:
        //
        //   1. the post is in NO group                        → always fine
        //   2. the post's group is one the VIEWER BELONGS TO  → member sees
        //      every visibility, members_only included
        //   3. the post is public_group or public_all         → the two
        //      values that are not member-private
        //
        // (2) and (3) also need the post's groups to exist, below.
        //
        // Absent visibility meta deliberately fails (3): absent means
        // members_only, which is the same INNER-JOIN-not-LEFT-JOIN
        // invariant the group feed relies on.
        //
        // NOT applied for GROUP_GATE_AUTHOR_SCOPED — the author's own rows
        // are theirs to see whatever the visibility, and after they leave
        // the group.
        // Global path only, matching the docblock. On the group-scoped path
        // the caller already passes `$groupVisibilityIn` for a non-member,
        // so this clause would only duplicate it — and a predicate that
        // merely narrows is still a predicate the docblock did not promise.
        if ($gateRelaxed
            && $groupGateMode === self::GROUP_GATE_VIEWER_ACCESS
            && $onlyForGroupId === null
        ) {
            $memberGroupsClean = [];
            if ($viewerMemberGroupIds !== null) {
                $memberGroupsClean = array_values(array_unique(array_map('intval', $viewerMemberGroupIds)));
                // Bounded like the deny list. Over the cap the membership
                // clause is DROPPED, which costs a member sight of their
                // own groups' members_only posts — restrictive, not leaky.
                if (count($memberGroupsClean) > self::RESTRICTED_GROUP_IDS_MAX) {
                    $memberGroupsClean = [];
                }
            }

            $inNoGroup = 'NOT EXISTS (SELECT 1 FROM ' . $wpdb->postmeta . ' mg_abs'
                . ' WHERE mg_abs.post_id = p.ID'
                . ' AND mg_abs.meta_key = \'peepso_group_id\')';

            $alternatives = [];
            if ($memberGroupsClean !== []) {
                $mgPlaceholders = implode(',', array_fill(0, count($memberGroupsClean), '%s'));
                $alternatives[] = 'EXISTS (SELECT 1 FROM ' . $wpdb->postmeta . ' mg_pm'
                    . ' WHERE mg_pm.post_id = p.ID'
                    . ' AND mg_pm.meta_key = \'peepso_group_id\''
                    . ' AND mg_pm.meta_value IN (' . $mgPlaceholders . '))';
            }

            // PER-POST, not "any row qualifies". A post with duplicate
            // visibility rows {members_only, public_group} would satisfy a
            // bare EXISTS on the public values and be shown — the same
            // per-row mistake the deny list had. So the post must have a
            // public row AND no other row, a NULL one included
            // (GroupSyndicationGate::everyRowIn). WP writes one row per key,
            // but nothing enforces it, and this is a visibility gate.
            $nonMember      = \BCC\Core\Feed\GroupSyndicationGate::everyRowIn(
                $wpdb->postmeta,
                'p',
                'nmv_pm',
                \BCC\Core\Feed\GroupSyndicationGate::META_VISIBILITY,
                self::NON_MEMBER_VISIBILITY
            );
            $alternatives[] = $nonMember['where'];

            // A group that no longer EXISTS restricts like a closed one. The
            // deny list can only name groups that still have a posts row, so
            // it says nothing about a post tagged with one that was deleted.
            // The group's own rule already answers "no such group" there
            // (bcc-trust's GroupContextResolver), so the list agrees with it.
            //
            // Per post, as the deny list is: one missing group is enough. The
            // exception is a post its author shared with everyone, read as
            // everywhere else (EVERY visibility row is public_all), because
            // that sharing never depended on the group. A trashed or draft
            // group still has its row and is judged by the deny list.
            $sharedWithAll = \BCC\Core\Feed\GroupSyndicationGate::everyRowIn(
                $wpdb->postmeta,
                'p',
                'gdv_pm',
                \BCC\Core\Feed\GroupSyndicationGate::META_VISIBILITY,
                [\BCC\Core\Feed\GroupSyndicationGate::VISIBILITY_GLOBAL]
            );
            $groupExists = 'NOT EXISTS (SELECT 1 FROM ' . $wpdb->postmeta . ' gd_pm'
                . ' LEFT JOIN ' . $wpdb->posts . ' gd_g'
                . ' ON gd_g.ID = CAST(gd_pm.meta_value AS UNSIGNED)'
                . ' AND gd_g.post_type = \'peepso-group\''
                . ' WHERE gd_pm.post_id = p.ID'
                . ' AND gd_pm.meta_key = \'peepso_group_id\''
                . ' AND gd_g.ID IS NULL)';

            // Nested, not a clause of its own: a post in no group has no
            // missing group, so only group posts that qualified pay for it.
            $where[] = '(' . $inNoGroup
                . ' OR ((' . implode(' OR ', $alternatives) . ')'
                . ' AND (' . $groupExists . ' OR ' . $sharedWithAll['where'] . ')))';

            // Params in clause order: member ids, the non-member visibility
            // values twice (the positive EXISTS, then the negative), then
            // the shared-with-everyone value twice.
            foreach ($memberGroupsClean as $mgid) {
                $params[] = (string) $mgid;
            }
            foreach ([...$nonMember['params'], ...$sharedWithAll['params']] as $param) {
                $params[] = $param;
            }
        }

        // -- §F-02 per-post effective visibility (OPT-IN) ---------------
        //
        // A post is visible at the STRICTER of its own `act_access` and
        // its AUTHOR's `usr_profile_acc`. That is what makes a profile
        // setting retroactive: turning a profile to "friends" narrows the
        // posts already written under it, instead of leaving them public
        // while the profile page itself is gated.
        //
        // ⚠ OFF BY DEFAULT. Every pre-existing caller passes nothing and
        // gets byte-identical SQL - no join, no clause, no params. The
        // golden full-statement snapshots in the sibling test file are what
        // hold that claim.
        //
        // ⚠ THE FRIENDS TABLE IS NOT JOINED, DELIBERATELY. Level 30 is
        // friendship, which lives in `peepso_user_friends` - a table owned
        // by the OPTIONAL peepso-friends plugin. Joining it would make the
        // main feed query fail outright wherever that add-on is absent: a
        // privacy rule that can take down the product's most important
        // read. bcc-trust passes the ids instead, the same
        // coupling-avoidance pattern as `$excludedAuthorIds` and
        // `$restrictedGroupIds`.
        //
        // ⚠ `peepso_users` IS joined, and that is a different question:
        // it belongs to PeepSo CORE, the same plugin that owns
        // `peepso_activities`, which this whole query already requires. The
        // join adds no dependency that is not already load-bearing here.
        // LEFT, not INNER, so an author with no PeepSo row still appears -
        // their level then COALESCEs to 10, the column's schema default.
        if ($enforcePostVisibility) {
            // Built by the shared helper so the SINGLE-post reader
            // (getById) applies a byte-identical rule — see
            // f02PostVisibilityClause().
            $f02          = self::f02PostVisibilityClause($viewerId, $viewerFriendIds);
            $authorAccJoin = $f02['join'];
            $where[]       = $f02['where'];
            foreach ($f02['params'] as $f02Param) {
                $params[] = $f02Param;
            }
        }

        // Final argument order mirrors placeholder appearance in $sql:
        // JOIN params (gm_pm, then pg_pm) → WHERE params → LIMIT.
        $allParams = array_merge($joinParams, $params, [$limit]);

        // DISTINCT: row-multiplication guard. WP convention is one
        // postmeta row per (post_id, meta_key), but nothing enforces it —
        // a duplicate `peepso_group_id` row would multiply the gm_pm join
        // into identical rows, duplicating feed items within a page and
        // inflating the over-fetch-by-1 has_more. (The visibility gates are
        // per-post subqueries and multiply nothing.) Dedup cost is
        // negligible (≤ limit+1 rows post-filter).
        $sql = 'SELECT DISTINCT ' . self::COLUMNS . ', ' . self::pageClassSql() . ' AS bcc_page_class' . '
                  FROM ' . self::table() . ' a
                  INNER JOIN ' . $wpdb->posts . ' p ON p.ID = a.act_external_id
                  ' . $groupJoin . '
                  ' . $pageJoin . '
                  ' . $rankedJoin . '
                  ' . $authorAccJoin . '
                 WHERE ' . implode(' AND ', $where) . '
                 ORDER BY p.post_date_gmt DESC, a.act_id DESC
                 LIMIT %d';

        $prepared = $wpdb->prepare($sql, ...$allParams);

        // F-275: a caller that asked to be told reads the rows through the
        // trusted path, so a failed read throws instead of passing for "no
        // rows". Everyone else keeps the historical read below, unchanged.
        if ($throwOnReadFailure) {
            return self::trustedActivityRows($prepared, 'getActivities');
        }

        /** @phpstan-var list<ActivityRow>|null $rows */
        $rows = $wpdb->get_results($prepared);
        return $rows ?: [];
    }

    /**
     * F-275: the rows of `$sql`, or {@see ActivityReadFailedException} when
     * the read did not run. Shared by the two opt-in fail-loud reads.
     *
     * ⚠ `prepare()` can hand back an empty or null statement on a
     * placeholder mismatch. That counts as a failed read here (`query('')`
     * returns false), where the historical path read it as "no rows".
     *
     * @return list<ActivityRow>
     * @throws ActivityReadFailedException
     */
    private static function trustedActivityRows(?string $sql, string $method): array
    {
        $rows = self::trustedRows((string) $sql);
        if ($rows === null) {
            throw new ActivityReadFailedException(
                '[bcc-core] PeepSoActivityRepository::' . $method . '() read failed. An empty result here is NOT "no rows".'
            );
        }

        /** @phpstan-var list<ActivityRow> $rows */
        return $rows;
    }

    /**
     * Fetch a single activity row by act_id.
     *
     * @param list<int>|null $allowedModuleIds When non-null, the row is
     *   returned only if its `act_module_id` is in the allowlist — the
     *   PUBLIC permalink path ({@see \BCC\Core\Feed\ActivityFeedService::getActivityById()})
     *   passes {@see FeedItemNormalizer::publicFeedModuleIds()} so a
     *   DM / poll / group-notice / unknown-module activity can never be
     *   resolved by id and leaked through `/feed/{id}`. Enforced at the
     *   candidate query (SQL WHERE), not after retrieval. An empty list
     *   returns null. null (default) = no module filter — for internal
     *   callers (author resolution, comment-parent lookup, moderation,
     *   interaction gating) that must resolve any activity regardless of
     *   kind.
     * @param list<int>|null $viewerFriendIds See {@see f02PostVisibilityClause}. Only read when `$enforcePostVisibility` is true.
     * @param bool $enforcePostVisibility OPT-IN §F-02 per-post gate, matching {@see getActivities}. `false` (the default, and every pre-existing caller including {@see getAuthorId}) leaves this query byte-identical. ⚠ Enforcing here is what stops a permalink from serving a post the feed hides: the two readers share one predicate for exactly that reason.
     * @param bool $throwOnReadFailure F-275, OPT-IN, matching {@see getActivities}. `false` (the default, and every pre-existing caller) keeps the historical answer, where a failed read returns null exactly like "not found". When true, a read that did not run throws {@see ActivityReadFailedException}, so a permalink can answer "try again" rather than 404. A genuine miss is still null.
     * @param bool|null $topLevelOnly Exclude COMMENT activity rows
     *   (`act_comment_object_id > 0`), the same predicate
     *   {@see getActivities} applies. `null` (the default) resolves to
     *   **true whenever `$allowedModuleIds` is non-null** and false
     *   otherwise, because the module allowlist alone does NOT separate a
     *   comment from a post: PeepSo stores `act_module_id = 1` on both. ⚠
     *   Read the inline note at the predicate before changing this — a
     *   comment post carries no `peepso_group_id`, so letting a comment row
     *   resolve on a feed-shaped path makes it readable by link no matter
     *   which group it lives in. Pass `true`/`false` to decide explicitly.
     * @param bool $withGroupVisibility F-461, OPT-IN. Also return the
     *   post's group visibility AS COLUMNS OF THIS ROW, read by this same
     *   statement: `bcc_group_ids` (every `peepso_group_id` value,
     *   comma-separated, or NULL), `bcc_group_ids_len` (the byte length
     *   that list has when it is complete: every value's LENGTH plus one
     *   separator between each; NULL with no values), `bcc_post_visibility`
     *   (`_bcc_post_visibility`) and `bcc_privacy_at_post`
     *   ({@see \BCC\Core\Feed\GroupSyndicationGate::META_PRIVACY_AT_POST}).
     *   ⚠⚠ Read in the same statement as the row, through ProbesReads,
     *   never get_post_meta(): a read that cannot be trusted refuses the
     *   row.
     *   ⚠ Always read through {@see trustedRows()} (never `get_row()`): a
     *   wpdb bail before `flush()` leaves the PREVIOUS query's row in
     *   `last_result` with no `last_error`, and that would be someone else's
     *   row deciding visibility. A failed read throws when
     *   `$throwOnReadFailure`, and is null (refused) otherwise.
     * @phpstan-return ActivityRow|null
     * @throws ActivityReadFailedException only when `$throwOnReadFailure` is true
     */
    public static function getById(
        int $actId,
        ?array $allowedModuleIds = null,
        ?array $viewerFriendIds = null,
        bool $enforcePostVisibility = false,
        int $viewerId = 0,
        bool $throwOnReadFailure = false,
        ?bool $topLevelOnly = null,
        bool $withGroupVisibility = false
    ): ?object {
        global $wpdb;

        $filters = self::byIdFilters($allowedModuleIds, $viewerFriendIds, $enforcePostVisibility, $viewerId, $topLevelOnly);
        if ($filters === null) {
            return null;
        }

        // F-461: the group-visibility meta, as columns of the SAME statement.
        // Their placeholders sit in the SELECT list, before the WHERE, so
        // their values go first.
        //
        // Duplicate rows fold STRICTEST-WINS: the row that grants nothing
        // sorts first, so `bcc_post_visibility` is `public_all` only when
        // EVERY row is, and `bcc_privacy_at_post` is non-open only when
        // every row is (after TRIM of spaces, as GroupSyndicationGate::
        // madeWhileNonOpen() trims). Otherwise the first disagreeing row, by
        // meta_id, a NULL one included. Never a value no row holds. Values
        // compare byte for byte (CAST … AS BINARY), as PHP compares them.
        $groupColumns = '';
        $selectParams = [];
        if ($withGroupVisibility) {
            $groupColumns = ",
                (SELECT GROUP_CONCAT(gm.meta_value ORDER BY gm.meta_id SEPARATOR ',')
                   FROM {$wpdb->postmeta} gm
                  WHERE gm.post_id = p.ID AND gm.meta_key = %s) AS bcc_group_ids,
                (SELECT SUM(LENGTH(gl.meta_value) + 1) - 1
                   FROM {$wpdb->postmeta} gl
                  WHERE gl.post_id = p.ID AND gl.meta_key = %s) AS bcc_group_ids_len,
                (SELECT vm.meta_value
                   FROM {$wpdb->postmeta} vm
                  WHERE vm.post_id = p.ID AND vm.meta_key = %s
                  ORDER BY CASE WHEN CAST(vm.meta_value AS BINARY) = %s THEN 1 ELSE 0 END, vm.meta_id
                  LIMIT 1) AS bcc_post_visibility,
                (SELECT sm.meta_value
                   FROM {$wpdb->postmeta} sm
                  WHERE sm.post_id = p.ID AND sm.meta_key = %s
                  ORDER BY CASE WHEN CAST(TRIM(sm.meta_value) AS BINARY) IN (%s, %s) THEN 1 ELSE 0 END, sm.meta_id
                  LIMIT 1) AS bcc_privacy_at_post";
            $selectParams = [
                'peepso_group_id',
                'peepso_group_id',
                \BCC\Core\Feed\GroupSyndicationGate::META_VISIBILITY,
                \BCC\Core\Feed\GroupSyndicationGate::VISIBILITY_GLOBAL,
                \BCC\Core\Feed\GroupSyndicationGate::META_PRIVACY_AT_POST,
                \BCC\Core\Feed\GroupSyndicationGate::NON_OPEN_PRIVACY[0],
                \BCC\Core\Feed\GroupSyndicationGate::NON_OPEN_PRIVACY[1],
            ];
        }

        $prepared = $wpdb->prepare(
            'SELECT ' . self::COLUMNS . ', ' . self::pageClassSql() . ' AS bcc_page_class' . $groupColumns . '
               FROM ' . self::table() . ' a
               INNER JOIN ' . $wpdb->posts . ' p ON p.ID = a.act_external_id
               ' . $filters['join'] . '
              WHERE a.act_id = %d AND ' . $filters['where'] . '
              LIMIT 1',
            ...array_merge($selectParams, [$actId], $filters['params'])
        );

        // F-275: see getActivities(). Same statement, read so that a
        // failure throws; a genuine miss is still null.
        if ($throwOnReadFailure) {
            return self::trustedActivityRows($prepared, 'getById')[0] ?? null;
        }

        // F-461: the row decides visibility, so it must be THIS query's row.
        // A failed (or pre-flush) read is a refusal, never a stale row.
        if ($withGroupVisibility) {
            $rows = self::trustedRows((string) $prepared);

            /** @phpstan-var ActivityRow|null $row */
            $row = $rows === null ? null : ($rows[0] ?? null);
            return $row;
        }

        /** @phpstan-var ActivityRow|null $row */
        $row = $wpdb->get_row($prepared);
        return $row ?: null;
    }

    /**
     * The most activities one {@see getByIds()} call reads. A longer list is
     * refused (null), never cut.
     */
    public const BY_IDS_MAX = 100;

    /**
     * {@see getById()} for several activities, in ONE statement: the same
     * columns, the same filters ({@see byIdFilters()}), the same row.
     *
     * Keyed by act id. An id that is not a key is what null is for getById():
     * no such activity, or one these filters leave out. The ids are
     * de-duplicated, and one that is not positive names nothing.
     *
     * FAILS CLOSED: null when the read did not run, when a row could not be
     * matched to an id that was asked for, or for more than
     * {@see self::BY_IDS_MAX} ids. Never a partial map.
     *
     * @param list<int> $actIds
     * @param list<int>|null $allowedModuleIds as getById(): null = every module, [] = none
     * @param list<int>|null $viewerFriendIds as getById()
     * @param bool $enforcePostVisibility as getById()
     * @param int $viewerId as getById()
     * @param bool|null $topLevelOnly as getById(): null = no comments when a module list is given
     * @return array<int, object>|null act id => row; null = could not be read
     * @phpstan-return array<int, ActivityRow>|null
     */
    public static function getByIds(
        array $actIds,
        ?array $allowedModuleIds = null,
        ?array $viewerFriendIds = null,
        bool $enforcePostVisibility = false,
        int $viewerId = 0,
        ?bool $topLevelOnly = null
    ): ?array {
        $ids = array_values(array_unique(array_filter(
            array_map('intval', $actIds),
            static fn (int $id): bool => $id > 0
        )));
        if (count($ids) > self::BY_IDS_MAX) {
            return null;
        }
        $filters = self::byIdFilters($allowedModuleIds, $viewerFriendIds, $enforcePostVisibility, $viewerId, $topLevelOnly);
        if ($ids === [] || $filters === null) {
            return [];
        }

        global $wpdb;

        $rows = self::trustedRows((string) $wpdb->prepare(
            'SELECT ' . self::COLUMNS . ', ' . self::pageClassSql() . ' AS bcc_page_class
               FROM ' . self::table() . ' a
               INNER JOIN ' . $wpdb->posts . ' p ON p.ID = a.act_external_id
               ' . $filters['join'] . '
              WHERE a.act_id IN (' . implode(',', array_fill(0, count($ids), '%d')) . ') AND ' . $filters['where'] . '
              LIMIT %d',
            ...array_merge($ids, $filters['params'], [count($ids)])
        ));
        if ($rows === null) {
            return null;
        }

        $asked = array_flip($ids);
        $out   = [];
        foreach ($rows as $row) {
            $id = (int) ($row->act_id ?? 0);
            if (!isset($asked[$id])) {
                return null;
            }
            /** @phpstan-var ActivityRow $row */
            $out[$id] = $row;
        }

        return $out;
    }

    /**
     * Which activities a read BY ID may return, for one id or several: the
     * one home of these filters, so {@see getById()} and {@see getByIds()}
     * cannot come to answer differently about the same post.
     *
     * `params` are in placeholder order. The caller binds its own id test
     * BEFORE them, as it writes it before `where`.
     *
     * @param list<int>|null $allowedModuleIds
     * @param list<int>|null $viewerFriendIds
     * @return array{join: string, where: string, params: list<int>}|null null = an empty module list: nothing can match
     */
    private static function byIdFilters(
        ?array $allowedModuleIds,
        ?array $viewerFriendIds,
        bool $enforcePostVisibility,
        int $viewerId,
        ?bool $topLevelOnly
    ): ?array {
        $where  = ['(' . self::pageClassSql() . ") <> 'invalid'"];
        $params = [];

        if ($allowedModuleIds !== null) {
            if ($allowedModuleIds === []) {
                return null;
            }
            $placeholders = implode(',', array_fill(0, count($allowedModuleIds), '%d'));
            $where[]      = "a.act_module_id IN ({$placeholders})";
            foreach ($allowedModuleIds as $m) {
                $params[] = (int) $m;
            }
        }

        // ⚠⚠ TOP-LEVEL ONLY — the same predicate getActivities() carries,
        // and for the same reason. PeepSo writes an activities row for
        // EVERY comment with act_module_id = 1, the module a status post
        // uses, so the module allowlist above does NOT separate comments
        // from posts: a comment act id satisfies it. Those rows INNER JOIN
        // a published wp_post and resolve here as though they were
        // top-level posts.
        //
        // ⛔ A comment post carries NO `peepso_group_id` — PeepSo's own
        // groups add-on walks UP to the parent to find the group — so every
        // group-membership rule keyed on the resolved post reads "not
        // group-tagged" for a comment and lets it through. That is what
        // made comment act ids readable by link regardless of the group
        // they live in.
        //
        // Defaults to ON exactly when a module allowlist was passed, which
        // is the FEED-SHAPED contract: those callers (the permalink, the
        // interaction gate) are asking "is this a feed item", and a comment
        // is not one. Callers that pass no allowlist are the internal ones
        // the $allowedModuleIds docblock describes — author resolution,
        // comment-parent lookup, moderation — and they must still resolve a
        // comment act, so their behaviour is unchanged. Pass the flag
        // explicitly to override either way.
        if ($topLevelOnly ?? ($allowedModuleIds !== null)) {
            $where[] = '(a.act_comment_object_id = 0 OR a.act_comment_object_id IS NULL)';
        }

        $join = '';
        if ($enforcePostVisibility) {
            $f02     = self::f02PostVisibilityClause($viewerId, $viewerFriendIds);
            $join    = $f02['join'];
            $where[] = $f02['where'];
            foreach ($f02['params'] as $f02Param) {
                $params[] = $f02Param;
            }
        }

        return ['join' => $join, 'where' => implode(' AND ', $where), 'params' => $params];
    }

    /**
     * The REPOST ROOT of an activity: the post a repost ultimately points
     * at, or the activity itself when it is not a repost.
     *
     * ⭐ ONE HOP IS EXACT, and that is a property of PeepSo's writer rather
     * than an optimisation: `add_post` calls `get_repost_root()` BEFORE
     * storing (peepso/activity/classes/activity.php:153-155), so every
     * repost row already holds the ROOT in `act_repost_id` — never its
     * immediate parent. Reposting a repost of X therefore stores X, and
     * PeepSo's own recursive hierarchy query never has to be reimplemented
     * here.
     *
     * ⚠⚠ WHY ANY CALLER NEEDS THIS. A once-per-post rule, or anything
     * keyed on "which post is this a repost of", MUST key on the root. Keyed
     * on the id a client submitted, the rule is bypassed by submitting
     * someone else's repost of the same post — a different act_id for the
     * same underlying content.
     *
     * ⚠ FAILS CLOSED: 0 when the activity does not exist, is deleted, or
     * its backing wp_post is gone (`getById()` INNER JOINs wp_posts). 0 is
     * NOT "it is its own root" — callers must refuse rather than carry on,
     * or a vanished post becomes a writable target.
     *
     * @return int the root act_id, or 0 when it cannot be determined
     */
    public static function resolveRepostRoot(int $actId): int
    {
        if ($actId <= 0) {
            return 0;
        }

        $row = self::getById($actId);
        if ($row === null) {
            return 0;
        }

        $storedRoot = (int) ($row->act_repost_id ?? 0);

        return $storedRoot > 0 ? $storedRoot : (int) $row->act_id;
    }

    /**
     * The post author of the activity's backing wp_post — i.e. who
     * authored the content the act points at. Returns 0 when the act
     * is missing (deleted post / stale event). COLUMNS already exposes
     * `p.post_author AS act_user_id`, so this is a thin wrapper over
     * getById(). Shared by the Slice 3 vouch pipeline and
     * NotificationDispatcher's act→author resolution.
     */
    public static function getAuthorId(int $actId): int
    {
        $row = self::getById($actId);
        return $row ? (int) ($row->act_user_id ?? 0) : 0;
    }

    /**
     * Slim single-column lookup for callers that only need the
     * activity's `act_module_id` (no wp_posts JOIN). Used by the
     * v1.5 reactions endpoint to derive the post's grammar — the
     * full row is overkill when only one column matters.
     */
    /**
     * F-542 — a post's `post_status`, or null when the read cannot be trusted.
     *
     * Three answers, and the third is the point:
     *   a status string  the post exists and this is its status
     *   POST_GONE ('')   the read RAN and found no such post
     *   null             the read could not be vouched for
     *
     * ⚠ `get_row()` / `get_var()` cannot express the third: both answer null
     * for "no row" and for "the query failed", which is the conflation that
     * made the orphan invisible in the first place. This goes through
     * {@see ProbesReads::trustedRows()}.
     *
     * ⚠ Reads `wp_posts` DIRECTLY rather than via `get_post()`, deliberately:
     * `get_post()` consults the post cache and answers null for an unreadable
     * row, which is exactly the answer this method exists to distinguish.
     */
    public static function postStatusOrUnknown(int $postId): ?string
    {
        if ($postId <= 0) {
            // Not a post id at all. A real answer, not an unknown.
            return self::POST_GONE;
        }

        global $wpdb;

        // ⚠⚠ SELECTS `ID` TOO, AND CHECKS IT. Without the id this read cannot
        // detect wpdb's PRE-FLUSH BAIL: that returns a row count with no
        // `last_error`, so both of ProbesReads' checks pass while
        // `last_result` still holds the PREVIOUS query's rows. A
        // `SELECT post_status` alone would hand that stale status back as a
        // trusted answer. `ReadsMetaRows` defends the same way — rows that
        // name an object the query did not ask for are not ours.
        $rows = self::trustedRows((string) $wpdb->prepare(
            'SELECT ID, post_status FROM ' . $wpdb->posts . ' WHERE ID = %d LIMIT 1',
            $postId
        ));

        if ($rows === null) {
            return null;
        }

        if ($rows === []) {
            return self::POST_GONE;
        }

        if ((int) ($rows[0]->ID ?? 0) !== $postId) {
            // Rows from some other query. Untrusted, not "gone".
            return null;
        }

        return (string) ($rows[0]->post_status ?? '');
    }

    public static function getModuleIdByActId(int $actId): ?string
    {
        if ($actId <= 0) {
            return null;
        }
        global $wpdb;
        $module = $wpdb->get_var($wpdb->prepare(
            'SELECT act_module_id
               FROM ' . self::table() . '
              WHERE act_id = %d
              LIMIT 1',
            $actId
        ));
        return is_string($module) && $module !== '' ? $module : null;
    }

    /**
     * Network-percentile rollup for §O3.1 — where does this user rank
     * in raw activity count vs. all active users in the same window?
     *
     * Returns null when:
     *   - the user themselves has zero activity in the window
     *   - the active-user pool is too small (< MIN_PEER_POOL) to make
     *     percentile bucketing meaningful (avoids "Top 50%" against
     *     a 2-person sample)
     *
     * Three queries: my count, count of users strictly ahead, total
     * active. For V1 demo volume that's far cheaper than a windowed
     * single-query rank (and stays compatible with MySQL versions
     * without window-function support).
     *
     * `percentile_from_top` is an integer where 1 = best, 100 = worst.
     * The caller can format it however (e.g. "Top 5%", "Top 25%").
     *
     * @return array{my_count: int, total_active: int, percentile_from_top: int}|null
     */
    public static function getNetworkPercentile(int $userId, string $sinceMysql): ?array
    {
        if ($userId <= 0 || $sinceMysql === '') {
            return null;
        }

        global $wpdb;
        $table = self::table();

        $myCount = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$table} a
              INNER JOIN {$wpdb->posts} p ON p.ID = a.act_external_id
              WHERE p.post_author    = %d
                AND p.post_status    = 'publish'
                AND p.post_date_gmt >= %s" . self::nonContributingExclusion(),
            $userId,
            $sinceMysql
        ));

        if ($myCount === 0) {
            return null;
        }

        // Distinct active users in the window.
        $totalActive = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(DISTINCT p.post_author) FROM {$table} a
              INNER JOIN {$wpdb->posts} p ON p.ID = a.act_external_id
              WHERE p.post_status    = 'publish'
                AND p.post_date_gmt >= %s" . self::nonContributingExclusion(),
            $sinceMysql
        ));

        if ($totalActive < self::MIN_PEER_POOL) {
            return null;
        }

        // Users with strictly more activity than the viewer. Bounded
        // by the active-user pool above; the inner GROUP BY is what
        // makes this scale linearly with active users (not events).
        $usersAhead = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM (
                SELECT p.post_author AS uid, COUNT(*) AS cnt
                  FROM {$table} a
                  INNER JOIN {$wpdb->posts} p ON p.ID = a.act_external_id
                 WHERE p.post_status    = 'publish'
                   AND p.post_date_gmt >= %s" . self::nonContributingExclusion() . "
                 GROUP BY p.post_author
                HAVING cnt > %d
            ) AS ahead",
            $sinceMysql,
            $myCount
        ));

        // Position 1 = best. Percentile = position / total * 100,
        // rounded to int.
        $position = $usersAhead + 1;
        $pct = (int) max(1, min(100, (int) round(($position / $totalActive) * 100)));

        return [
            'my_count'             => $myCount,
            'total_active'         => $totalActive,
            'percentile_from_top'  => $pct,
        ];
    }

    /**
     * Floor for the §O3.1 percentile sample size — anything smaller
     * makes "Top X%" labels meaningless ("Top 50%" against a 2-user
     * pool is not a flex). Hidden when the floor isn't met.
     */
    private const MIN_PEER_POOL = 5;

    /**
     * F-345: the SQL fragment that keeps non-contributing modules (review
     * replies, page posts, posts on another member's profile) out of the
     * percentile above and the streak / contribution aggregates below. Built
     * from FeedItemNormalizer::NON_CONTRIBUTING_MODULE_IDS; the ids are cast to
     * int, so inlining them is safe (no user input reaches this string).
     *
     * A comment has module 1 whatever it is under, so one under a profile post is
     * left out by the kind of its parent. bcc-trust stores every reply on the post
     * itself, so there is no deeper level to look at.
     */
    private static function nonContributingExclusion(): string
    {
        $ids = array_map('intval', \BCC\Core\Feed\FeedItemNormalizer::NON_CONTRIBUTING_MODULE_IDS);
        if ($ids === []) {
            return '';
        }
        return ' AND a.act_module_id NOT IN (' . implode(',', $ids) . ')'
            . ' AND (a.act_comment_module_id IS NULL OR a.act_comment_module_id <> '
            . \BCC\Core\Feed\FeedItemNormalizer::PROFILE_POST_MODULE_ID . ')'
            . ' AND NOT ' . self::pageAffinitySql();
    }

    /**
     * Aggregate one user's activities into a sparse day-keyed map.
     * Used by the §4.4 shift-log endpoint to render the 52-week grid.
     *
     * Returns only days with at least one activity; the consuming
     * service is responsible for backfilling empty days.
     *
     * GROUP_CONCAT for kinds is bounded by MySQL's
     * group_concat_max_len default (1024 chars) — sufficient for ~50
     * distinct modules per day. Activity past that limit is dropped
     * from the kinds list (count remains accurate).
     *
     * @return array<string, array{count: int, kinds: list<string>}>
     *   keyed by 'YYYY-MM-DD' UTC
     */
    public static function aggregateByDay(int $userId, string $sinceMysql, int $maxDays = 400): array
    {
        if ($userId <= 0) {
            return [];
        }

        global $wpdb;

        $sql = $wpdb->prepare(
            'SELECT DATE(p.post_date_gmt) AS day,
                    COUNT(*) AS day_count,
                    GROUP_CONCAT(DISTINCT a.act_module_id) AS modules
               FROM ' . self::table() . ' a
               INNER JOIN ' . $wpdb->posts . ' p ON p.ID = a.act_external_id
              WHERE p.post_author    = %d
                AND p.post_status    = \'publish\'
                AND p.post_date_gmt >= %s' . self::nonContributingExclusion() . '
              GROUP BY DATE(p.post_date_gmt)
              ORDER BY day DESC
              LIMIT %d',
            $userId,
            $sinceMysql,
            $maxDays
        );

        /** @var list<object{day: string, day_count: numeric-string, modules: string|null}>|null $rows */
        $rows = $wpdb->get_results($sql);

        $map = [];
        foreach ($rows ?: [] as $row) {
            $kinds = [];
            if (is_string($row->modules) && $row->modules !== '') {
                $kinds = array_values(array_filter(
                    explode(',', $row->modules),
                    static fn(string $v): bool => $v !== ''
                ));
            }
            $map[$row->day] = [
                'count' => (int) $row->day_count,
                'kinds' => $kinds,
            ];
        }
        return $map;
    }

    /**
     * Total activity count per peepso module for a user since the
     * given timestamp. Drives the §4.4 `totals_by_kind` field.
     *
     * NOTE: this returns peepso_activities module names — reaction-
     * derived kinds (`vouch`, `stand_behind`) come from
     * peepso_reactions, NOT this query. A separate aggregator will
     * merge them in when the reaction service lands.
     *
     * @return array<string, int> module_id => count
     */
    public static function aggregateByModule(int $userId, string $sinceMysql): array
    {
        if ($userId <= 0) {
            return [];
        }

        global $wpdb;

        $sql = $wpdb->prepare(
            'SELECT a.act_module_id AS module, COUNT(*) AS module_count
               FROM ' . self::table() . ' a
               INNER JOIN ' . $wpdb->posts . ' p ON p.ID = a.act_external_id
              WHERE p.post_author    = %d
                AND p.post_status    = \'publish\'
                AND p.post_date_gmt >= %s' . self::nonContributingExclusion() . '
              GROUP BY a.act_module_id
              LIMIT 50',
            $userId,
            $sinceMysql
        );

        /** @var list<object{module: string, module_count: numeric-string}>|null $rows */
        $rows = $wpdb->get_results($sql);

        $map = [];
        foreach ($rows ?: [] as $row) {
            $map[$row->module] = (int) $row->module_count;
        }
        return $map;
    }

    /**
     * Lifetime count of blog activities (the numeric module id(s) the
     * 'blog' name resolves to, 204 today) authored by $userId. Joins
     * against wp_posts so deleted / unpublished blog posts don't inflate
     * the count — a published-only count matches what the /u/:handle/blog
     * tab actually shows.
     *
     * The module is bound as its numeric id, never as the string 'blog':
     * `act_module_id` is a SMALLINT, so MySQL casts a name to 0 and the
     * count would be of module-0 rows (the same defect getActivities()
     * fixed in F-392, via FeedItemNormalizer::moduleIdsFor()).
     *
     * Returns 0 for invalid userId or zero rows.
     */
    public static function countBlogsByAuthor(int $userId): int
    {
        if ($userId <= 0) {
            return 0;
        }

        return self::countPublishedPostsByAuthorInModules($userId, FeedItemNormalizer::moduleIdsFor(['blog']));
    }

    /**
     * Published-post activity count for one author in the given numeric
     * module ids. An empty id list is "no such module", never "no filter":
     * it returns 0 without running a query. Split out of countBlogsByAuthor()
     * so that guard can be tested (moduleIdsFor() is static and cannot be
     * made to return an empty list).
     *
     * @param list<int> $moduleIds numeric act_module_id values
     */
    public static function countPublishedPostsByAuthorInModules(int $userId, array $moduleIds): int
    {
        if ($userId <= 0 || $moduleIds === []) {
            return 0;
        }

        global $wpdb;

        $placeholders = implode(',', array_fill(0, count($moduleIds), '%d'));

        $sql = $wpdb->prepare(
            'SELECT COUNT(*)
               FROM ' . self::table() . ' a
               INNER JOIN ' . $wpdb->posts . ' p ON p.ID = a.act_external_id
              WHERE p.post_author     = %d
                AND a.act_module_id   IN (' . $placeholders . ')
                AND p.post_status     = \'publish\'',
            $userId,
            ...$moduleIds
        );

        return (int) $wpdb->get_var($sql);
    }
}
