<?php

namespace BCC\Core\Feed;

use BCC\Core\Repositories\PeepSoActivityRepository;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Pure transform: a peepso_activities row -> a FeedItem-shaped associative
 * array per the API contract §3.3.
 *
 * No DB access. No external services. The caller (ActivityFeedService) is
 * responsible for hydrating author identity, attached cards, reactions, and
 * social_proof BEFORE calling this — those hydrations are batched by the
 * service for N+1 avoidance.
 *
 * The output shape is intentionally minimal-but-stable: fields the contract
 * lists as required are always present (using sentinel values where the
 * caller hasn't supplied data yet); optional fields are omitted when absent.
 *
 * Mapping table — peepso act_module_id -> contract post_kind:
 *   status       -> status
 *   review       -> review        (bcc-trust review post; act_external_id -> bcc_trust_votes row)
 *   watch_batch  -> watch_batch   (bcc emits via §C3 batch close; act_external_id -> bcc_watch_batches.id).
 *                                  The legacy act_module_id string 'pull_batch' is still accepted and
 *                                  normalizes to the canonical 'watch_batch' (no data migration — mapped on read).
 *   page_claim   -> page_claim    (bcc emits on bcc_page_claimed; act_external_id -> bcc_onchain_claims.id)
 *   dispute      -> dispute_signed
 *   signal       -> signal        (bcc emits via on-chain refresh)
 *   project      -> project_drop
 *   nft          -> nft_drop
 *   blog         -> blog_excerpt  (D6 — same kind, two render contexts)
 *
 * Unknown modules cannot establish a public item. The repository allowlist
 * and this independent classification guard both refuse unresolved modules.
 *
 * @phpstan-import-type ActivityRow from PeepSoActivityRepository
 */
final class FeedItemNormalizer
{
    /**
     * peepso act_module_id => contract post_kind. Public because
     * ReactionGrammarMap reads this to derive grammar from a
     * peepso_activities row when no normalized post_kind is at
     * hand (e.g. inside the reactions endpoint, given just the
     * act_id). Single source of truth for the module → post_kind
     * translation.
     *
     * --- Evolving infrastructure note (v1.5) ---
     *
     * This map is the seam between PeepSo's raw activity primitives
     * (numeric module IDs that stamp `act_module_id`) and BCC's
     * semantic post_kind contract. Future kinds (poll, drop,
     * celebration, dispute outcome, collection unlock, mint event)
     * will all flow through here. Keep entries explicit; do NOT rely
     * on the `?? 'status'` fallback as a feature.
     *
     * Integer-keyed entries (cast to string by the lookup) are the
     * actual numeric `act_module_id` values written to peepso_activities.
     * Two namespaces share this map:
     *
     *   • 1, 4, …  — PeepSo's native module IDs as PeepSo emits them.
     *   • 200+     — BCC-owned numeric IDs assigned by
     *                `PeepSoActivityWriter::MODULE_ID_BY_NAME`. The
     *                writer translates a string name ('blog', 'review')
     *                to its integer id before INSERT because the column
     *                is SMALLINT — string writes coerce to 0 and lose
     *                discrimination on the read side. The 200-range is
     *                deliberately outside PeepSo's known modules to
     *                guarantee no collision.
     *
     * String-keyed entries (`'review'`, `'watch_batch'`, etc.) below are
     * a historical record from before the 2026-05-15 SMALLINT fix —
     * they NEVER fired in practice (the broken writes coerced to 0),
     * so the lookup fell through to 'status'. Kept here so callers
     * passing string module names see a deterministic mapping; any
     * future writer that legitimately stamps strings can land safely.
     *
     * PeepSo's native module ID legend (as actually stored):
     *   1    = PeepSoActivity     (status)             — explicit since v1.5
     *   4    = PeepSoSharePhotos  (photo)              — added in v1.5
     *
     * Currently-unmapped PeepSo modules — known integers we deliberately
     * do NOT translate, and which {@see publicFeedModuleIds()} therefore
     * EXCLUDES from every public feed and permalink path (fail-closed):
     *   6    = PeepSoMessages     — private DMs; MUST never reach the feed
     *   8    = group-join stream  — "X joined the group" system notice
     *   9    = PeepSoPages        — page-wall posts; defer to V2 page surface
     *   30   = PeepSoPolls        — V2 candidate, real new post_kind
     *   111  = PeepSoPostBackgrounds — decorative variant of status
     *   6661 = BLOGPOSTS_MODULE_ID — peepso-blog post type, separate flow
     * Exclusion is enforced at the candidate query, not just here — the
     * `?? 'status'` fallback below is a render-safety net, NOT a gate.
     */
    public const MODULE_TO_KIND = [
        // Native PeepSo modules — integer keys (cast to string by the lookup).
        '1' => 'status',
        '4' => 'photo',

        // BCC-owned modules — integer keys (200-range). Must stay in
        // lockstep with PeepSoActivityWriter::MODULE_ID_BY_NAME.
        '200' => 'watch_batch',
        '201' => 'page_claim',
        '202' => 'review',
        '203' => 'dispute_signed',
        '204' => 'blog_excerpt',
        // Validator announcements (api-contract-v1.md §4.32). Safe to admit
        // ahead of its writer: this entry lets the kind resolve and admits
        // 205 into publicFeedModuleIds(), but NO WRITER EMITS 205 until
        // bcc-trust's A3-trust ships, so no row can carry it. The feature
        // also stays behind `bcc_announcements_enabled` (default off).
        //
        // ⚠ Announcements take NO reactions — see
        // ReactionGrammarMap::GRAMMAR_NONE, which this kind maps to.
        '205' => 'announcement',
        // Delegated page artifacts have a separate, actor-free projection.
        '207' => 'status',
        '208' => 'announcement',

        // BCC-owned modules — string keys (legacy fallback). The
        // pre-2026-05-15 writer wrote these as strings, but the
        // SMALLINT column coerced them to 0 — so no production row
        // ever matched these keys. Kept for callers that pass the
        // string name through {ReactionGrammarMap::deriveFromRow},
        // which lets the kind resolve uniformly regardless of how the
        // moduleId arrived.
        'status'     => 'status',
        'review'     => 'review',
        // Canonical key + the tolerated legacy 'pull_batch' alias. Both map
        // to the canonical 'watch_batch' post_kind so pre-existing
        // peepso_activities.act_module_id rows written before the rename
        // still normalize correctly (mapped on read; no data migration).
        'watch_batch' => 'watch_batch',
        'pull_batch'  => 'watch_batch',
        'page_claim' => 'page_claim',
        'dispute'    => 'dispute_signed',
        'signal'     => 'signal',
        'project'    => 'project_drop',
        'nft'        => 'nft_drop',
        'blog'       => 'blog_excerpt',
    ];

    /**
     * BCC modules whose activity rows must NOT count toward a member's
     * activity streaks or contribution score (F-345, user decision
     * 2026-11-12).
     *
     *   206 = review_reply (bcc-trust PeepSoActivityWriter): the reviewed
     *         party's one public response to a review. Counting it would
     *         let a page owner farm streaks by answering reviews.
     *
     *   209 = a post on another member's profile. Comments under one do not
     *         count either (PeepSoActivityRepository::nonContributingExclusion()).
     *
     * ⚠ Kept in lockstep with bcc-trust's module ids, like MODULE_TO_KIND.
     * 206 and 209 are also deliberately ABSENT from MODULE_TO_KIND, which
     * keeps them out of every feed (publicFeedModuleIds). Applied by
     * PeepSoActivityRepository::aggregateByDay() / aggregateByModule() /
     * getNetworkPercentile().
     *
     * @var list<int>
     */
    public const NON_CONTRIBUTING_MODULE_IDS = [206, 207, 208, self::PROFILE_POST_MODULE_ID];

    /**
     * A post that a member wrote on another member's profile. `post_author` is
     * the writer and `act_owner_id` the member whose profile it is on.
     */
    public const PROFILE_POST_MODULE_ID = 209;

    /** @var list<int> */
    public const PAGE_MODULE_IDS = [207, 208];

    /**
     * Numeric `act_module_id` values permitted to become PUBLIC feed
     * items. The single canonical allowlist enforced by BOTH the global
     * feed candidate query ({@see \BCC\Core\Repositories\PeepSoActivityRepository::getActivities()})
     * and the single-item permalink visibility gate
     * ({@see \BCC\Core\Feed\ActivityFeedService::getActivityById()}).
     *
     * Derived from MODULE_TO_KIND's integer-keyed entries so the query
     * gate and the normalizer cannot drift: adding a new numeric module
     * to the map above automatically admits it here (and vice versa —
     * an admitted module always has a post_kind). PHP normalizes
     * integer-like array keys to `int`, so `is_int()` cleanly separates
     * the real SMALLINT module ids ({@see PeepSoActivityWriter} writes
     * these) from the legacy string keys ('status', 'review', 'signal',
     * …) — the latter are a read-side compatibility shim for callers that
     * pass module *names* and never appear as real `act_module_id` values.
     *
     * Fail-closed contract: any module NOT in this list — PeepSo's own
     * non-post modules (6 DMs, 8 group-join stream, 9 page-wall, 30 polls,
     * 111 post-backgrounds, 6661 peepso-blog), the legacy string-coerced
     * `0`, and every unknown/future module — is denied public feed and
     * permalink exposure regardless of post_status or non-group status.
     *
     * @return list<int>
     */
    public static function publicFeedModuleIds(): array
    {
        $ids = [];
        foreach (self::MODULE_TO_KIND as $moduleId => $_kind) {
            if (is_int($moduleId)) {
                $ids[] = $moduleId;
            }
        }
        return $ids;
    }

    /**
     * F-392: a caller's explicit module list as the numeric `act_module_id`
     * values a query can bind.
     *
     *   • A numeric entry (int, or a string of digits) is kept as an int.
     *   • A module NAME ('blog', 'review', 'signal', the legacy 'pull_batch')
     *     becomes every numeric id whose kind matches the name's kind in
     *     MODULE_TO_KIND, so 'blog' → [204] and 'signal' → [], because no
     *     writer emits a numeric signal module.
     *   • Anything else, and 0 or below, is dropped. 0 is not a module: it is
     *     what a string write to the SMALLINT column was coerced to.
     *
     * Binding a name directly is the defect this replaces: MySQL casts it to
     * 0. The result is de-duplicated, in first-seen order, and may be empty,
     * which a caller must treat as "no rows", never as "no filter".
     *
     * @param array<int|string> $modules
     * @return list<int>
     */
    public static function moduleIdsFor(array $modules): array
    {
        $ids = [];
        foreach ($modules as $module) {
            if (is_int($module) || ctype_digit($module)) {
                $ids[] = (int) $module;
                continue;
            }
            $kind = self::MODULE_TO_KIND[$module] ?? null;
            if ($kind === null) {
                continue;
            }
            foreach (self::MODULE_TO_KIND as $moduleId => $moduleKind) {
                if (is_int($moduleId) && $moduleKind === $kind) {
                    $ids[] = $moduleId;
                }
            }
        }

        return array_values(array_unique(array_filter($ids, static fn (int $id): bool => $id > 0)));
    }

    /**
     * A module allowlist, cut down to the modules the public feed may
     * expose ({@see publicFeedModuleIds()}). Anything else (6 DMs, 8 the
     * group-join stream, 30 polls, an unknown module) is dropped. The
     * result may be `[]`, which still means "no rows", never "every
     * public module".
     *
     * ⚠ The ONE ceiling on an explicit module list.
     * `PeepSoActivityRepository::getActivities()` applies it to every
     * caller's list, so a list can only NARROW the public feed, never
     * widen it, whoever builds it.
     *
     * Walks the canonical list rather than the caller's, so the result is
     * de-duplicated and in canonical order. Strict comparison: only real
     * integer module ids match, which is why callers resolve names and
     * digit strings through {@see moduleIdsFor()} first.
     *
     * @param list<int> $moduleIds
     * @return list<int>
     */
    public static function withinPublicFeedModules(array $moduleIds): array
    {
        $kept = [];
        foreach (self::publicFeedModuleIds() as $publicId) {
            if (in_array($publicId, $moduleIds, true)) {
                $kept[] = $publicId;
            }
        }
        return $kept;
    }

    /**
     * @param ActivityRow $row     A row from PeepSoActivityRepository::getActivities().
     * @param array<string, mixed> $author Pre-hydrated author block (kind/id/handle/display_name/avatar_url/reputation_tier/rank_label/is_in_good_standing/is_followed_by_viewer).
     * @param array<string, mixed> $body   Pre-hydrated kind-specific body (per §3.3.1–3.3.8). Empty = use defaults.
     * @param array{kind_grammar: string, counts: array<string, int>, viewer_reaction: ?string}|null $reactions
     * @param array<string, mixed>|null $socialProof  Pre-composed §2.2 SocialProof or null.
     * @param array<string, mixed>|null $attachedCard Pre-hydrated summary Card view-model or null.
     * @param array<string, array{allowed: bool, unlock_hint: ?string}> $permissions
     * @return array<string, mixed>
     */
    public static function normalize(
        object $row,
        array $author,
        array $body = [],
        ?array $reactions = null,
        ?array $socialProof = null,
        ?array $attachedCard = null,
        array $permissions = []
    ): array {
        if (self::activityClass($row) !== 'personal') {
            throw new \InvalidArgumentException('Personal feed normalization requires confirmed personal classification.');
        }
        $module   = (string) ($row->act_module_id ?? '');
        $postKind = self::MODULE_TO_KIND[$module] ?? 'status';

        $item = [
            'id'         => 'feed_' . (int) $row->act_id,
            'post_kind'  => $postKind,
            // Module-specific FK (e.g. bcc_watch_batches.id for watch_batch,
            // bcc_onchain_claims.id for page_claim, wp_posts.ID for status,
            // 0 for system events). Used by hydrators (server-side) and
            // for stable client-side react keys; the frontend treats it
            // as opaque.
            'external_id' => (int) $row->act_external_id,
            'posted_at'  => self::toIso8601((string) ($row->act_time ?? '')),
            'scope_tags' => self::deriveScopeTags($postKind, (string) ($row->act_access ?? '')),
            'author'     => $author,
            'body'       => $body,
            // Reactions are grammar-aware (api-contract-v1.md §2.11):
            // every block carries kind_grammar + counts keyed by the
            // grammar's kinds. ReactionGrammarMap derives grammar from
            // post_kind; the hydrator (FeedRankingService) populates
            // the counts when it runs. When no hydrator has run, the
            // empty fallback emits the grammar-correct zero shape.
            'reactions'  => $reactions ?? ReactionGrammarMap::emptyReactionsFor($postKind),
            'permissions' => $permissions !== [] ? $permissions : self::defaultPermissions(),
            'links' => [
                'self'   => '/post/' . (int) $row->act_id,
                'author' => isset($author['handle']) ? '/u/' . $author['handle'] : '',
            ],
        ];

        if ($socialProof !== null) {
            $item['social_proof'] = $socialProof;
        }

        if ($attachedCard !== null) {
            $item['attached_card'] = $attachedCard;
        }

        return $item;
    }

    /**
     * This is an internal SQL fact, never inferred from missing metadata.
     * The independent normalizer guard also protects callers outside the
     * ordinary hydration loop. Page ownership is not personal authorship.
     *
     * @return 'personal'|'page_status'|'page_announcement'|null
     */
    public static function activityClass(object $row): ?string
    {
        $class = $row->bcc_page_class ?? null;
        $module = $row->act_module_id ?? null;
        if (!is_string($module) && !is_int($module)) {
            return null;
        }
        $module = (string) $module;
        if (!array_key_exists($module, self::MODULE_TO_KIND)) {
            return null;
        }
        if ($class === 'personal' && $module !== '207' && $module !== '208') {
            return 'personal';
        }
        if (($row->act_owner_id ?? null) !== 0 && ($row->act_owner_id ?? null) !== '0') {
            return null;
        }
        if ($class === 'page_status' && $module === '207') {
            return 'page_status';
        }
        if ($class === 'page_announcement' && $module === '208') {
            return 'page_announcement';
        }
        return null;
    }

    /**
     * A named wire projection, with no personal-author or social fallback.
     * Parts have already passed the adapter's page/content policy; validation
     * here cannot turn shared parts into actual-viewer admission evidence.
     *
     * @param array<string,mixed> $parts
     * @return array<string,mixed>|null
     */
    public static function normalizePage(object $row, array $parts, int $viewerId): ?array
    {
        $class = self::activityClass($row);
        $id = self::positiveId($row->act_id ?? null);
        $externalId = self::positiveId($row->act_external_id ?? null);
        $actorId = self::positiveId($row->act_user_id ?? null);
        $time = $row->act_time ?? null;
        if (($class !== 'page_status' && $class !== 'page_announcement') || $viewerId < 0
            || $id === null || $externalId === null || $actorId === null || !is_string($time)
            || ($row->act_status ?? null) !== 'publish'
        ) {
            return null;
        }
        $postedAt = self::toIso8601($time);
        $page = $parts['page'] ?? null;
        $by = $parts['posted_by'] ?? null;
        $body = $parts['body'] ?? null;
        $links = $parts['links'] ?? null;
        if ($postedAt === '' || !is_array($page) || !is_array($by) || !is_array($body) || !is_array($links)) {
            return null;
        }
        $pageId = self::positiveId($page['id'] ?? null);
        if ($pageId === null || ($page['card_kind'] ?? null) !== 'validator'
            || !is_string($page['name'] ?? null) || trim($page['name']) === ''
            || !is_string($page['handle'] ?? null) || trim($page['handle']) === ''
            || !is_string($page['avatar_url'] ?? null)
            || !in_array($by['role'] ?? null, ['administrator', 'representative'], true)
            || !is_string($by['role_label'] ?? null) || trim($by['role_label']) === ''
            || !array_key_exists('user', $by)
        ) {
            return null;
        }
        $user = null;
        if ($by['user'] !== null) {
            if (!is_array($by['user']) || self::positiveId($by['user']['user_id'] ?? null) !== $actorId
                || !is_string($by['user']['handle'] ?? null) || trim($by['user']['handle']) === ''
                || !is_string($by['user']['display_name'] ?? null)
                || !array_key_exists('avatar_url', $by['user'])
                || ($by['user']['avatar_url'] !== null && !is_string($by['user']['avatar_url']))
            ) {
                return null;
            }
            if ($viewerId > 0) {
                $user = ['user_id' => self::positiveId($by['user']['user_id']), 'handle' => $by['user']['handle'],
                    'display_name' => $by['user']['display_name'], 'avatar_url' => $by['user']['avatar_url']];
            }
        }
        $bodyLinks = $parts['body_links'] ?? null;
        if (!is_array($bodyLinks) || !array_is_list($bodyLinks) || count($bodyLinks) > 100) {
            return null;
        }
        $safeLinks = [];
        $seen = [];
        foreach ($bodyLinks as $link) {
            if (!is_array($link) || !is_string($link['url'] ?? null) || strlen($link['url']) > 2048
                || preg_match('~^https?://[^\s<>"\x00-\x1f]+$~iD', $link['url']) !== 1
                || !is_string(parse_url($link['url'], PHP_URL_HOST))
                || !is_bool($link['interstitial'] ?? null) || isset($seen[$link['url']])
            ) {
                return null;
            }
            $seen[$link['url']] = true;
            $safeLinks[] = ['url' => $link['url'], 'interstitial' => $viewerId === 0 || $link['interstitial']];
        }
        $self = $links['self'] ?? null;
        if (!is_string($self)) {
            return null;
        }
        if ($class === 'page_status') {
            if (!is_string($body['text'] ?? null) || preg_match('~^/post/(?:[A-Za-z]{8}|[1-9][0-9]*)$~D', $self) !== 1) {
                return null;
            }
            $wireBody = ['text' => $body['text']];
            $postKind = 'status';
        } else {
            if (!is_string($body['title'] ?? null) || !is_string($body['summary'] ?? null)
                || !is_string($body['published_at'] ?? null)
                || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D', $body['published_at']) !== 1
                || ($publishedTime = strtotime($body['published_at'])) === false
                || gmdate('Y-m-d\TH:i:s\Z', $publishedTime) !== $body['published_at']
                || $self !== '/v/' . $page['handle'] . '/a/' . $externalId
            ) {
                return null;
            }
            $wireBody = ['title' => $body['title'], 'summary' => $body['summary'], 'published_at' => $body['published_at']];
            $postKind = 'announcement';
        }
        return ['id' => 'feed_' . $id, 'external_id' => $externalId, 'posted_at' => $postedAt,
            'post_kind' => $postKind, 'scope_tags' => ['for_you'], 'author_kind' => 'page',
            'page' => ['id' => $pageId, 'card_kind' => 'validator', 'name' => $page['name'],
                'handle' => $page['handle'], 'avatar_url' => $page['avatar_url']],
            'posted_by' => ['user' => $user, 'role' => $by['role'], 'role_label' => $by['role_label']],
            'body_links' => $safeLinks, 'body' => $wireBody,
            'reactions' => ReactionGrammarMap::emptyReactionsFor($postKind),
            'permissions' => self::defaultPermissions(), 'links' => ['self' => $self]];
    }

    private static function positiveId(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }
        if (!is_string($value) || preg_match('/^[1-9][0-9]*$/D', $value) !== 1) {
            return null;
        }
        $id = (int) $value;
        return $id > 0 && (string) $id === $value ? $id : null;
    }

    /**
     * Pulls scope eligibility per §N6:
     *   for_you  — every non-system post is eligible.
     *   following — every non-system post (filtering to viewer's network is the service's job, not the normalizer's).
     *   signals  — only signal post-kinds.
     *
     * @return list<string>
     */
    private static function deriveScopeTags(string $postKind, string $access): array
    {
        if ($postKind === 'signal') {
            return ['for_you', 'signals'];
        }
        return ['for_you', 'following'];
    }

    private static function toIso8601(string $mysqlDatetime): string
    {
        if ($mysqlDatetime === '' || $mysqlDatetime === '0000-00-00 00:00:00') {
            return '';
        }
        // PeepSo stores act_time as MySQL DATETIME in UTC.
        $ts = strtotime($mysqlDatetime . ' UTC');
        return $ts ? gmdate('Y-m-d\TH:i:s\Z', $ts) : '';
    }

    /** @return array<string, array{allowed: bool, unlock_hint: ?string}> */
    private static function defaultPermissions(): array
    {
        // can_report is the only real feed-action gate today —
        // FeedRankingService::hydrateViewerPermissions overrides it per
        // viewer (authed + not-the-author) and ReportButton reads it; the
        // conservative false here is the fallback for any normalize() path
        // that doesn't hydrate. can_react / can_reply / can_share were
        // removed (2026-06-11): never overridden per viewer, never read by
        // the frontend, share has no feature, and react/reply shipped
        // `false` while both actually work — a documented-but-unbacked
        // trap. Re-add a gate here only when the action is real AND a
        // consumer reads it.
        return [
            'can_report' => ['allowed' => false, 'unlock_hint' => null],
        ];
    }
}
