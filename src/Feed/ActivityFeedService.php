<?php

namespace BCC\Core\Feed;

use BCC\Core\Contracts\ActivityReadFailedException;
use BCC\Core\PeepSo\PeepSoGraphService;
use BCC\Core\Repositories\PeepSoActivityRepository;
use BCC\Core\Repositories\PeepSoGroupRepository;
use BCC\Core\Repositories\UserMetaRepository;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Single read-side access point for the personalized feed (§F1, §N6).
 *
 * Phase 1 contract: chronological ordering only. Ranking (the F1 priority
 * chain that drives `for_you`) is layered on top in Phase 2 by composing
 * BccFeedRankingService with this service — this service stays "what
 * happened, in time order, scoped to who you care about."
 *
 * Scopes:
 *   for_you   — every non-system post (chronological in V1; ranked in V2).
 *   following — strict-time-ordered posts authored by users the viewer follows,
 *               and the own posts of the pages the viewer watches.
 *   signals   — signal post-kinds only, chronological.
 *
 * Hydration: the service does the N+1-avoidant work — batch the rows, batch
 * the author lookups, batch the reactions, batch the social-proof composer.
 * The normalizer is a pure transform over already-hydrated data.
 *
 * Body-shape resolution per kind is intentionally LEFT TO THE NORMALIZER's
 * caller path (this service) because each kind reads from a different
 * source-of-truth (bcc_trust_votes for reviews, bcc_watch_meta for batches,
 * bcc_onchain_signals for signals, etc.). Phase 1 ships with the body
 * dispatcher returning {} for non-status kinds; subsequent phases fill them
 * in kind-by-kind without touching this service's signature.
 *
 * @phpstan-import-type ActivityRow from PeepSoActivityRepository
 */
final class ActivityFeedService
{
    public const SCOPE_FOR_YOU   = 'for_you';
    public const SCOPE_FOLLOWING = 'following';
    public const SCOPE_SIGNALS   = 'signals';
    public const SCOPE_GROUP     = 'group';
    /** F-416: posts from the groups and Halls the viewer belongs to ("My Groups"). */
    public const SCOPE_GROUPS    = 'groups';

    /** @var list<string> */
    public const VALID_SCOPES = [self::SCOPE_FOR_YOU, self::SCOPE_FOLLOWING, self::SCOPE_SIGNALS, self::SCOPE_GROUPS];

    /**
     * The most groups the "My Groups" scope reads: the viewer's most recently
     * joined. {@see PeepSoGroupRepository::getActiveMemberGroupIdsOrFail()}
     * ranks at most 200, so a member of more sees the newest 200 rooms, which
     * narrows and never leaks.
     */
    public const MEMBER_GROUPS_CAP = 200;

    /**
     * Author-whitelist cap for the `following` scope. getFollowing() defaults
     * to 200; a viewer following more than that silently lost every post from
     * their older follows. This caps far above any realistic follow count so
     * the following feed is effectively complete, while still bounding the
     * downstream `WHERE act_user_id IN (...)`. [audit M-B1]
     */
    private const FOLLOWING_AUTHOR_CAP = 5000;

    /**
     * How many watched pages one `following` read takes. Public, so that a
     * caller can tell whether this bcc-core reads watched pages at all.
     */
    public const WATCHED_PAGES_MAX = 5000;

    /** Rounds of decoding {@see comparableText()} takes; text typed by people settles in three or four. */
    private const COMPARE_ROUNDS = 5;

    /** The two user-meta values an author's public name depends on. */
    private const HANDLE_META           = 'bcc_handle';
    private const REAL_NAME_HIDDEN_META = 'bcc_privacy_real_name_hidden';

    /**
     * Author batches this request whose name inputs could not be read, so
     * every name in them was masked. Read by a caller that caches a feed
     * for everyone ({@see authorReadFailures()}).
     */
    private static int $authorReadFailures = 0;

    private PeepSoGraphService $graph;

    /**
     * F-275: see the constructor. Initialised here as well, so an
     * instance made without the constructor (reflection in tests) reads
     * the historical behaviour rather than failing on an unset property.
     */
    private bool $throwOnReadFailure = false;

    private ?PageActivityProjector $pageProjector = null;

    /**
     * @param bool $throwOnReadFailure F-275, OPT-IN. When true, every
     *   activity read this instance makes (the three list reads and the
     *   permalink read) throws {@see \BCC\Core\Contracts\ActivityReadFailedException}
     *   when the read did not run, instead of answering an empty page or
     *   null. That is what lets a feed say "try again" rather than
     *   "nothing here". `false` (the default) keeps every method
     *   byte-identical.
     *
     *   ⚠ A CONSTRUCTOR FLAG, NOT A PER-METHOD PARAMETER, ON PURPOSE. The
     *   read methods take up to thirteen parameters, and their callers
     *   pass the tail by name. A new named argument would be a fatal
     *   "unknown named parameter" on any bcc-core that predates it, and
     *   positional padding there is the silent-slip hazard the
     *   `$enforcePostVisibility` notes describe. An extra POSITIONAL
     *   constructor argument is simply ignored by an older bcc-core, so a
     *   bcc-trust that passes it cannot fatal whichever plugin deploys
     *   first.
     *
     * Legacy personal hydration retains its existing fallbacks. The optional
     * page projector is evaluated before personal identity lookups: missing
     * or unavailable page parts omit that row without a personal fallback.
     */
    public function __construct(PeepSoGraphService $graph, bool $throwOnReadFailure = false, ?PageActivityProjector $pageProjector = null)
    {
        $this->graph              = $graph;
        $this->throwOnReadFailure = $throwOnReadFailure;
        $this->pageProjector      = $pageProjector;
    }

    /**
     * @param int $viewerId 0 for anonymous viewers (only valid on hot-feed contexts; per contract /feed requires auth).
     * @param list<int>|null $excludedAuthorIds Optional shadow-limit list (per §O4.1). Caller (bcc-trust's FeedRankingService) precomputes this; bcc-core does not know about reputation tiers.
     * @param list<int>|null $excludedActIds Optional moderation-hide list (per §K1 Phase C). Same coupling-avoidance pattern: caller decides which act_ids to drop, bcc-core just applies the filter.
     * @param int|null $onlyForGroupId Optional group-scope filter — when non-null and positive, restricts the candidate set to activities whose backing wp_post carries `peepso_group_id` post-meta matching this group. Used by /bcc/v1/groups/{id}/feed; bcc-trust enforces the privacy gate before invoking. The scope param is overridden internally to SCOPE_GROUP semantics (no follower / module filtering — every activity inside the group is in scope).
     * @param list<int>|null $excludedGroupIds INERT: forwarded to `PeepSoActivityRepository::getActivities()`, whose `$excludedGroupIds` is unused in the query (see its @param), so a list passed here filters NOTHING. Group posts on this non-group read are decided there by two gates: a group-tagged post is included only with `_bcc_post_visibility = 'public_all'`, and the F-23 syndication gate (`GroupSyndicationGate`, on the STRICT non-open set; unknown → only posts made while their group was non-open) drops one made while its group was open once the group closes. Kept in the signature for caller compatibility; bcc-trust no longer passes it.
     * @param list<string>|null $groupVisibilityIn Optional per-post visibility allow-list for the GROUP-SCOPED path (`$onlyForGroupId` set). null = no visibility filter (member read → every post incl members_only). Non-null = restrict to posts whose `_bcc_post_visibility` post-meta is one of these values (bcc-trust passes ['public_group','public_all'] for a non-member teaser). Enforced as an INNER JOIN downstream so posts with absent visibility meta are EXCLUDED for non-members — the security invariant. Only applies on the `$onlyForGroupId` path; ignored for the global feed (which has its own per-post visibility gate keyed on 'public_all').
     * @param ?string $hashtag Optional hashtag filter (tag text WITHOUT the leading '#'). When a non-empty string, narrows the candidate set to posts whose body carries the '#tag' token (forwarded verbatim to PeepSoActivityRepository::getActivities, which applies the LIKE predicate). Pure narrowing — composes with every exclusion / visibility gate above; it can never surface a post those gates would otherwise drop. Used by the §F3 tag feed (`GET /bcc/v1/feed/tag`).
     * @param ?string $hallFeed Ranked-Hall channel selector (Rank Phase 7, §21.3) — forwarded verbatim to PeepSoActivityRepository::getActivities and only meaningful on the group-scoped path (`$onlyForGroupId` set). 'ranked' = ranked-channel posts only; 'main' = exclude ranked-channel posts; null = no channel filter (legacy callers). Posting into the ranked channel is gated in bcc-trust; reading it is open to everyone.
     * @param list<int>|null $viewerFriendIds §F-02: the authors the VIEWER is a friend of, for the level-30 branch. Only read when `$enforcePostVisibility` is true. ⚠ bcc-core does NOT discover this itself — friendship lives in `peepso_user_friends`, owned by the OPTIONAL peepso-friends plugin, and joining it would make the main feed depend on an add-on that may not be installed. The caller computes it and passes it. ⚠ null/[] means "a friend of nobody", which DENIES level 30 (except the viewer's own posts) rather than ignoring the branch — correct for an anonymous reader, and currently the only possible value in BCC, where peepso-friends is not installed.
     * @param bool $enforcePostVisibility §F-02 per-post gate, OPT-IN. ⚠⚠ `false` is the default AND what every pre-existing caller gets, so this method stays BYTE-IDENTICAL for them — the switch is the caller's to throw, which is also how an admin read is expressed (pass false). When true, a post is visible only at the STRICTER of its own `act_access` and its AUTHOR's `peepso_users.usr_profile_acc`, so setting a profile to "friends" or "only me" retroactively narrows posts already written under it. ⚠ Forwarded to the repository BY NAME: `getActivities()` takes nineteen parameters and these sit at 17-19, so positional padding would mean several bare nulls per call site, and a positional slip there is silent.
     * @param list<int>|null $onlyForGroupIds F-416, read ONLY on {@see self::SCOPE_GROUPS}: the groups the viewer is an active member of, as the caller already resolved them. null = read them here ({@see resolveViewerMemberGroupIds()}). `[]` = a member of nothing → an empty page, no query. Forwarded to {@see PeepSoActivityRepository::getActivities()}, which reads the posts of those groups as a MEMBER (members_only included, no public_all gate). Ignored on every other scope and alongside `$onlyForGroupId`.
     * @param list<int>|null $softExcludedAuthorIds Authors dropped except inside `$softExclusionExemptGroupIds` (the shadow-limit channel for "My Groups"; see the repository). Hard exclusions stay in `$excludedAuthorIds`.
     * @param list<int>|null $softExclusionExemptGroupIds Groups whose posts are exempt from `$softExcludedAuthorIds`.
     * @param list<int>|null $onlyModuleIds Module ALLOWLIST, for a feed of one kind (the Articles list passes the blog module). null (the default, and every pre-existing caller) = unchanged. `[]` = no rows, no query. It can only NARROW: it is intersected with the scope's own module filter, and the repository cuts every list down to the public feed's modules. Applied in the WHERE, so pages stay full and the cursor stays honest. bcc-core decides nothing about which kinds a surface shows. ⚠ Appended LAST: a caller must probe for it before passing it by name, because an older bcc-core would fatal on an unknown named parameter.
     * @param list<int>|null $watchedPageIds The pages the viewer watches, newest watch first; read ONLY on {@see self::SCOPE_FOLLOWING}, for a signed-in viewer. Their announcements and the posts written for them join the posts of the people the viewer follows. null/[] (the default) = people only. At most {@see self::WATCHED_PAGES_MAX} are read. ⚠ The caller passes only pages the viewer may open: bcc-core does not check it. ⚠ Appended LAST, like `$onlyModuleIds`: probe for {@see self::WATCHED_PAGES_MAX} before passing it by name.
     * @return array{items: list<array<string, mixed>>, pagination: array{next_cursor: ?string, has_more: bool}}
     * @throws ActivityReadFailedException only when built with `$throwOnReadFailure`
     */
    public function getFeed(int $viewerId, string $scope, ?string $cursor = null, int $limit = 20, ?array $excludedAuthorIds = null, ?array $excludedActIds = null, ?int $onlyForGroupId = null, ?array $excludedGroupIds = null, ?array $groupVisibilityIn = null, ?string $hashtag = null, ?string $hallFeed = null, ?array $viewerFriendIds = null, bool $enforcePostVisibility = false, ?array $onlyForGroupIds = null, ?array $softExcludedAuthorIds = null, ?array $softExclusionExemptGroupIds = null, ?array $onlyModuleIds = null, ?array $watchedPageIds = null): array
    {
        if (!in_array($scope, self::VALID_SCOPES, true)) {
            $scope = self::SCOPE_FOR_YOU;
        }
        $limit = max(1, min(50, $limit));

        // F-416 "My Groups": a member read across the viewer's own groups.
        // The caller may pass the list it already resolved (bcc-trust does,
        // because it also needs it to decide which rooms lift the shadow-
        // limit); otherwise it is read here. The list only applies to this
        // scope, and never alongside a single-group read. `[]` (a member of
        // nothing) needs no guard here: the repository answers it with no
        // rows and no query, so the page is empty with has_more false.
        if ($scope === self::SCOPE_GROUPS && !($onlyForGroupId !== null && $onlyForGroupId > 0)) {
            $onlyForGroupIds ??= $this->resolveViewerMemberGroupIds($viewerId);
        } else {
            $onlyForGroupIds = null;
        }

        [$cursorTime, $cursorActId] = self::decodeCursor($cursor);

        // Group-scoped feed: skip follower / module narrowing — every
        // activity inside the group is in scope (chronological ordering).
        // Author exclusions (§O4.1 caution / §K1 mutual block) and
        // act_id exclusions (§K1 Phase C moderation hide) still apply.
        if ($onlyForGroupId !== null && $onlyForGroupId > 0) {
            $authorIds = null;
            $moduleIds = null;
        } else {
            $authorIds = $this->resolveAuthorFilter($viewerId, $scope);
            $moduleIds = self::resolveModuleFilter($scope);
        }
        $moduleIds = self::narrowModules($moduleIds, $onlyModuleIds);

        // Over-fetch by 1 to detect has_more without a separate count query.
        $rows = PeepSoActivityRepository::getActivities(
            $authorIds,
            $moduleIds,
            $cursorTime,
            $cursorActId,
            $limit + 1,
            $excludedAuthorIds,
            $excludedActIds,
            $onlyForGroupId,
            $excludedGroupIds,
            $groupVisibilityIn,
            $hashtag,
            $hallFeed,
            viewerId: $viewerId,
            viewerFriendIds: $viewerFriendIds,
            enforcePostVisibility: $enforcePostVisibility,
            throwOnReadFailure: $this->throwOnReadFailure,
            onlyForGroupIds: $onlyForGroupIds,
            softExcludedAuthorIds: $softExcludedAuthorIds,
            softExclusionExemptGroupIds: $softExclusionExemptGroupIds,
            orWatchedPageIds: $scope === self::SCOPE_FOLLOWING && $viewerId > 0 && $watchedPageIds !== null
                ? array_slice($watchedPageIds, 0, self::WATCHED_PAGES_MAX)
                : null
        );

        $hasMore = count($rows) > $limit;
        if ($hasMore) {
            $rows = array_slice($rows, 0, $limit);
        }

        $items = $this->hydrateRows($rows, $viewerId);

        $nextCursor = null;
        if ($hasMore && $rows !== []) {
            $last        = $rows[count($rows) - 1];
            $nextCursor  = self::encodeCursor((string) $last->act_time, (int) $last->act_id);
        }

        return [
            'items'      => $items,
            'pagination' => [
                'next_cursor' => $nextCursor,
                'has_more'    => $hasMore,
            ],
        ];
    }

    /**
     * The groups the "My Groups" scope reads for a caller that did not pass
     * them. A read that did not run throws when this service was built with
     * `$throwOnReadFailure` (so the feed answers "try again"), and otherwise
     * reads as a member of nothing — the historical empty answer.
     *
     * @return list<int>
     * @throws ActivityReadFailedException only when `$throwOnReadFailure` is true
     */
    private function resolveViewerMemberGroupIds(int $viewerId): array
    {
        $ids = PeepSoGroupRepository::getActiveMemberGroupIdsOrFail($viewerId, self::MEMBER_GROUPS_CAP);
        if ($ids === null) {
            if ($this->throwOnReadFailure) {
                throw new ActivityReadFailedException(
                    '[bcc-core] ActivityFeedService: the "My Groups" membership read failed. An empty result here is NOT "a member of nothing".'
                );
            }
            return [];
        }
        return $ids;
    }

    /**
     * Per-author wall — the stream of activities authored by a single user.
     *
     * Backs the §3.1 "Activity" tab on /u/:handle. Same cursor-paginated
     * shape and same hydration as `getFeed()`, but filtered to one author
     * and unscoped (every module the user posted into shows up).
     *
     * Module filter DEFAULTS to null — a user's wall surfaces every kind
     * they have authored (status, review, blog, watch_batch, page_claim,
     * signal, …) unless the caller narrows it with `$moduleIds`.
     *
     * ⚠ Prefer `$moduleIds` over the `excludedActIds` channel for dropping
     * a whole KIND. Excluding by act id means first listing every act of
     * that kind the author ever wrote — an unbounded read — and then
     * removing rows the query already paid to find, which also SHORTENS
     * the page and makes `has_more`/`next_cursor` describe a page the
     * caller did not get. The module allowlist is applied in the WHERE,
     * so pages stay full and the cursor stays honest.
     *
     * `$viewerId` is the request viewer (0 = anonymous), used for author
     * hydration (follow-graph badges, etc.) — not the wall owner. Pass
     * the wall owner's id as `$authorId`.
     *
     * @param list<int>|null $excludedAuthorIds Same §O4.1 shadow-limit channel as `getFeed()`. On a single-author wall, passing the caution-tier list here makes the wall empty when the wall owner is on it — bcc-trust decides whether to apply that policy.
     * @param list<int>|null $excludedActIds    §K1 Phase C per-row moderation hide list.
     * @param list<int>|null $excludedGroupIds  INERT, as on `getFeed()`: unused by `getActivities()`, so it filters nothing. The wall is the same data stream as `getFeed()` and has the same two gates for group posts: `_bcc_post_visibility = 'public_all'` and the F-23 syndication gate on the STRICT non-open set. Kept in the signature for caller compatibility; bcc-trust no longer passes it.
     * @param list<int>|null $viewerFriendIds §F-02: the authors the VIEWER is a friend of, for the level-30 branch. Only read when `$enforcePostVisibility` is true. ⚠ bcc-core does NOT discover this itself — friendship lives in `peepso_user_friends`, owned by the OPTIONAL peepso-friends plugin, and joining it would make the main feed depend on an add-on that may not be installed. The caller computes it and passes it. ⚠ null/[] means "a friend of nobody", which DENIES level 30 (except the viewer's own posts) rather than ignoring the branch — correct for an anonymous reader, and currently the only possible value in BCC, where peepso-friends is not installed.
     * @param bool $enforcePostVisibility §F-02 per-post gate, OPT-IN. ⚠⚠ `false` is the default AND what every pre-existing caller gets, so this method stays BYTE-IDENTICAL for them — the switch is the caller's to throw, which is also how an admin read is expressed (pass false). When true, a post is visible only at the STRICTER of its own `act_access` and its AUTHOR's `peepso_users.usr_profile_acc`, so setting a profile to "friends" or "only me" retroactively narrows posts already written under it. ⚠ Forwarded to the repository BY NAME: `getActivities()` takes nineteen parameters and these sit at 17-19, so positional padding would mean several bare nulls per call site, and a positional slip there is silent.
     * @param list<int>|null $moduleIds Caller-supplied module ALLOWLIST, forwarded to {@see PeepSoActivityRepository::getActivities()}. `null` (the default, and every pre-existing caller) leaves the query BYTE-IDENTICAL: the repository then applies its own `FeedItemNormalizer::publicFeedModuleIds()` gate. A non-empty list narrows the wall to those modules, and `[]` returns no rows. ⚠ The list can only NARROW, never widen: the repository intersects every explicit list with `publicFeedModuleIds()` (`FeedItemNormalizer::withinPublicFeedModules()`), so a module outside the public feed (6 DMs, 8 group-join stream, 30 polls, any unknown module) is dropped rather than queried, and a list with nothing left returns no rows — never the default "every public module". ⚠ Beyond that ceiling this carries NO policy — it is a channel. bcc-trust decides which kinds a wall may show (its profile-section switches are a bcc-trust concept, and a module→section map in core would be policy in the wrong layer). ⚠ Narrowing here filters CANDIDATES, not a fetched page, which is what keeps pages full and the cursor honest. ⚠ Appended LAST deliberately: the parameters before it are passed positionally by existing callers.
     * @return array{items: list<array<string, mixed>>, pagination: array{next_cursor: ?string, has_more: bool}}
     */
    public function getActivityForAuthor(
        int $authorId,
        int $viewerId,
        ?string $cursor = null,
        int $limit = 20,
        ?array $excludedAuthorIds = null,
        ?array $excludedActIds = null,
        ?array $excludedGroupIds = null,
        ?array $viewerFriendIds = null,
        bool $enforcePostVisibility = false,
        ?array $moduleIds = null
    ): array {
        if ($authorId <= 0) {
            return ['items' => [], 'pagination' => ['next_cursor' => null, 'has_more' => false]];
        }
        // The caller's list can only NARROW the public feed, never widen it,
        // so a caller passing [6] cannot put direct messages on a wall. The
        // ceiling is the REPOSITORY's
        // (FeedItemNormalizer::withinPublicFeedModules() inside
        // getActivities()), so it holds for every caller, not only this
        // one. It is deliberately not repeated here: a second copy would be
        // an equivalent mutant, for the same reason as the empty-list guard
        // below.
        //
        // An empty `$moduleIds` ("every kind this wall could show is
        // switched off", or nothing the caller asked for is public) is a
        // real answer, not a missing filter. It must stay `[]` and never
        // fall back to `null`, which means "every public module". It is
        // deliberately NOT guarded here: the repository already
        // short-circuits `$moduleIds === []` before it can build an invalid
        // `IN ()`. A second guard here would be an equivalent mutant —
        // deleting it would change no answer, so no test could hold it in
        // place. ActivityWallModuleFilterTest pins the resulting behaviour
        // at THIS boundary, which is the contract callers rely on.

        $limit = max(1, min(50, $limit));
        [$cursorTime, $cursorActId] = self::decodeCursor($cursor);

        // Over-fetch by 1 to detect has_more without a separate count.
        $rows = PeepSoActivityRepository::getActivities(
            [$authorId],
            // Numeric ids, which the repository binds as integers (F-392).
            $moduleIds,
            $cursorTime,
            $cursorActId,
            $limit + 1,
            $excludedAuthorIds,
            $excludedActIds,
            null,
            $excludedGroupIds,
            null,
            null,
            null,
            null,
            viewerId: $viewerId,
            viewerFriendIds: $viewerFriendIds,
            enforcePostVisibility: $enforcePostVisibility,
            throwOnReadFailure: $this->throwOnReadFailure
        );

        $hasMore = count($rows) > $limit;
        if ($hasMore) {
            $rows = array_slice($rows, 0, $limit);
        }

        $items = $this->hydrateRows($rows, $viewerId);

        $nextCursor = null;
        if ($hasMore && $rows !== []) {
            $last       = $rows[count($rows) - 1];
            $nextCursor = self::encodeCursor((string) $last->act_time, (int) $last->act_id);
        }

        return [
            'items'      => $items,
            'pagination' => [
                'next_cursor' => $nextCursor,
                'has_more'    => $hasMore,
            ],
        ];
    }

    /**
     * Per-page stream — the activities written for a single page, by whoever
     * wrote them.
     *
     * Backs `GET /bcc/v1/pages/{id}/feed`. Same cursor-paginated shape and
     * same hydration as `getActivityForAuthor()`, filtered on the page marker
     * instead of the author. Unscoped by author on purpose: a post stays on
     * its page after its author stops being the page's operator.
     *
     * `$viewerId` is the request viewer (0 = anonymous), used for author
     * hydration only.
     *
     * @param list<int>|null $excludedAuthorIds Same §O4.1 shadow-limit channel as `getFeed()`.
     * @param list<int>|null $excludedActIds    §K1 Phase C per-row moderation hide list.
     * @param list<int>|null $viewerFriendIds §F-02: the authors the VIEWER is a friend of, for the level-30 branch. Only read when `$enforcePostVisibility` is true. ⚠ bcc-core does NOT discover this itself — friendship lives in `peepso_user_friends`, owned by the OPTIONAL peepso-friends plugin, and joining it would make the main feed depend on an add-on that may not be installed. The caller computes it and passes it. ⚠ null/[] means "a friend of nobody", which DENIES level 30 (except the viewer's own posts) rather than ignoring the branch — correct for an anonymous reader, and currently the only possible value in BCC, where peepso-friends is not installed.
     * @param bool $enforcePostVisibility §F-02 per-post gate, OPT-IN. ⚠⚠ `false` is the default AND what every pre-existing caller gets, so this method stays BYTE-IDENTICAL for them — the switch is the caller's to throw, which is also how an admin read is expressed (pass false). When true, a post is visible only at the STRICTER of its own `act_access` and its AUTHOR's `peepso_users.usr_profile_acc`, so setting a profile to "friends" or "only me" retroactively narrows posts already written under it. ⚠ Forwarded to the repository BY NAME: `getActivities()` takes nineteen parameters and these sit at 17-19, so positional padding would mean several bare nulls per call site, and a positional slip there is silent.
     * @return array{items: list<array<string, mixed>>, pagination: array{next_cursor: ?string, has_more: bool}}
     */
    public function getActivityForPage(
        int $pageId,
        int $viewerId,
        ?string $cursor = null,
        int $limit = 20,
        ?array $excludedAuthorIds = null,
        ?array $excludedActIds = null,
        ?array $viewerFriendIds = null,
        bool $enforcePostVisibility = false
    ): array {
        if ($pageId <= 0) {
            return ['items' => [], 'pagination' => ['next_cursor' => null, 'has_more' => false]];
        }

        $limit = max(1, min(50, $limit));
        [$cursorTime, $cursorActId] = self::decodeCursor($cursor);

        // Over-fetch by 1 to detect has_more without a separate count.
        $rows = PeepSoActivityRepository::getActivities(
            null,
            null,
            $cursorTime,
            $cursorActId,
            $limit + 1,
            $excludedAuthorIds,
            $excludedActIds,
            null,
            null,
            null,
            null,
            null,
            $pageId,
            null,
            null,
            null,
            viewerId: $viewerId,
            viewerFriendIds: $viewerFriendIds,
            enforcePostVisibility: $enforcePostVisibility,
            throwOnReadFailure: $this->throwOnReadFailure
        );

        $hasMore = count($rows) > $limit;
        if ($hasMore) {
            $rows = array_slice($rows, 0, $limit);
        }

        $items = $this->hydrateRows($rows, $viewerId);

        $nextCursor = null;
        if ($hasMore && $rows !== []) {
            $last       = $rows[count($rows) - 1];
            $nextCursor = self::encodeCursor((string) $last->act_time, (int) $last->act_id);
        }

        return [
            'items'      => $items,
            'pagination' => [
                'next_cursor' => $nextCursor,
                'has_more'    => $hasMore,
            ],
        ];
    }

    /**
     * Single-activity read for the post-detail permalink
     * (`GET /bcc/v1/feed/{id}`). Same per-row hydration `getFeed()`
     * uses (`hydrateRows`), so the returned item is byte-identical to
     * what the same activity would render as inside a list feed.
     *
     * Visibility mirrors `getActivities()`'s global-feed gate (publish
     * status + non-group-post-or-public_all) — a permalink must never
     * surface something the list feed itself would have excluded.
     *
     * ⚠ Member-aware visibility for closed/secret group posts is still
     * not resolved HERE — group membership lives in bcc-trust, which
     * owns the group surfaces — but it is no longer simply "out of
     * scope": a caller that CAN resolve membership may now take that
     * decision for itself by passing `$deferGroupVisibilityToCaller`.
     * See that parameter; the default keeps this method's historical
     * behaviour exactly.
     *
     * `$excludedAuthorIds`/`$excludedActIds` mirror the same opaque
     * exclusion channels `getFeed()` accepts (§O4.1 shadow-limit / §K1
     * block invisibility / §K1 Phase C moderation hide) — bcc-trust's
     * FeedRankingService computes these the same way it does for the
     * list feed and passes them through, so a moderation-hidden or
     * blocked-author post can't be reached by going directly to its
     * permalink even though the SQL `NOT IN` narrowing getFeed() uses
     * doesn't apply to a single-row-by-id lookup.
     *
     * @param list<int>|null $excludedAuthorIds
     * @param list<int>|null $excludedActIds
     * @param list<int>|null $viewerFriendIds §F-02: the authors the VIEWER is a friend of, for the level-30 branch. Only read when `$enforcePostVisibility` is true. ⚠ bcc-core does NOT discover this itself — friendship lives in `peepso_user_friends`, owned by the OPTIONAL peepso-friends plugin, and joining it would make the main feed depend on an add-on that may not be installed. The caller computes it and passes it. ⚠ null/[] means "a friend of nobody", which DENIES level 30 (except the viewer's own posts) rather than ignoring the branch — correct for an anonymous reader, and currently the only possible value in BCC, where peepso-friends is not installed.
     * @param bool $enforcePostVisibility §F-02 per-post gate, OPT-IN. ⚠⚠ `false` is the default AND what every pre-existing caller gets, so this method stays BYTE-IDENTICAL for them — the switch is the caller's to throw, which is also how an admin read is expressed (pass false). When true, a post is visible only at the STRICTER of its own `act_access` and its AUTHOR's `peepso_users.usr_profile_acc`, so setting a profile to "friends" or "only me" retroactively narrows posts already written under it. ⚠ Forwarded to the repository BY NAME: `getActivities()` takes nineteen parameters and these sit at 17-19, so positional padding would mean several bare nulls per call site, and a positional slip there is silent.
     * @param bool $deferGroupVisibilityToCaller Hand the GROUP-TAGGED case to the caller, OPT-IN. ⚠⚠ THIS WIDENS WHAT THIS METHOD RETURNS, so read before using. Normally a group-tagged post is resolvable by id only when marked `public_all` AND the group-syndication rule allows it ({@see isVisibleGlobally}); a `members_only` or `public_group` post is refused by link for everyone, member or not, because this layer cannot tell a member from a stranger. When this is true that refusal is SKIPPED FOR GROUP-TAGGED POSTS ONLY and the row is returned, which means THE CALLER BECOMES RESPONSIBLE for applying the group's own rule to it. A caller that passes true and then applies nothing turns closed-group posts into public permalinks. Everything else still applies unchanged: the module allowlist, `act_status`, the exclusion lists, and §F-02 above. ⚠ `false` is the default AND what every pre-existing caller gets, so this method stays BYTE-IDENTICAL for them. Non-group posts are unaffected either way — they were always visible — and a row with no backing post is still refused.
     * @return array<string, mixed>|null Same per-item shape as a `getFeed()` row; null = not found or not visible.
     */
    public function getActivityById(
        int $actId,
        int $viewerId,
        ?array $excludedAuthorIds = null,
        ?array $excludedActIds = null,
        ?array $viewerFriendIds = null,
        bool $enforcePostVisibility = false,
        bool $deferGroupVisibilityToCaller = false
    ): ?array {
        if ($actId <= 0) {
            return null;
        }

        // Candidate-query module gate: a DM / poll / group-notice /
        // unknown-module activity is filtered out in SQL so it can never
        // be resolved by id (same allowlist the global feed query uses).
        $allowedModuleIds = FeedItemNormalizer::publicFeedModuleIds();
        // F-461: the group visibility comes back IN this row. Read in the
        // same statement as the row, through ProbesReads, never
        // get_post_meta(): a read that cannot be trusted refuses the row.
        $row = PeepSoActivityRepository::getById(
            $actId,
            $allowedModuleIds,
            viewerFriendIds: $viewerFriendIds,
            enforcePostVisibility: $enforcePostVisibility,
            viewerId: $viewerId,
            throwOnReadFailure: $this->throwOnReadFailure,
            withGroupVisibility: true
        );
        if ($row === null || (string) $row->act_status !== 'publish') {
            return null;
        }

        // Defense in depth: re-assert the module allowlist at the service
        // seam so the permalink fails closed independently of the query.
        if (!self::isPublicFeedModule((string) $row->act_module_id)) {
            return null;
        }

        if ($excludedActIds !== null && in_array((int) $row->act_id, $excludedActIds, true)) {
            return null;
        }
        if ($excludedAuthorIds !== null && in_array((int) $row->act_user_id, $excludedAuthorIds, true)) {
            return null;
        }

        if (!self::isVisibleGlobally($row, $deferGroupVisibilityToCaller)) {
            return null;
        }

        $items = $this->hydrateRows([$row], $viewerId);
        return $items[0] ?? null;
    }

    /**
     * Mirrors `getActivities()`'s global-feed visibility predicate:
     * a group-tagged post is visible outside the group only when
     * explicitly marked `public_all` AND the shared group-syndication
     * rule allows it ({@see GroupSyndicationGate}: its group is published,
     * and is open now or the post was made public_all while the group was
     * already non-open).
     * Non-group posts are always visible.
     *
     * Fails closed: if the non-open group set can't be read (query error
     * or over the cap), only posts recorded as made while non-open pass.
     *
     * `$deferGroupsToCaller` makes the GROUP-TAGGED branch the caller's
     * decision instead of a refusal — see
     * {@see getActivityById()}'s parameter of the same purpose.
     *
     * ⚠ BE PRECISE ABOUT HOW MUCH IT SKIPS. It returns early for a
     * group-tagged post WHETHER OR NOT the post is `public_all`, so the
     * `_bcc_post_visibility` check AND the {@see GroupSyndicationGate}
     * rule below it are BOTH deferred. A `public_all` post whose group
     * has since become non-open is refused by that gate and deferred
     * when the caller asks — deliberately, because "may a member open
     * this by link" is not the syndication question "may this leave the
     * room". There is a test for exactly that case.
     *
     * What it does NOT touch: the `$postId <= 0` guard (a row with no
     * backing post is still refused) and the non-group `true` (those
     * were always visible).
     *
     * ⚠⚠ F-461: THE GROUP FACTS COME FROM THE ROW, NEVER FROM
     * get_post_meta(). `$row` is a getById(withGroupVisibility: true) row,
     * so `bcc_group_ids`, `bcc_post_visibility` and `bcc_privacy_at_post`
     * were read in the same statement as the row, through ProbesReads,
     * never get_post_meta(): a read that cannot be trusted refuses the row.
     */
    private static function isVisibleGlobally(object $row, bool $deferGroupsToCaller = false): bool
    {
        $postId = (int) ($row->act_external_id ?? 0);
        if ($postId <= 0) {
            return false;
        }
        // ⚠ A row read WITHOUT the group facts is refused, never read as
        // "not a group post". property_exists() is true for a NULL column,
        // so a post that genuinely has no group still passes; only a row
        // from a getById() call that did not ask for the columns fails.
        if (!property_exists($row, 'bcc_group_ids')) {
            return false;
        }
        $rawGroupIds = $row->bcc_group_ids;
        // ⚠ GROUP_CONCAT() TRUNCATES SILENTLY at `group_concat_max_len`
        // (1024 bytes by default), dropping trailing ids or cutting one in
        // half. A cut list is refused: its byte length must be exactly the
        // complete list's, `bcc_group_ids_len`, read by the same statement.
        // Exact under any server setting, and a COUNT comparison would miss
        // a half-cut last id ("7,12,1" counts 3, like "7,12,13").
        if ($rawGroupIds !== null
            && strlen((string) $rawGroupIds) !== (int) ($row->bcc_group_ids_len ?? -1)
        ) {
            return false;
        }
        $groupIds = array_values(array_filter(
            array_map('intval', explode(',', (string) ($rawGroupIds ?? ''))),
            static fn(int $id): bool => $id > 0
        ));
        if ($groupIds === []) {
            return true;
        }

        // Group-tagged, and the caller has said it will apply the
        // group's own rule. EVERYTHING below this point is the
        // SYNDICATION question ("may this leave the room?") — both the
        // `public_all` marker and the GroupSyndicationGate — and that
        // is not the question a member asking for a permalink is asking.
        if ($deferGroupsToCaller) {
            return true;
        }

        if ((string) ($row->bcc_post_visibility ?? '') !== 'public_all') {
            return false;
        }
        $privacyAtPost = $row->bcc_privacy_at_post ?? '';
        if (GroupSyndicationGate::madeWhileNonOpen($privacyAtPost)) {
            // A deliberate non-open syndication: no need to read the
            // non-open set. The gate still asks whether the group is
            // published.
            return GroupSyndicationGate::allows($groupIds, $privacyAtPost, null);
        }
        return GroupSyndicationGate::allows(
            $groupIds,
            $privacyAtPost,
            PeepSoGroupRepository::getNonOpenGroupIdsStrict()
        );
    }

    /**
     * Is this raw `act_module_id` one the public feed / permalink may
     * expose? The canonical allowlist lives in
     * {@see FeedItemNormalizer::publicFeedModuleIds()}; this thin wrapper
     * adapts the string-typed row value for the getActivityById()
     * permalink gate (and keeps the check unit-testable in isolation).
     * Non-numeric or absent module ids fail closed.
     */
    private static function isPublicFeedModule(string $module): bool
    {
        if ($module === '' || !ctype_digit($module)) {
            return false;
        }
        return in_array((int) $module, FeedItemNormalizer::publicFeedModuleIds(), true);
    }

    /**
     * @return list<int>|null  null = no author filter; [] = no posts; non-empty = whitelist.
     */
    private function resolveAuthorFilter(int $viewerId, string $scope): ?array
    {
        if ($scope !== self::SCOPE_FOLLOWING) {
            return null;
        }

        if ($viewerId <= 0) {
            // Anonymous on `following` is a contract violation but we degrade
            // gracefully here rather than throwing — the controller layer is
            // responsible for the auth check.
            return [];
        }

        $following = $this->graph->getFollowing($viewerId, self::FOLLOWING_AUTHOR_CAP);
        return $following === [] ? [] : array_values(array_unique(array_map('intval', $following)));
    }

    /**
     * @return list<string>|null  null = all modules; non-empty = whitelist.
     */
    private static function resolveModuleFilter(string $scope): ?array
    {
        if ($scope === self::SCOPE_SIGNALS) {
            return ['signal'];
        }
        return null;
    }

    /**
     * The scope's own module filter, narrowed to the caller's list. A caller
     * list never replaces the scope's, so it cannot widen a scope: the two
     * are intersected, and an empty result is "no rows".
     *
     * @param list<string>|null $scopeModules null = every public module
     * @param list<int>|null $onlyModuleIds   null = the caller asked for nothing narrower
     * @return list<int|string>|null
     */
    private static function narrowModules(?array $scopeModules, ?array $onlyModuleIds): ?array
    {
        if ($onlyModuleIds === null || $scopeModules === null) {
            return $onlyModuleIds ?? $scopeModules;
        }

        return array_values(array_intersect(
            FeedItemNormalizer::moduleIdsFor($scopeModules),
            FeedItemNormalizer::moduleIdsFor($onlyModuleIds)
        ));
    }

    /**
     * Per-row hydration. Kept thin so phase-2 ranking/social-proof composers
     * can wrap this service without re-implementing the loop.
     *
     * @param list<ActivityRow> $rows
     * @return list<array<string, mixed>>
     */
    private function hydrateRows(array $rows, int $viewerId): array
    {
        if ($rows === []) {
            return [];
        }

        // Classification comes from this read's SQL, before any personal
        // identity or body cache is primed. Missing proof is not a legacy row.
        $personalRows = [];
        $pageRows = [];
        foreach ($rows as $row) {
            $class = FeedItemNormalizer::activityClass($row);
            if ($class === 'personal') {
                $personalRows[] = $row;
            } elseif ($class !== null) {
                $pageRows[] = $row;
            }
        }

        $pageItems = $this->projectPageRows($pageRows, $viewerId);
        $orderedRows = $rows;
        $rows = $personalRows;

        // Batch-prime everything the per-row hydration below will read,
        // so the loop's get_post() / get_user_meta() calls are cache
        // hits instead of one query per row / per author (the classic
        // feed N+1).
        $postIds = self::collectPrimablePostIds($rows);
        if ($postIds !== []) {
            // One IN(...) query for all status/blog bodies. No term or
            // meta caches — resolveBody reads only post fields.
            _prime_post_caches($postIds, false, false);
        }

        $authorIds = array_values(array_unique(array_map(static fn($r) => (int) $r->act_user_id, $rows)));

        // Prime USER OBJECTS + user meta in one pass. The object prime
        // matters: a live probe of cold /feed/hot caught ×7 single-user
        // `SELECT * FROM wp_users WHERE ID = ?` queries — one per author —
        // via PeepSoMediaCache::computeAvatar's get_userdata() during
        // avatar resolution, because this block previously primed only
        // user META. cache_users() (WP core, wp-includes/pluggable.php)
        // loads all uncached users in ONE IN(...) query into the `users`
        // cache group AND runs update_meta_cache('user', …) itself first
        // (verified against this install's core), so it absorbs the
        // standalone update_meta_cache call that used to sit here. The
        // meta half still covers hydrateAuthors' bcc_handle reads. (A blog
        // row's body reads no author meta, so no post author is collected.)
        // NB: get_users(['fields' => [...]]) primes NEITHER cache.
        if ($authorIds !== []) {
            cache_users($authorIds);
        }

        $authors = $this->hydrateAuthors($authorIds, $viewerId);

        $items = [];
        foreach ($orderedRows as $row) {
            $class = FeedItemNormalizer::activityClass($row);
            if ($class !== 'personal') {
                if ($class !== null && isset($pageItems[(int) $row->act_id])) {
                    $items[] = $pageItems[(int) $row->act_id];
                }
                continue;
            }
            $authorId = (int) $row->act_user_id;
            $author   = $authors[$authorId] ?? self::fallbackAuthor($authorId);

            $items[] = FeedItemNormalizer::normalize(
                $row,
                $author,
                self::resolveBody($row),
                null, // reactions  — wired in Phase 2
                null, // socialProof — wired in Phase 2
                null, // attachedCard — wired in Phase 2
                []    // permissions — wired in Phase 2 via FeatureAccessService
            );
        }
        return $items;
    }

    /**
     * @param list<ActivityRow> $rows
     * @return array<int,array<string,mixed>>
     */
    private function projectPageRows(array $rows, int $viewerId): array
    {
        if ($rows === [] || count($rows) > 51 || $this->pageProjector === null) {
            return [];
        }
        $asked = [];
        foreach ($rows as $row) {
            $id = (int) $row->act_id;
            if ($id <= 0 || isset($asked[$id])) {
                return [];
            }
            $asked[$id] = $row;
        }
        try {
            $parts = $this->pageProjector->project($rows, $viewerId);
        } catch (\Throwable) {
            // Read-only optional adapter failure never becomes a person.
            return [];
        }
        foreach ($parts as $id => $_part) {
            if (!is_int($id) || !isset($asked[$id])) {
                return [];
            }
        }
        $items = [];
        foreach ($asked as $id => $row) {
            if (!isset($parts[$id]) || !is_array($parts[$id])) {
                continue;
            }
            $item = FeedItemNormalizer::normalizePage($row, $parts[$id], $viewerId);
            if ($item !== null) {
                $items[$id] = $item;
            }
        }
        return $items;
    }

    /**
     * Batch author hydration. Pulled out so Phase 2 (trust score + reputation_tier
     * + rank_label) can extend without touching the loop.
     *
     * @param list<int> $authorIds
     * @return array<int, array<string, mixed>>
     */
    private function hydrateAuthors(array $authorIds, int $viewerId): array
    {
        if ($authorIds === []) {
            return [];
        }

        $followedSet = $viewerId > 0
            ? $this->graph->isFollowingBulk($viewerId, $authorIds)
            : [];

        $users = get_users([
            'include' => $authorIds,
            'fields'  => ['ID', 'display_name', 'user_login'],
            'number'  => count($authorIds),
        ]);

        // One cache round trip for every author's avatar instead of one
        // per author (see PeepSoMediaCache::avatarUrlBulk).
        $avatars = \BCC\Core\PeepSo\PeepSoMediaCache::avatarUrlBulk($authorIds);

        // The handle and the "Hide my real name" flag, for every author, in
        // ONE guarded read (UserMetaRepository). null = it could not be
        // trusted: every name in this batch is then masked, and the batch
        // is counted so a shared cache can decline to keep the page.
        // Rationale: M3 (private tracker).
        $nameMeta = UserMetaRepository::valuesOrUnknown($authorIds, [self::HANDLE_META, self::REAL_NAME_HIDDEN_META]);
        if ($nameMeta === null) {
            self::$authorReadFailures++;
        }

        $byId = [];
        foreach ($users as $u) {
            $id = (int) $u->ID;
            // user_login is never public. Same rule as bcc-trust's
            // PublicIdentity (bcc-core can't depend on bcc-trust): a
            // missing handle shows 'member-{id}', and a display_name that
            // is just the login (WordPress's default for wp-admin / WP-CLI
            // accounts) counts as missing and shows the handle instead.
            // An unread batch takes the handle from the primed meta cache;
            // the handle is public either way.
            $handleRaw = $nameMeta !== null
                ? ($nameMeta[$id][self::HANDLE_META][0] ?? '')
                : get_user_meta($id, self::HANDLE_META, true);
            $handle = trim((string) $handleRaw);
            if ($handle === '') {
                $handle = 'member-' . $id;
            }
            $name = trim((string) $u->display_name);
            if ($name === '' || strcasecmp($name, trim((string) $u->user_login)) === 0) {
                $name = $handle;
            }
            // F-28: "Hide my real name" (§K2, bcc-trust PrivacySettings,
            // stored as user meta bcc_privacy_real_name_hidden = '1'/'0').
            // Everyone but the author sees '@handle'. Same rule as
            // bcc-trust's PublicIdentity::visibleName (bcc-core can't
            // depend on bcc-trust, so it is spelled out here): a flag that
            // could not be read counts as ON, and with duplicate rows the
            // strictest wins.
            if ($id !== $viewerId
                && ($nameMeta === null || self::anyOn($nameMeta[$id][self::REAL_NAME_HIDDEN_META] ?? []))
            ) {
                $name = '@' . $handle;
            }
            $byId[$id] = [
                'kind'                  => 'user',
                'id'                    => $id,
                'handle'                => $handle,
                'display_name'          => $name,
                'avatar_url'            => $avatars[$id] ?? '',
                // Trust-derived fields are placeholders until Phase 2 wires
                // bcc-trust read services into this hydration step.
                'reputation_tier'       => null,
                'rank_label'            => null,
                'is_in_good_standing'   => true,
                'is_followed_by_viewer' => $followedSet[$id] ?? false,
            ];
        }
        return $byId;
    }

    /**
     * Body dispatcher. Maps each post_kind to its canonical body shape
     * by reading from the underlying source-of-truth (wp_posts for
     * native modules, BCC sidecar tables for BCC-owned modules — the
     * latter are hydrated by FeedRankingService::hydrateBodies after
     * this stub fires, so we leave them empty here).
     *
     * `act_module_id` arrives as either a numeric string (PeepSo native
     * modules: '1' for status/PeepSoActivity::MODULE_ID) or a kind
     * string (BCC modules: 'review', 'watch_batch', 'page_claim',
     * 'blog'). We accept both shapes for the status branch so a typo
     * in the writer side doesn't silently strip the post body.
     *
     * @param ActivityRow $row
     * @return array<string, mixed>
     */
    private static function resolveBody(object $row): array
    {
        $module = (string) $row->act_module_id;

        // Status posts: the text of the backing wp_posts row.
        if (self::isStatusModule($module)) {
            $postId = (int) $row->act_external_id;
            $text   = '';
            if ($postId > 0) {
                $post = get_post($postId);
                if ($post instanceof \WP_Post) {
                    $text = self::plainTextOfPost($post);
                }
            }
            return [
                'text'   => $text,
                'embeds' => [],
            ];
        }

        if (self::isBlogModule($module)) {
            $postId = (int) $row->act_external_id;
            if ($postId <= 0) {
                return ['excerpt' => ''];
            }
            $post = get_post($postId);
            if (!$post instanceof \WP_Post) {
                return ['excerpt' => ''];
            }
            return [
                'excerpt'    => (string) $post->post_excerpt,
                // Floor context — §3.3.8: full_text is '' here, so the
                // FeedItemCard shows a "Read full post" affordance pointing
                // at the per-user blog tab. Same as BlogService's Floor body.
                'full_text'  => '',
                'wp_post_id' => $postId,
            ];
        }

        return [];
    }

    /**
     * F-350: a status post's stored `post_content` → the PLAIN TEXT the
     * feed contract's `body.text` promises.
     *
     * PeepSo does not store what the user typed. `PeepSoActivity::add_post()`
     * runs its `peepso_activity_post_content` filter at WRITE time and saves
     * the result: every URL becomes
     * `<a class="ps-media__link ps-media-link" href="…" rel="nofollow">URL</a>`,
     * and a stray `<` the user typed is stored as `&lt;`. Passing that
     * through as text made the frontend (which renders `body.text` as text,
     * never as HTML) show raw markup to readers.
     *
     * Order matters:
     *   1. drop <script>/<style> elements WITH their contents (they never
     *      hold readable text), as wp_strip_all_tags() does;
     *   2. strip every remaining tag — a PeepSo link keeps its visible text,
     *      which is the URL as the user typed it;
     *   3. only THEN decode entities, so the user's literal `<` (stored as
     *      `&lt;`) comes back as text instead of being eaten as a tag.
     *
     * Nothing here emits markup, so nothing can be injected: whatever HTML
     * is stored, the output is text. Pure, so it is tested without WordPress.
     */
    public static function plainTextFromStoredContent(string $stored): string
    {
        $text = (string) preg_replace('@<(script|style)[^>]*?>.*?</\\1>@si', '', $stored);
        $text = strip_tags($text);

        return html_entity_decode($text, ENT_QUOTES, 'UTF-8');
    }

    /**
     * The text of a PeepSo post (or caption) as its author typed it.
     *
     * PeepSo saves a post twice: `post_content` with its filter applied, where
     * something typed between "<" and ">" is taken for a tag and lost, and
     * `post_excerpt` with every "<" kept as an entity. So the excerpt is read
     * when somebody typed a "<", and `post_content` in every other case.
     *
     * `post_content` decides. The excerpt counts only while both say the same
     * apart from tag-shaped words ({@see comparableText()}). A post whose
     * content was emptied, shortened or changed shows its content, whatever
     * its excerpt still holds.
     *
     * Like {@see plainTextFromStoredContent()} the result is text and may hold
     * a literal "<": never print it as markup.
     */
    public static function plainTextOfPost(\WP_Post $post): string
    {
        $content = (string) $post->post_content;
        $shown   = self::plainTextFromStoredContent($content);
        $excerpt = (string) $post->post_excerpt;

        // "&lt;", or "&amp;lt;" when the entity itself was typed.
        if (!str_contains($excerpt, 'lt;')) {
            return $shown;
        }

        $words = self::comparableText($content);
        if ($words === null || $words === '' || $words !== self::comparableText($excerpt)) {
            return $shown;
        }

        return self::plainTextFromStoredContent($excerpt);
    }

    /**
     * A stored text without entities, tags and white space, to tell whether
     * two columns hold the same words. Never shown to anybody.
     *
     * A tag is what PeepSo takes for one: "<", an optional "/", a letter, up
     * to the next ">". Null when the text can't be read, or is still changing
     * after a few rounds; then nothing can be said about it.
     */
    private static function comparableText(string $stored): ?string
    {
        $text = $stored;
        for ($round = 0; $round < self::COMPARE_ROUNDS; $round++) {
            $next = preg_replace('@</?[a-zA-Z][^<>]*>@', '', html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            if ($next === null) {
                return null;
            }
            if ($next === $text) {
                return preg_replace('/\s+/u', '', $text);
            }
            $text = $next;
        }

        return null;
    }

    /**
     * Is this act_module_id a status post (body in wp_posts.post_content)?
     *
     * PeepSo writes act_module_id as the integer 1; legacy/test code may
     * also use the string 'status'. Accept both. Shared by resolveBody()
     * and collectPrimablePostIds() so the two cannot drift.
     */
    private static function isStatusModule(string $module): bool
    {
        return $module === ''
            || $module === 'status'
            || (class_exists('PeepSoActivity') && (int) $module === \PeepSoActivity::MODULE_ID);
    }

    /**
     * Is this act_module_id a blog post?
     *
     * `act_module_id` is a SMALLINT, so a stored blog row reads back as the
     * numeric id string ('204' today), never the name. The name is still
     * accepted for legacy/test rows, like isStatusModule(). The numeric ids
     * come from FeedItemNormalizer::moduleIdsFor(), the one place the name
     * to id mapping lives (F-392).
     */
    private static function isBlogModule(string $module): bool
    {
        if ($module === 'blog') {
            return true;
        }

        return ctype_digit($module)
            && in_array((int) $module, FeedItemNormalizer::moduleIdsFor(['blog']), true);
    }

    /**
     * Post ids whose wp_posts rows resolveBody() will read (status + blog
     * modules) — primed in one batch so the per-row get_post() calls in
     * the hydrate loop are cache hits. Pure transform, no DB access.
     *
     * @param list<ActivityRow> $rows
     * @return list<int>
     */
    private static function collectPrimablePostIds(array $rows): array
    {
        $ids = [];
        foreach ($rows as $r) {
            $module = (string) $r->act_module_id;
            if (self::isStatusModule($module) || self::isBlogModule($module)) {
                $pid = (int) $r->act_external_id;
                if ($pid > 0) {
                    $ids[] = $pid;
                }
            }
        }
        return array_values(array_unique($ids));
    }

    /**
     * How many author batches this request had their names masked because
     * the name inputs could not be read. Monotonic within a request, so a
     * caller that caches a feed for everyone snapshots it before the build
     * and declines to cache when it moved, however many pages the build
     * read. Never decreases; never part of a payload.
     */
    public static function authorReadFailures(): int
    {
        return self::$authorReadFailures;
    }

    /**
     * Any stored row ON (FILTER_VALIDATE_BOOLEAN), the strictest reading of
     * a duplicated hide flag.
     *
     * @param list<string> $rawValues
     */
    private static function anyOn(array $rawValues): bool
    {
        foreach ($rawValues as $raw) {
            if (filter_var($raw, FILTER_VALIDATE_BOOLEAN)) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, mixed> */
    private static function fallbackAuthor(int $authorId): array
    {
        return [
            'kind'                  => 'user',
            'id'                    => $authorId,
            'handle'                => '',
            'display_name'          => '',
            'avatar_url'            => '',
            'reputation_tier'       => null,
            'rank_label'            => null,
            'is_in_good_standing'   => true,
            'is_followed_by_viewer' => false,
        ];
    }

    /**
     * Cursor format (locked, §1.5): base64url-encoded JSON of
     *   {"t": "<iso8601>", "id": <act_id>}
     *
     * Note: the contract also specifies an optional rs (rank_score_at_emit)
     * field for ranked feeds. Phase 1 chronological feeds omit it; the
     * decoder ignores unknown keys so adding it later is non-breaking.
     *
     * @return array{0: ?string, 1: ?int}
     */
    private static function decodeCursor(?string $cursor): array
    {
        if ($cursor === null || $cursor === '') {
            return [null, null];
        }

        $decoded = base64_decode(strtr($cursor, '-_', '+/'), true);
        if ($decoded === false) {
            return [null, null];
        }

        $data = json_decode($decoded, true);
        if (!is_array($data) || !isset($data['t'], $data['id'])) {
            return [null, null];
        }

        $iso = (string) $data['t'];
        // Strict shape check before strtotime — encodeCursor only ever
        // emits this exact ISO-8601 Zulu form, and strtotime alone would
        // also accept relative expressions ("now", "+1 year"), letting a
        // hand-crafted cursor pick an arbitrary time window instead of
        // getting the clean page-1 reset every other malformed cursor gets.
        if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $iso) !== 1) {
            return [null, null];
        }
        $ts = strtotime($iso);
        if ($ts === false) {
            return [null, null];
        }

        return [gmdate('Y-m-d H:i:s', $ts), (int) $data['id']];
    }

    private static function encodeCursor(string $mysqlDatetime, int $actId): string
    {
        $ts  = strtotime($mysqlDatetime . ' UTC');
        $iso = $ts ? gmdate('Y-m-d\TH:i:s\Z', $ts) : '';

        $payload = json_encode(['t' => $iso, 'id' => $actId], JSON_UNESCAPED_SLASHES);
        return rtrim(strtr(base64_encode((string) $payload), '+/', '-_'), '=');
    }
}
