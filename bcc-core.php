<?php
/**
 * Plugin Name: Blue Collar Crypto – Core
 * Description: Shared infrastructure for the BCC plugin ecosystem: permissions, PeepSo adapter, DB helpers, caching, logging, and utilities. Production requires a persistent object cache (Redis/Memcached) for rate limiting and API budget enforcement.
 * Version:     1.2.18
 * Author:      Blue Collar Labs LLC
 * Text Domain: bcc-core
 * Requires at least: 5.8
 * Requires PHP: 8.0
 * GitHub Plugin URI: https://github.com/simontx1983/bcc-core
 * Primary Branch: main
 */

if (!defined('ABSPATH')) {
    exit;
}

// ── Extension Check ─────────────────────────────────────────────
// GMP must be checked BEFORE defining BCC_CORE_VERSION so downstream
// plugins that gate on defined('BCC_CORE_VERSION') correctly see core
// as unavailable when the autoloader cannot load.

if (!extension_loaded('gmp')) {
    add_action('admin_notices', function () {
        echo '<div class="notice notice-error"><p>';
        echo esc_html__('Blue Collar Crypto – Core requires the GMP PHP extension. Please enable it in your php.ini.', 'bcc-core');
        echo '</p></div>';
    });
    return;
}

// ── Composer Autoloader ──────────────────────────────────────────

if (file_exists(__DIR__ . '/vendor/autoload.php')) {
    require_once __DIR__ . '/vendor/autoload.php';
}

// ── Constants (defined only after core is fully functional) ──────

define('BCC_CORE_VERSION', '1.2.18');
define('BCC_CORE_PATH', plugin_dir_path(__FILE__));
define('BCC_CORE_URL', plugin_dir_url(__FILE__));

// ── Meta-cache read guard (F-459) ───────────────────────────────
// ⚠ REGISTERED HERE, at file scope immediately after the autoloader,
// deliberately: WordPress primes post and user meta very early (a
// `_prime_post_caches()` during a query, an autoloaded option read), and a
// guard that only attaches on `init` would miss exactly the batch priming
// this protects.
//
// WHAT IT GUARANTEES. A post- or user-meta read is VERIFIED before its
// result is cached: the read goes through ProbesReads, and a read that
// cannot be trusted caches NOTHING, so the next request reads again rather
// than being served a remembered answer. On a healthy database there is no
// behaviour change — one query, the same cache contents, the same return
// value.
//
// ⚠ Containment, not closure: the request the failure happened in still
// reads the meta as absent. What this removes is the PERSISTENCE. Gates that
// must refuse consume \BCC\Core\Meta\MetaReadHealth — F-460 / F-461.
//
// GUARDED, because the autoloader above is itself conditional
// (`file_exists`). An unguarded static call here would turn a missing
// vendor/ from a degraded plugin into a FATAL that takes the site down
// -- which is why the registrations further down pass `::class` into
// add_action rather than calling anything immediately.
if (class_exists(\BCC\Core\Meta\MetaCacheGuard::class)) {
    \BCC\Core\Meta\MetaCacheGuard::register();
}

// ── Rate-limiter readiness enforcement ──────────────────────────
// BCC requires a safe rate-limiter backend — either the trust-engine's
// atomic RateLimiter OR a persistent object cache (Redis / Memcached).
// Throttle::isReady() is the single source of truth; Throttle::allow()
// FAILS CLOSED (denies every action) when isReady() returns false so a
// missing backend cannot silently disengage abuse protection.
//
// This notice runs late on plugins_loaded so all BCC plugins — including
// bcc-trust, which provides the preferred RateLimiter class —
// have had a chance to register before we probe the environment.

add_action('plugins_loaded', function (): void {
    if (\BCC\Core\Security\Throttle::isReady()) {
        return;
    }

    // Log once per request so the problem shows up in whatever log
    // aggregation the operator uses, not just the admin UI.
    if (class_exists('\\BCC\\Core\\Log\\Logger')) {
        \BCC\Core\Log\Logger::error(
            '[bcc-core] Rate limiter NOT ready — denying all throttled actions. ' .
            'Install Redis / Memcached or activate bcc-trust (RateLimiter).'
        );
    }
}, 100);

add_action('admin_notices', function () {
    if (\BCC\Core\Security\Throttle::isReady()) {
        return;
    }
    // Blocking red notice — intentionally not dismissible. The deny-all
    // fail-closed behaviour in Throttle::allow means EVERY rate-limited
    // action (disputes, voting, wallet verification, report-user, etc.)
    // is returning 429 until the operator provisions a backend.
    printf(
        '<div class="notice notice-error"><p><strong>%s</strong> %s</p></div>',
        esc_html('Blue Collar Crypto — Rate limiter offline:'),
        esc_html(
            'BCC requires Redis or a persistent object cache for safe rate limiting. '
            . 'No backend is currently available, so all throttled actions (disputes, voting, '
            . 'wallet verification, user reports) are being DENIED by default. Install Redis / '
            . 'Memcached or activate bcc-trust to restore service.'
        )
    );
});

// ── ServiceLocator freeze ───────────────────────────────────────
// After all plugins have loaded, freeze the ServiceLocator cache so
// late-registered filters cannot replace already-resolved services.

add_action('plugins_loaded', [\BCC\Core\ServiceLocator::class, 'freeze'], PHP_INT_MAX);

// WP-CLI only: the one-time clean-up of pictures stored before uploads were
// cleaned. Nothing else reaches it (no route, cron, migration or admin page).
if (defined('WP_CLI') && WP_CLI) {
    \WP_CLI::add_command('bcc-core clean-images', \BCC\Core\CLI\CleanStoredImagesCommand::class);
    // The same for the picture folders of members who are already gone.
    \WP_CLI::add_command('bcc-core clean-orphans', \BCC\Core\CLI\CleanOrphanedFoldersCommand::class);
    // Empties the network address column of posts, comments and messages.
    \WP_CLI::add_command('bcc-core clear-post-addresses', \BCC\Core\CLI\ClearPostAddressesCommand::class);
    // Counts our own log files past their end date and switches their clean-up on.
    \WP_CLI::add_command('bcc-core log-files', \BCC\Core\CLI\LogFilesCommand::class);
}

// A member's picture folder goes with the member. WordPress has already removed the
// account when this fires; MemberFolders refuses unless that is proven, and never
// follows a link or leaves the users folder.
add_action('deleted_user', static function ($userId): void {
    $result = \BCC\Core\Media\MemberFolders::removeFor((int) $userId);
    if (
        in_array($result['status'], [\BCC\Core\Media\MemberFileRemover::REFUSED, \BCC\Core\Media\MemberFileRemover::FAILED], true)
        && class_exists(\BCC\Core\Log\Logger::class)
    ) {
        \BCC\Core\Log\Logger::warning('[bcc-core] a deleted member\'s picture folder was not removed', [
            'user_id' => (int) $userId,
            'status'  => $result['status'],
        ]);
    }
});

// Their follow rows go too, on both sides (PeepSo keeps them). At 20, after the
// plugins that find something of their own through these rows (default, 10).
add_action('deleted_user', [\BCC\Core\PeepSo\PeepSoMemberEraser::class, 'onDeletedUser'], 20);

// ── Logger secret pre-seed ──────────────────────────────────────
// Logger::ensureInit() writes `bcc_log_file_secret` to wp_options on the
// first log call.  If that first call happens inside a transaction that
// subsequently rolls back (e.g. Logger::error from a catch block inside
// TransactionManager::run), the secret write is rolled back with it and
// the randomized log filename changes across requests.  Pre-seed at
// activation so the option exists before any transactional code runs.
register_activation_hook(__FILE__, function () {
    if (!get_option('bcc_log_file_secret')) {
        add_option('bcc_log_file_secret', bin2hex(random_bytes(16)), '', false);
    }
});

// ── Environment banner (Operator OS v1 Phase 1) ────────────────
// Shows a colored banner on every wp-admin page identifying the
// environment (prod/staging/dev), so an operator cannot confuse
// envs while performing a destructive action. Reads BCC_ENV from
// wp-config.php.
\BCC\Core\Admin\EnvBanner::register();

// ── PeepSo version lock (F-176) ─────────────────────────────────
// Read-only: an admin notice + Site Health test when PeepSo core and an
// active add-on differ in the segments PeepSo's version lock compares
// (the add-on then silently registers nothing on web requests).
\BCC\Core\Admin\PeepSoVersionLockNotice::register();

// ── Shared admin look + menu layout ─────────────────────────────
// AdminTheme: one light "paper" stylesheet + body.bcc-admin on every
// ?page=bcc-* screen. AdminMenu: three top-level menus (Moderation /
// On-Chain / System) and the BCC_DEV_TOOLS gate that hides the
// Developer group from the menu (pages stay reachable by URL).
\BCC\Core\Admin\AdminTheme::register();
\BCC\Core\Admin\AdminMenu::register();
// Other plugins' notices (upsells, update nags) are dropped on BCC screens
// only; BCC's own notices stay, every other wp-admin screen is untouched.
\BCC\Core\Admin\ForeignNoticeFilter::register();

// ── System Health admin page (Operator OS v1 Phase 2) ──────────
// wp-admin renderer for /bcc/v1/system/health so operators don't
// have to curl the JSON. Top-level menu "BCC System" → "Health".
\BCC\Core\Admin\SystemHealthPage::register();

// ── Cron admin page (Operator OS v1 Phase 2) ──────────────────
// wp-admin renderer for the cron-system state + drift detector for
// the V2-NFT cron-drift class. Sub-menu under "BCC System" → "Cron".
\BCC\Core\Admin\CronPage::register();

// bcc-core's own canonical cron hook (rate-limiter cleanup). Other
// bcc-* plugins contribute their own via the bcc_expected_cron_hooks
// filter at boot.
add_filter('bcc_expected_cron_hooks', function (array $hooks): array {
    $hooks['bcc_core_rl_cleanup'] = [
        'interval'    => 'bcc_thirty_minutes',
        'source'      => 'bcc-core',
        'description' => 'Rate-limiter wp_options + transient cleanup',
    ];
    $hooks['bcc_core_degradation_alert_check'] = [
        'interval'    => 'bcc_thirty_minutes',
        'source'      => 'bcc-core',
        'description' => 'Degradation alerter — pushes mail/webhook when a subsystem stays degraded',
    ];
    return $hooks;
});

// ── API Keys status admin page (Operator OS v1 Phase 2) ─────────
// wp-admin renderer for the secret/API-key inventory. STATUS ONLY —
// never editable, never raw values. Sub-menu under "BCC System" →
// "API Keys".
\BCC\Core\Admin\ApiKeysPage::register();

// ── Developer admin page (Operator OS v1 Phase 3) ───────────────
// Engineer-grade internals — filter-based panel registry. Each
// plugin contributes its own panel via apply_filters(
// 'bcc_developer_panels', []). Sub-menu under "BCC System" →
// "Developer".
\BCC\Core\Admin\DeveloperPage::register();

// ── Hide WP defaults (two-engineer audit follow-up) ─────────────
// Removes Posts / Comments / Media / WP Pages CPT / Appearance and
// the Reading / Discussion / Permalinks / Writing Settings
// sub-pages — BCC is headless, none of these are used. Filter
// hooks (bcc_hide_wp_defaults_enabled / *_menus / *_settings_sub)
// expose the behavior to operators who want to opt back in.
\BCC\Core\Admin\HideWpDefaults::register();

// bcc-core's own secret: the shared challenge for the internal
// Polkadot signature verifier route (called by
// PolkadotSignatureVerifier → bcc-frontend /api/internal/verify-
// wallet-signature). Missing = Polkadot wallet-link broken.
add_filter('bcc_api_keys_inventory', function (array $inventory): array {
    $inventory['BCC_INTERNAL_VERIFY_SECRET'] = [
        'source'      => 'bcc-core',
        'severity'    => 'critical',
        'description' => 'Internal-route shared challenge for Polkadot signature verifier (PolkadotSignatureVerifier → Next.js verify route).',
    ];
    return $inventory;
});

// ── Cross-plugin suspension cache invalidation ─────────────────
// Trust-engine fires `bcc_user_suspension_changed` when a user's
// suspension status changes. This ensures Permissions picks it up
// immediately instead of waiting for the 60-second cache TTL.
\BCC\Core\Permissions\Permissions::registerHooks();

// ── Non-open group cache invalidation ──────────────────────────
// PeepSoGroupRepository::getNonOpenGroupIdsStrict() is the group deny
// list (the F-23 syndication gate on the global, hot and tag feeds, and
// bcc-trust's report and blog gates). The list is
// cached via the §5 generation-counter pattern; any write to a
// group's `peepso_group_privacy` post-meta must bump the generation
// so the next read recomputes. Bound to all three meta-write hooks
// (added / updated / deleted) for defense-in-depth — PeepSo's
// privacy-toggle path uses `update_post_meta` which fires either
// `added_post_meta` (first write) or `updated_post_meta`
// (subsequent), and a privacy-row deletion (rare, but possible via
// admin tools) leaves the group as "no row = open" so the cache
// must drop it from the non-open list.
// The cached public trending ranking (PeepSoHashtagRepository, F-168)
// counts only posts anyone can see, which depends on that same non-open
// set, so it is dropped on the same writes rather than serving a ranking
// that still counts a now-hidden group's posts for up to its TTL.
// The list also holds every group that is not published, whatever its kind,
// so a group entering or leaving `publish` drops it too
// (PeepSoGroupRepository::bustOnGroupStatusChange, bound to
// `transition_post_status` below). A `_bcc_group_kind` write still drops it;
// the kind no longer decides what is on it.
// First positional arg differs across the three actions (int meta_id
// for added/updated, list<string> meta_ids for deleted). We don't read
// it, so leave it untyped on the closure signature.
$bccBustNonOpenGroupCache = static function ($_metaIdOrIds, $_objectId, $metaKey): void {
    if (is_string($metaKey) && ($metaKey === 'peepso_group_privacy' || $metaKey === '_bcc_group_kind')) {
        \BCC\Core\Repositories\PeepSoGroupRepository::bustNonOpenGroupIdsCache();
        \BCC\Core\Repositories\PeepSoHashtagRepository::bustPublicTrendingCache();
    }
};
// ── F-542: the orphaned-post repair retry ───────────────────────────
//
// ⚠ Bound unconditionally, not behind a PeepSo check. The repair exists for
// the case where things are already failing, and a hook that is only
// registered when the world looks healthy is not there when it is needed.
// OrphanedPostRepair::retry() re-checks before it does anything.
//
// ⚠ Args bind BY INDEX (both Action Scheduler and wp_schedule_single_event),
// so the callback takes ($postId, $attempt, $target) positionally and
// defaults all three. A trash job carries two args and a draft job three
// (F-615 follow-up); a job queued before the draft target existed has two,
// so it keeps the trash target.
add_action(
    \BCC\Core\PeepSo\OrphanedPostRepair::RETRY_HOOK,
    [\BCC\Core\PeepSo\OrphanedPostRepair::class, 'retry'],
    10,
    3
);

add_action('added_post_meta',   $bccBustNonOpenGroupCache, 10, 3);
add_action('updated_post_meta', $bccBustNonOpenGroupCache, 10, 3);
add_action('deleted_post_meta', $bccBustNonOpenGroupCache, 10, 3);
add_action('transition_post_status', [\BCC\Core\Repositories\PeepSoGroupRepository::class, 'bustOnGroupStatusChange'], 10, 3);
// The trending ranking follows what a signed-out reader's feeds show, so it
// is dropped when staff hide or restore a post, suspend a member, or keep an
// account off public surfaces. A member hiding or showing their own profile
// does not drop it for everybody: that follows with the next recount, up to
// 15 minutes later (PUBLIC_CACHE_TTL plus STALE_GRACE). The endpoint's answer
// may be cached for 5 minutes more, in every case.
add_action('bcc_trust_activity_visibility_changed', [\BCC\Core\Repositories\PeepSoHashtagRepository::class, 'bustPublicTrendingCache'], 10, 0);
add_action('bcc_user_suspension_changed', [\BCC\Core\Repositories\PeepSoHashtagRepository::class, 'bustPublicTrendingCache'], 10, 0);
add_action('bcc_public_exclusion_changed', [\BCC\Core\Repositories\PeepSoHashtagRepository::class, 'bustPublicTrendingCache'], 10, 0);

// ── PeepSo media (avatar/cover) cache invalidation ─────────────
// PeepSoMediaCache caches resolved avatar + cover-photo URLs (each costs
// a per-user peepso_users SELECT + file_exists stat via PeepSoUser, plus
// a lazy usr_avatar_custom write). PeepSo writes `peepso_avatar_hash` /
// `peepso_cover_hash` via update_user_meta on change, and
// `peepso_use_gravatar` toggles the avatar branch — so bust that user's
// entries whenever any of those keys is added/updated/deleted. Staleness
// is cosmetic (a stale URL 404s to the monogram / default cover), so a
// missed path is backstopped by the cache TTL. Mirrors the non-open-group
// bust above. (Relocated from bcc-trust so the bcc-core activity feed can
// share the same cache — bcc-trust depends on bcc-core, not vice versa.)
$bccBustPeepSoMediaCache = static function ($_metaIdOrIds, $objectId, $metaKey): void {
    if (is_string($metaKey)
        && \BCC\Core\PeepSo\PeepSoMediaCache::isBustMetaKey($metaKey)
    ) {
        \BCC\Core\PeepSo\PeepSoMediaCache::bust((int) $objectId);
    }
};
add_action('added_user_meta',   $bccBustPeepSoMediaCache, 10, 3);
add_action('updated_user_meta', $bccBustPeepSoMediaCache, 10, 3);
add_action('deleted_user_meta', $bccBustPeepSoMediaCache, 10, 3);

// ┌─ LEGACY OPTION SWEEP — REMOVED 2026-11-11, DO NOT REINTRODUCE ──────┐
// │ An `init` hook used to delete every wp_options row whose name began
// │ with `bcc_disputes_`, `bcc_onchain_` or `bcc_signals_` (plus their
// │ `_transient_` and `_transient_timeout_` twins), gated on the one-shot
// │ sentinel `bcc_core_legacy_cleanup_v1`. Its stated premise was:
// │
// │     "Only prefixes that were owned by the DELETED plugins are
// │      listed here."
// │
// │ ⚠⚠ THAT WAS FALSE FOR ALL THREE PREFIXES. bcc-disputes and
// │ bcc-onchain-signals were MERGED INTO bcc-trust, not deleted, and the
// │ merged code KEPT THE OLD OPTION AND TRANSIENT PREFIXES. They never
// │ became dead; they changed owner. Measured against bcc-trust:
// │
// │   bcc_disputes_   7 live keys — auto_resolve_last_{run,success,
// │                   failure}, reconcile_last_{run,success},
// │                   constraint_missing, admin_notified_missing
// │   bcc_onchain_    OnchainCircuitBreaker writes
// │                   `bcc_onchain_last_success_<chainId>`, SignalFetcher
// │                   reads it; plus indexer_stats, enrichment_stats,
// │                   refresh_offset
// │   bcc_signals_    SignalRepository's per-user transient
// │                   `bcc_signals_u<userId>`
// │
// │ So the sweep would have deleted cron health timestamps, the breaker's
// │ per-chain success markers, a schema-integrity warning flag together
// │ with its already-notified guard, the refresh cursor, and every user's
// │ signal cache.
// │
// │ ⚠ IT ESCAPED BY TIMING, NOT BY DESIGN. A read-only check of the
// │ recorded sentinel confirmed the sweep had already run once and
// │ removed nothing, so nothing needed restoring — it ran before any of
// │ those keys existed and then made itself inert. The keys exist now. A
// │ fresh install, or anything clearing the sentinel, would have hit all
// │ of them. "It removed nothing, so it was harmless" is the wrong lesson:
// │ the outcome was a property of WHEN it ran, not of the code.
// │
// │ ⚠ `OptionCleanupRepository::deleteByPrefix()` is NOT at fault and is
// │ kept. It deletes every key under the prefix, so it would have matched
// │ every key above. It did what it was told; the prefix list was the
// │ defect. (It was a `[prefix, prefix.'~')` range then, which under a
// │ unicode collation actually missed most keys — `~` sorts below digits
// │ and letters there. It is a prefix LIKE since F-126. Missing keys by
// │ accident is not a safety property either.)
// │
// │ ⭐ THE RULE, enforced by OptionSweepGuardTest: a sweep of anything
// │ under `bcc_` must name EXACT KEYS, never a prefix. A prefix cannot
// │ express "dead" here, because two of the three families are generated
// │ per chain and per user — no literal keep-list could enumerate them,
// │ and a new key would be swept again by a guard that looked like it
// │ prevented exactly this.
// │
// │ One exception: RateLimitRowCleanup takes bcc-trust's named counters
// │ (`bcc_trust_coord_`) by prefix, because it also asks the VALUE to be
// │ an expired counter. Nothing goes by its name alone.
// │
// │ The sentinel option is deliberately LEFT IN PLACE on existing
// │ installs: with this code gone it is inert, and deleting it would be a
// │ write for no benefit.
// │
// │ ⚠ SCOPE OF THE GUARD: OptionSweepGuardTest scans THIS REPOSITORY only.
// │ It cannot see a prefix sweep added in bcc-trust or anywhere else that
// │ calls into this class — which is the same cross-repo blind spot that
// │ let a bcc-trust test reflect on a private static here and break when
// │ it was removed. A sweep written on the other side needs its own
// │ guard there.
// └─────────────────────────────────────────────────────────────┘

// ── Rate-limit row cleanup ──────────────────────────────────────
// bcc-trust's RateLimiter (and Throttle's removed DB fallback) write rows to
// wp_options that never auto-expire. This cron garbage-collects the expired
// ones in bounded batches to avoid table-locking. The drain itself, and why it
// selects by prefix LIKE rather than a '~' range (F-126: the range deleted
// nothing), is in RateLimitRowCleanup.

add_action('bcc_core_rl_cleanup', function () {
    // Advisory lock prevents overlapping runs when WP-Cron fires
    // multiple times (duplicate spawns, external cron + wp-cron race).
    if (!\BCC\Core\DB\AdvisoryLock::acquire('bcc_core_rl_cleanup', 0)) {
        return;
    }

    try {
        $result = \BCC\Core\Cron\RateLimitRowCleanup::run();

        foreach ($result['failed'] as $prefix) {
            \BCC\Core\Log\Logger::error('[bcc-core] rl_cleanup DELETE failed', [
                'prefix' => $prefix,
                'error'  => \BCC\Core\Repositories\OptionCleanupRepository::lastError(),
            ]);
        }

        if ($result['deleted'] > 0 || $result['backlog']) {
            \BCC\Core\Log\Logger::info('[bcc-core] rl_cleanup', [
                'deleted' => $result['deleted'],
                'backlog' => $result['backlog'],
            ]);
        }
    } finally {
        \BCC\Core\DB\AdvisoryLock::release('bcc_core_rl_cleanup');
    }
});

// Our own log files past their end date, in the same run. Off until it is
// switched on with `wp bcc-core log-files`.
add_action('bcc_core_rl_cleanup', static function (): void {
    \BCC\Core\Log\LogFileRetention::run();
}, 20, 0);

add_filter('cron_schedules', function (array $schedules): array {
    if (!isset($schedules['bcc_thirty_minutes'])) {
        $schedules['bcc_thirty_minutes'] = [
            'interval' => 1800,
            'display'  => 'Every 30 Minutes (BCC RL Cleanup)',
        ];
    }
    return $schedules;
});

add_action('init', function () {
    // Run every 30 minutes — prevents row accumulation during traffic spikes.
    if (!wp_next_scheduled('bcc_core_rl_cleanup')) {
        wp_schedule_event(time(), 'bcc_thirty_minutes', 'bcc_core_rl_cleanup');
    }
    // Degradation alerting: turns the pull-only DegradationMetrics surface into
    // a push alert when a subsystem stays degraded. Self-heals on updates that
    // skip a reactivation (same posture as the cleanup cron above).
    if (!wp_next_scheduled(\BCC\Core\Observability\DegradationAlerter::CRON_HOOK)) {
        wp_schedule_event(time(), 'bcc_thirty_minutes', \BCC\Core\Observability\DegradationAlerter::CRON_HOOK);
    }
}, 99);

add_action(
    \BCC\Core\Observability\DegradationAlerter::CRON_HOOK,
    [\BCC\Core\Observability\DegradationAlerter::class, 'evaluate']
);

// ── Headless REST origin ───────────────────────────────────────
// This install runs the headless split: WP_SITEURL is the WordPress
// origin (cms.*), while WP_HOME is the public front door served by
// the Next.js app. WordPress builds rest_url() from home_url(), not
// site_url(), so every REST URL it generates points at the frontend
// — where no REST route exists. That silently breaks:
//
//   - the /wp-json index and the <head> discovery link;
//   - wp-admin's own REST calls (the block editor, site health),
//     which would otherwise go cross-origin to the Next.js app;
//   - every callback URL derived from rest_url() — X
//     (XOAuthService.php:33), GitHub (GitHubOAuthService.php:37) and
//     the Helius webhook (HeliusWebhookEndpoint.php:88-91).
//
// Rebase the origin onto site_url(). Deliberately a no-op when the
// two already match, so local dev and any non-split install are
// untouched — this needs no environment gate.
//
// Note: the callbacks above are baked into third-party dashboards at
// registration time, so this filter fixes what WP *generates* going
// forward; already-registered callbacks must still be re-issued.
//
// The rule itself lives in HeadlessOrigin — PeepSo media URLs need the
// identical rebase (PeepSoMediaCache), so it is shared rather than
// duplicated (§11).
// Safe redirects also need the WordPress host when home_url() points at
// the frontend. Register at plugin load so admin-post handlers retain
// their destination page and query arguments.
add_filter('allowed_redirect_hosts', [\BCC\Core\Support\HeadlessOrigin::class, 'allowWordPressRedirectHost']);

add_filter('rest_url', static function ($url) {
    return is_string($url)
        ? \BCC\Core\Support\HeadlessOrigin::toWordPress($url)
        : $url;
}, 10, 1);

// PeepSo's AJAX self-test uses the public home URL. Route that exact probe
// through WordPress HTTP to the WordPress base URL before PeepSo's init.
add_filter(
    'pre_http_request',
    [\BCC\Core\Support\HeadlessOrigin::class, 'routePeepSoHealthCheck'],
    10,
    3
);

// PeepSo fetches its product catalogue from peepso.com on `init`, blocking
// for up to 10 s, once an hour in whichever requests come first. Nothing
// reads the result, so outside wp-admin that one GET is answered locally;
// wp-admin still reaches peepso.com. See PeepSoCatalogueGate.
add_filter(
    'pre_http_request',
    [\BCC\Core\PeepSo\PeepSoCatalogueGate::class, 'answerOutsideAdmin'],
    10,
    3
);

// Posts, comments and private messages are stored without the sender's
// network address. PeepSo's limit on failed sign-ins still gets it.
add_filter('peepso_get_ip_address', [\BCC\Core\PeepSo\PeepSoStoredAddress::class, 'keepForSignInOnly']);

// ── System health filter contributors ──────────────────────────
// Phase 3 of the post-stabilization observability initiative
// (2026-05-09). Each plugin contributes a top-level block via
// `add_filter('bcc_system_health', ...)`. bcc-core contributes:
//   - throttle: full Throttle::health() snapshot (richer than the
//     inline `cache.rate_limiter_degraded` flag the endpoint already
//     surfaces — adds backend kind + last_success_ts + readiness).
//   - degradation_metrics: aggregated current+previous-hour counters
//     for every subsystem instrumented via DegradationMetrics. The
//     `any_active` boolean is the single-bit triage signal.
//
// The canonical-subsystem list lives here (in bcc-core) and is the
// single discoverable place where "what subsystems get summarized in
// /system/health?" is answered. New subsystems wired into
// DegradationMetrics in any plugin should add their (subsystem, events)
// tuple to this map AND record themselves in the
// docs/pattern-registry.md Observability section.

add_filter('bcc_system_health', function (array $health): array {
    $health['throttle'] = \BCC\Core\Security\Throttle::health();

    $health['degradation_metrics'] = \BCC\Core\Observability\DegradationMetrics::healthSnapshot([
        // bcc-core subsystems
        'throttle'                 => ['activation'],
        // null_trust_read keeps per-method events because the security
        // posture differs: is_suspended + lock_active_vote_for_dispute
        // are fail-closed (deny access); other methods are fail-open
        // empty (UX degraded but not blocking). Operators triage them
        // differently.
        'null_trust_read'          => [
            'activation',
            'is_suspended',
            'lock_active_vote_for_dispute',
        ],
        // Other NullServices use a single `activation` event per service.
        // The "is this NullService active?" signal is the operationally
        // useful one; per-method breakdown is recoverable from logs if
        // needed. All 10 below activate when bcc-trust is not bound.
        'null_dispute_adjudication' => ['activation'],
        'null_score_read'           => ['activation'],
        'null_score_contributor'    => ['activation'],
        'null_page_owner'           => ['activation'],
        'null_wallet_link_read'     => ['activation'],
        'null_wallet_link_write'    => ['activation'],
        'null_wallet_signal_write'  => ['activation'],
        'null_onchain_data_read'    => ['activation'],
        'null_trending_data'        => ['activation'],
        'null_validator_chain_read' => ['activation'],
        // (NullRecalcQueueRead intentionally not instrumented — its
        // null-return is already detected by the inline health endpoint
        // as `recalcSource: 'unavailable'`.)
        // peepso_absence — every BCC writer/repo on the PeepSo boundary
        // contributes a unique event so admins see exactly which surface
        // is silently no-opping. Phase 1.5 (2026-05-09) expanded this to
        // cover all 18 V-11 guards across bcc-core/src/PeepSo/* +
        // bcc-core/src/Repositories/PeepSoMessageRepository.
        'peepso_absence'       => [
            'status_writer_create',
            'comment_writer_add',
            'gif_writer_create',
            'photo_writer_create',
            'follow_writer_follow',
            'follow_writer_unfollow',
            'group_writer_join',
            'group_writer_leave',
            'group_writer_transfer',
            'group_writer_create',  // createPlainGroup (recorded since V1.6, never registered)
            'group_writer_pending', // the eight F-272 request/invite doors
            'notification_writer_send',
            'reaction_writer_set',
            'reaction_writer_remove',
            'message_writer_send_new',
            'message_writer_send_in_conversation',
            'message_repo_unread_count',
            'message_repo_is_participant',
            'message_repo_root_conversation_id',
            'message_repo_participants',
            'message_repo_mark_viewed',
            // F-542 — the guard's destroy could not be confirmed, so a
            // best-effort trash ran and a bounded retry was queued.
            'orphan_repair_unconfirmed',
            // F-542 — that bounded retry gave up with the post still
            // unconfirmed. Sustained activation means orphaned group posts
            // are accumulating: treat as an incident, not noise.
            'orphan_repair_abandoned',
        ],
        // bcc-search subsystems
        'search_lkg'           => ['served', 'unavailable_503'],
        // search_ft_index — an FT-eligible query (≥3 chars) hit the
        // title-prefix LIKE fallback because the FULLTEXT index is not
        // installed. Content/category-name matching is silently absent
        // for these queries; sustained activation means the hourly
        // self-heal cron isn't landing the index — rebuild it from
        // BCC System → Developer → Search Index.
        'search_ft_index'      => ['title_only_fallback'],
        // search_trust — search was served WITHOUT trust enrichment (the
        // score-read service is the NullObject — bcc-trust unbound): ranking
        // is text-only and the impersonation guard has nothing to compare. The response is tagged
        // system_degraded and cached only briefly (never as last-known-good).
        // Sustained activation = bcc-trust unbound or its read model failing.
        'search_trust'         => ['enrichment_unavailable'],
        // bcc-trust subsystems
        'read_model_fallback'  => ['legacy_aggregation'],
        // contribution_recovery — the daily "Trust Recovery Through
        // Contribution" evaluator. A per-user failure is isolated (the
        // batch continues) and recorded here; sustained activation means
        // the recovery sweep is silently skipping users, so the
        // caution/risky cohort stops climbing back even when they
        // contribute. Investigate the evaluator + its read repos.
        'contribution_recovery' => ['user_eval_failed'],
        // attestation_synthesis — folds vouch/stand_behind attestations into
        // the trust score (Slice E). `event_recompute_failed` = a per-event
        // recompute (on cast/revoke/reaffirm) threw; `decay_recompute_failed`
        // = a per-target failure inside the daily decay sweep. Both are
        // isolated (the event/sweep continues). Sustained activation means
        // attestation_bonus is going stale — backing stops moving the score.
        'attestation_synthesis' => ['event_recompute_failed', 'decay_recompute_failed'],
        // elite_eligibility — the §J.12 cross-table gate on the top tier
        // (distinct backers / tenure / clean dispute record).
        // `event_recompute_failed` = the priority-20 attestation subscriber
        // threw; `dispute_recompute_failed` = the dispute-resolved subscriber
        // threw; `tier_celebration_failed` = the promotion notification after
        // a 0→1 flip threw. All three are isolated. Sustained activation is
        // FAIL-OPEN: a page that never gets evaluated stays grandfathered,
        // which means ungated elites — treat it as a trust-integrity alarm,
        // not a cosmetic one.
        // `schema_unavailable` = plugin code ran ahead of its schema (the
        // dbDelta race); the verdict was NOT persisted and the caller must
        // retry. Expected transiently during a deploy, never sustained.
        'elite_eligibility' => ['event_recompute_failed', 'dispute_recompute_failed', 'tier_celebration_failed', 'schema_unavailable'],
        // rank_scoring — the Rank-redesign data planes (Phase 1).
        // `tier_snapshot_failed` = the daily per-user tier-day snapshot
        // sweep threw; sustained activation means the §13.1 trust-window
        // history is developing gaps — fail-safe strict (a gap can only
        // delay a promotion, never grant one), but promotions will start
        // resolving conservatively. `login_write_failed` = a
        // RankLoginListener day-row write threw; that member's login day
        // may be missing from the time-credit / inactivity clocks.
        // `evidence_ingest_failed` (Phase 4) = a rank_events ledger
        // subscriber threw; that evidence event is missing from the
        // member's ledger until re-fired or repaired. Fail-safe strict
        // (missing evidence can only delay a promotion), but sustained
        // activation means the ledger is silently under-recording.
        // `poll_close_failed` (Phase 6) = the hourly meaningful-vote
        // poll-close sweep threw; open polls past their windows are not
        // being evaluated — disputes stall open rather than resolving
        // wrongly (fail-safe strict), but sustained activation means
        // binding outcomes and day-90 Inconclusive closes are frozen.
        'rank_scoring' => ['tier_snapshot_failed', 'login_write_failed', 'evidence_ingest_failed', 'poll_close_failed'],
        // audit_log_swallow — silent-catch read paths that are supposed
        // to be reliable, plus the WRITE path inside AuditLogger::log()
        // itself (the only swallow that §VIII.30 deliberately requires:
        // an audit-log write failure must NEVER break the mutation
        // path). Sustained activation = the audit subsystem is
        // unhealthy; admins see it via /system/health before forensic
        // queries discover the gap on incident review. Phase 1.8
        // (2026-05-11) added the two owner-lookup swallow events;
        // 2026-05-13 added the log_write_failed write-path source.
        'audit_log_swallow'    => [
            'score_mutation_before_snapshot',   // Phase 1 — ScoreMutationLogger::readCurrentScore
            'discovery_owner_verified_status',  // Phase 1.8 — PageDiscoveryService verified-badge lookup
            'log_write_failed',                 // 2026-05-13 — AuditLogger::log insert returned false
            'meta_encode_failed',               // 2026-09-01 — audit meta could not be JSON-encoded; base row still written, context lost
        ],
        // account_security_mail — bcc-trust AccountSecurityMailer wp_mail
        // failures. These are the side-channel emails that warn a user
        // their credentials / identity-bearing artifacts changed (email,
        // password, delete, wallet link/unlink). Sustained activation =
        // mail subsystem unhealthy on a security-critical surface; ops
        // should treat this as a P1 alert, not just a warning. Per
        // AccountSecurityMailer's docblock, failures here mean the user
        // who was supposed to receive a canary signal did not — the
        // audit_log row is the only remaining trail.
        'account_security_mail' => [
            'email_changed_send_failed',
            'password_changed_send_failed',
            'account_deleted_send_failed',
            'wallet_linked_send_failed',
            'wallet_unlinked_send_failed',
            'sessions_revoked_all_send_failed',     // Tier D (2026-05-16) — /auth/logout-everywhere confirmation
            'password_reset_requested_send_failed', // 2026-05-30 — /auth/forgot-password reset-link email
            'validator_owner_replaced_send_failed', // 2026-12-03 — a node-key validator owner the owner key replaced was not emailed
            'validator_team_changed_send_failed',   // The owner was not emailed about a team change.
            'sign_in_method_added_send_failed',     // The member was not emailed that a way to sign in was added to the account.
        ],
        // auth_mail — BccMailer HTML transactional email failures.
        // Used by auth flows that send signup / verification email.
        // Sustained activation = WP Mail SMTP Pro or the wp_mail stack
        // is unhealthy on a critical onboarding path; ops should treat
        // this as a P1 alert. Per BccMailer's constraints, failure here
        // means a newly registered user did not receive their verification
        // email — they can resend from /verify-email, but the root cause
        // should be investigated immediately.
        'auth_mail' => [
            'verify_email_send_failed', // 2026-06-02 — /auth/signup + /auth/resend-verification
            'welcome_email_send_failed', // 2026-06-04 — /auth/verify-email (post-confirmation)
            'step_up_email_send_failed', // 2026-11-24 — bcc-trust validator staff step-up code (the admin cannot confirm the change)
            'validator_log_mail_failed', // 2026-11-24 — bcc-trust relationship-log health alert to administrators
            'password_reset_email_send_failed', // 2026-12-15 — bcc-trust AuthMailer: the password-reset email was not delivered
            '2fa_email_send_failed',            // 2026-12-15 — bcc-trust AuthMailer: the two-factor email code was not delivered
            'degradation_alert_mail',           // 2026-12-15 — DegradationAlerter's own alert mail was not delivered
        ],
        // legacy_ajax — RETIRED 2026-11-11. Its last three events (the bcc-trust
        // UserLifecycleService sync/init AJAX handlers) were removed with their
        // handlers: no caller anywhere, admin-nonce + manage_options only.
        // cron_dispatch — soft failures from wp_schedule_single_event /
        // AsyncDispatcher::enqueueAsync on the trust async surface. A `false`
        // return from wp-cron's options-table write (or AS returning 0)
        // means the worker never fires. Most post-mutation paths have a
        // reconciliation sweep that re-enqueues (DisputeScheduler::doReconcile
        // for panelist notify, the recurring graph/recalc/stats sweeps for
        // routine work) — the event below is the surface where loss is
        // unrecoverable without manual replay:
        //   - vote_job_dispatcher: the composite `bcc_trust_async_post_vote`
        //     job that fans out to fraud analysis + trust graph + recalc +
        //     stats refresh. A miss strands all four sub-tasks for that vote.
        // Sustained nonzero activation = wp_options is unhealthy on the
        // hot mutation path — read like an incident, not a warning.
        // endorsement_fraud_analyzer — RETIRED 2026-11-24. Its only writer
        // (the endorsement fraud-analysis enqueue) was removed with the
        // Endorse→Attestation cutover (bcc-trust b4a8c6ae), so the counter
        // could never move; bcc-trust's DegradationMetricsCoreMapTest found it.
        'cron_dispatch'        => [
            'vote_job_dispatcher',
        ],
        // post_commit_task — a post-commit trust-processing STEP threw during
        // execution and was swallowed (logged, non-fatal). Distinct from
        // cron_dispatch, which is the ENQUEUE failing / worker never firing;
        // here the work ran but a step errored, so neither event is a
        // wp_options signal — read as "a swallowed trust task failed", not an
        // incident:
        //   - vote_subtask_failed: a post-vote fan-out sub-task (fraud /
        //     trust-graph / stats) threw in VoteJobDispatcher::handlePostVote.
        //     Trust-graph + stats recover via recurring sweeps; fraud analysis
        //     has none, so its failure is the one that leaves a stale bonus.
        // (dispute_backfill_failed retired with the §D5 panelist-accuracy
        // backfill — Rank Phase 6, D-7: the recorder was deleted.)
        'post_commit_task'     => [
            'vote_subtask_failed',
        ],
        // gated_group_provision — `bcc_gated_group_provision` cron
        // sweep failure modes. The sweep iterates verified collections
        // and creates a closed PeepSo group per unprovisioned one;
        // failed provisions are retried on the next tick (daily cadence),
        // so persistent activation here means the retry path is not
        // catching up. Three events cover the operationally distinct
        // failure modes:
        //   - peepso_absent: PeepSoGroup class missing entirely. Whole
        //     sweep short-circuits; daily activation = PeepSo plugin
        //     state is broken on the site (different from the per-
        //     writer `peepso_absence` subsystem because the failure
        //     surface is the SWEEP, not a writer call).
        //   - no_admin_owner: no administrator user exists to own
        //     auto-provisioned groups. Whole sweep short-circuits;
        //     persistent activation = administrative-account state
        //     is broken (rare; typically only after destructive ops).
        //   - group_create_failed: `new PeepSoGroup` returned a 0-id
        //     group OR its constructor threw. PER-COLLECTION event so
        //     the counter scales with the size of the failed batch;
        //     sustained activation = PeepSo Groups subsystem unhealthy
        //     even though the class loaded.
        'gated_group_provision' => [
            'peepso_absent',
            'no_admin_owner',
            'group_create_failed',
        ],
        // helius_dedup — Helius Solana webhook replay-protection
        // activations. Recorded inside HeliusWebhookEndpoint::handle
        // every time HeliusSeenSignaturesRepository::markSeen returns
        // false (signature already seen). The dedup itself is *working*
        // — the replay was correctly refused — but sustained nonzero
        // activation is operationally interesting:
        //   - Legitimate: Helius double-sent. Their dashboard often
        //     shows it; we just want it visible on /system/health too.
        //   - Hostile: attacker stole the auth header and is replaying
        //     known signatures (always-200 endpoint, so they can't
        //     distinguish dedup-skip from real ingest by response shape;
        //     this counter is how operators discover the attempt).
        // Distinct from the admin-panel `bcc_helius_signature_seen_total`
        // wp_options counter that drives the Helius admin tile —
        // /system/health is the canonical operator surface.
        //   - ingest_failed_unmarked: a delivery's batch ingest threw, and
        //     its just-marked signatures were successfully unmarked so
        //     Helius's redelivery can re-process (recovered — no loss).
        //   - unmark_failed: the same ingest failure but the unmark was
        //     incomplete/errored — the batch is lost and its signatures
        //     stay marked, so the resend is refused. Manual replay needed;
        //     this is the one that warrants an operator page.
        'helius_dedup'         => ['replay_skipped', 'ingest_failed_unmarked', 'unmark_failed'],
        // polkadot_verify — sr25519/ed25519/ecdsa signature verification
        // is delegated to the bcc-frontend Next.js app (PHP has no native
        // schnorrkel). Activations here mean the internal verify route
        // is unreachable, misconfigured, or returned an error response.
        // Sustained nonzero counts = Polkadot wallet linking is broken;
        // the Helius-style "always-200 + audit-log" posture does NOT
        // apply (this is an authenticated internal call, not a public
        // webhook). See PolkadotSignatureVerifier.
        'polkadot_verify'      => [
            'secret_missing',       // BCC_INTERNAL_VERIFY_SECRET not defined
            'frontend_url_missing', // BCC_FRONTEND_ORIGIN not defined
            'route_unreachable',    // network/SSRF/transport error
            'route_error_status',   // non-200 response from the route
            'route_malformed_body', // response body wasn't the expected shape
        ],
        // nft_indexer — NftEthIndexerWorker forward-progress stalls. The
        // worker walks confirmed Transfer events per clamped block range,
        // advancing wp_bcc_chain_checkpoints only over fully-read blocks.
        // On a partial drain (page budget hit before the range emptied) it
        // safe-advances to (maxBlockSeen - 1) so every block strictly below
        // the page-boundary block is durably checkpointed — guaranteeing
        // monotonic progress whenever the read pages span >= 2 blocks.
        //   - dense_block_stall: the PATHOLOGICAL edge where even the first
        //     block of the range carried more transfers than the per-tick
        //     page budget (MAX_PAGES_PER_TICK × ALCHEMY_MAX_COUNT) can read,
        //     so safe-advance would still skip an unread tail of that same
        //     block. The worker holds the checkpoint (no data loss) and
        //     bumps this counter. Sustained activation = a chain is wedged
        //     on a dense block and cannot make forward progress within the
        //     current page budget; operator must raise MAX_PAGES_PER_TICK /
        //     narrow BLOCKS_PER_TICK for that chain or investigate the
        //     contract.
        //     REALITY CHECK (2026-07-02 incident): the fetch is the CHAIN-
        //     WIDE ERC-721/1155 firehose (alchemy_getAssetTransfers with no
        //     address scoping; linked-wallet filtering happens at ingest),
        //     so on busy L2s a single block can routinely exceed the page
        //     budget — the original "near-impossible under block gas limits"
        //     claim assumed contract-scoped reads and was wrong. Optimism
        //     wedged on exactly this for a week. Mitigated in bcc-trust by
        //     the zero-wallet follow-head gate (chains with no linked
        //     wallets never page transfers); a stall on a WALLET-BEARING
        //     chain is still a real incident (the scale fix is wallet-
        //     scoped reads or address-activity webhooks — see the worker's
        //     Step 5.5/8 docblocks).
        'nft_indexer'          => ['dense_block_stall'],
        // validator_messaging — the validator-messaging surface in
        // bcc-trust (deterministic operator resolution + pre-claim
        // message queue + first-activation backlog delivery worker).
        //   - ambiguous_operator: the claim resolver found MORE THAN
        //     ONE verified operator claim on a single validator page.
        //     The surface fails closed (no routing, no queue accept,
        //     generic "unavailable" to clients) — this counter is how
        //     operators find out. Any occurrence is an incident: DB
        //     state the app-level claim exclusivity should make
        //     impossible (no DB unique enforces it — see the claims
        //     generated-column migration).
        //   - schedule_failed: AsyncDispatcher enqueue of the backlog
        //     delivery job soft-failed at first activation. The
        //     recurring vmq sweep re-enqueues, so loss is recoverable;
        //     sustained activation = wp_options / Action Scheduler
        //     unhealthy on the claim path.
        //   - delivery_failed_terminal: a queued message exhausted
        //     MAX_ATTEMPTS and parked as failed_terminal. Needs manual
        //     `wp bcc-trust vmq` recovery; any occurrence warrants
        //     investigation (the message is durably held, not lost).
        //   - lease_reaped: the sweep returned an expired processing
        //     lease to retryable (a delivery worker died mid-row). The
        //     row self-recovers; sustained activation = delivery
        //     workers are being killed (timeout / OOM) mid-batch.
        //   - delivery_context_unsupported: the delivery worker ran in an
        //     execution context where PeepSo's Chat writer is not booted
        //     (PeepSoMessageWriter::isReady() is false) — canonically
        //     WP-CLI, where PeepSo disables itself. The worker delivered
        //     nothing and touched no rows (no lease, no attempt consumed),
        //     so the queue stays recoverable by the HTTP Action Scheduler
        //     runner. SUSTAINED activation = something is running delivery
        //     via WP-CLI cron; queue delivery MUST run through the HTTP
        //     WP-Cron / Action Scheduler context. Cooldown-throttled so a
        //     misconfigured frequent CLI cron cannot flood.
        'validator_messaging'  => [
            'ambiguous_operator',
            'schedule_failed',
            'delivery_failed_terminal',
            'lease_reaped',
            'delivery_context_unsupported',
        ],
        // validator_relationships — bcc-trust's validator owner and team
        // relationship writers: ValidatorRelationshipService (staff link,
        // revoke, cancel), the relationship log writer and its daily health
        // check, PageOwnershipAligner (the PeepSo ownership move), the weekly
        // claim re-verify sweep, the account-deletion purge and the staff
        // validator directory read. Every event means a change did not
        // happen, or happened without part of its record, or (the directory
        // read) a record needs repair. Expected steady state: zero.
        //   - log_lock_unavailable / claim_lock_unavailable: a change could
        //     not take its lock within 5s and wrote nothing (the caller got a
        //     retryable 503). Sustained = lock contention or a stuck holder.
        //   - followup_failed: a step AFTER a committed change (audit row,
        //     bells, bonus, read model, align schedule) failed. The change
        //     stands; the follow-up needs a look.
        //   - page_owner_locked / page_owner_unknown / page_owner_misaligned:
        //     the aligner did not move a page's ownership (its page lock was
        //     busy; the claims could not be read; the author is someone no
        //     claim names, which is reported and never overwritten). The page
        //     stays on the retry list.
        //   - align_backlog_full: that retry list reached its cap.
        //   - deletion_revoke_failed: an account deletion purged claims it
        //     could not revoke through the audited path.
        //   - log_chain_broken: the daily verification found a break (every
        //     administrator is emailed). Any occurrence needs investigation.
        //   - log_verify_incomplete: the daily walk could not finish (a failed
        //     read or the row limit); nothing was proven broken.
        //   - log_anchor_missing: the log has rows but its anchor option is
        //     gone; the next append sets a new one.
        //   - directory_owner_unreadable: the staff validator directory met a
        //     page whose verified owner claim references a record that is gone
        //     (the claimant's account or the claim row) or no longer matches
        //     its bindings. That page is listed without an owner and its owner
        //     actions stay unavailable; the paired error log names the page.
        //     Counted per directory read, so one bad page repeats while staff
        //     browse: any count means a record to repair.
        // ⚠ BAKE BEFORE ALERTING on everything except log_chain_broken.
        'validator_relationships' => [
            'unknown_verification_method', // 2026-11-17 — weekly claim re-verify met a method it does not know (skipped, not revoked)
            'log_lock_unavailable', // 2026-11-24 — relationship log lock not taken within 5s
            'log_append_failed', // 2026-11-24 — a standalone relationship log row was not written
            'claim_lock_unavailable', // 2026-11-24 — the claim lock not taken within 5s
            'followup_failed', // 2026-11-24 — a post-commit follow-up failed
            'page_owner_locked', // 2026-11-24 — aligner: page lock busy
            'page_owner_unknown', // 2026-11-24 — aligner: claims unreadable
            'page_owner_misaligned', // 2026-11-24 — aligner: an author no claim names
            'align_backlog_full', // 2026-11-24 — aligner retry list at its cap
            'deletion_revoke_failed', // 2026-11-24 — account deletion purged without the audited revoke
            'log_chain_broken', // 2026-11-24 — daily verification found a break
            'log_verify_incomplete', // 2026-11-24 — daily verification could not finish
            'log_anchor_missing', // 2026-11-24 — rows but no anchor
            'directory_owner_unreadable', // 2026-12-02 — staff directory: a page's owner record is inconsistent (shown without an owner)
        ],
        // collection_persist — CollectionPersistBatch::persist(), the single
        // writer behind wallet seeding, the chain-refresh cron and the gallery
        // refresh. A lost collection write is the exact class of silent
        // partial failure this surface exists to expose: bcc-trust #219 made
        // the losses COUNTABLE and logged them, but a log line is not a health
        // signal — nothing aggregates it, so Golden Paths stayed green while
        // writes were being dropped.
        //   - write_failed: any `failed > 0` in a batch. The other rows in
        //     that batch did land, so this is partial loss, not a dead path.
        //   - batch_total_failure: `failed === total` with `total > 0` — the
        //     wallet made NO progress at all. Distinguished from write_failed
        //     because "some rows lost" and "nothing written" need different
        //     responses: the second usually means the table or connection is
        //     the problem rather than the data.
        //   - watermark_withheld: the gallery refresh declined to advance
        //     `markHoldingsRefreshed()` after a failed batch, deliberately
        //     leaving the wallet eligible for retry. ⚠ This one is the
        //     SAFEGUARD WORKING, not a fault — it is recorded so a wallet
        //     that never stops retrying is visible, because the retry is
        //     silent by design.
        // ⚠ BAKE BEFORE ALERTING. Expected steady state is zero, but zero has
        // never been OBSERVED over a real window here, and this codebase has
        // been burned by thresholds set on a metric whose normal range nobody
        // measured. Record first; attach a threshold later.
        'collection_persist'   => [
            'write_failed',
            'batch_total_failure',
            'watermark_withheld',
        ],
        // bcc-trust HiddenActivityRepository (F-98 / F-77): the
        // moderation-hidden act_id list every feed excludes. Reads FAIL
        // CLOSED, and each of these is a read that would previously have
        // re-exposed hidden posts:
        //   - exists_read_failed: a single-row check errored; answered "hidden".
        //   - list_read_failed: the full-list read errored (never cached).
        //   - served_last_good: the persisted last-known-good list was
        //     served instead; the paired error log carries its age.
        //   - no_last_good: a failed read with no last-good list (the
        //     request fails rather than showing hidden posts).
        //   - ceiling_reached: more hidden rows than the 50,000 read
        //     ceiling; the oldest beyond it are NOT excluded.
        // ⚠ BAKE BEFORE ALERTING: expected steady state is zero, never yet
        // observed over a real window. Record first; threshold later.
        'moderation_hidden_ids' => [
            'exists_read_failed',
            'list_read_failed',
            'served_last_good',
            'no_last_good',
            'ceiling_reached',
        ],
        // caution_list — bcc-trust's fail-closed reader of the §O4.1
        // caution/risky shadow-limit list (F-454), which every per-viewer
        // feed, the permalink, the anonymous hot feed and member suggestions
        // EXCLUDE. A failed read used to answer [] and show shadow-limited
        // authors everywhere, and the anonymous hot feed cached that
        // unfiltered page for every logged-out reader. Same last-good pattern
        // as moderation_hidden_ids:
        //   - list_read_failed: the list read errored (never answered as []).
        //   - served_last_good: the persisted last-known-good list, no older
        //     than its 24 h bound, was served; the paired error log carries
        //     its age.
        //   - last_good_expired: a failed read whose last-good list is past
        //     the bound, so it counts as no list (the request answers 503).
        //   - no_last_good: a failed read with no last-good list (503; the
        //     hot feed writes no cache).
        //   - ceiling_reached: more caution/risky members than the reader's
        //     row ceiling, so the list as read may be missing some of them.
        // Expected steady state is zero. It alerts like every subsystem
        // (DegradationAlerter's one threshold: 5 events over the current +
        // previous hour → P2 mail), which is intended: each event is a
        // moderation filter that could not be fully applied.
        'caution_list' => [
            'list_read_failed',
            'served_last_good',
            'last_good_expired',
            'no_last_good',
            'ceiling_reached',
        ],
        // caution_list_risky_ceiling — the escalation of caution_list's
        // ceiling_reached (F-454, security's review). bcc-trust reads the
        // caution/risky list most severe first, risky before caution, up to a
        // ceiling. ceiling_reached (P2) means the cut fell among caution-tier
        // members. This subsystem's one event means the RISKY members alone
        // fill the ceiling, so the cut reaches the risky tier. It is its own
        // subsystem because severity is
        // per subsystem: bcc-trust adds it to the P1 set through the
        // `bcc_degradation_p1_subsystems` filter (DegradationAlerter).
        //   - risky_fills_ceiling: the kept list is risky members only.
        // Expected steady state is zero.
        'caution_list_risky_ceiling' => [
            'risky_fills_ceiling',
        ],
        // auth_throttle — the route-wide ceilings (300/min) on the two
        // sign-in routes the frontend calls server-side, bcc-trust
        // AuthSupport::allowIdentityAttempt() (F-123 / F-131). Their
        // per-identity buckets replaced per-IP ones; the ceiling bounds total
        // load. `wallet_login_ceiling` / `oauth_login_ceiling` = the ceiling
        // tripped, so EVERY identity on that route is refused for the rest of
        // the minute — a flood, or the ceiling set too low for real traffic.
        // Expected steady state zero; any activation is worth a look.
        //
        // The /auth/login captcha step-up (bcc-trust LoginStepUp /
        // TurnstileVerifier) adds two:
        //   `login_failure_spike`   — a failed sign-in while more than 50
        //                             have failed site-wide in 5 min, which
        //                             turns the captcha on for everyone.
        //                             Counted per failure, so a real wave
        //                             crosses DegradationAlerter's threshold.
        //                             Steady state zero; any count is a
        //                             credential-stuffing or brute-force wave.
        //   `turnstile_unavailable` — a step-up check could not reach
        //                             Turnstile (or it rejected our secret),
        //                             so that sign-in FAILED OPEN to the
        //                             login throttles. Steady state zero;
        //                             sustained counts mean the captcha is
        //                             not protecting anything.
        'auth_throttle' => ['wallet_login_ceiling', 'oauth_login_ceiling', 'login_failure_spike', 'turnstile_unavailable'],
        // password_breach_check — bcc-trust BreachedPasswordCheck (#712): the
        // leaked-password refusal at sign-up, reset and password change asks
        // the Pwned Passwords range API (k-anonymity, 2 s timeout).
        //   `unavailable` — that lookup failed (transport error, non-200,
        //                   empty body or exception), so the password was
        //                   ACCEPTED unchecked: the check fails open by
        //                   design. Counted per password set, so an outage
        //                   alerts once enough members set one. Steady state
        //                   zero; sustained counts mean breached passwords
        //                   are getting through.
        'password_breach_check' => ['unavailable'],
        // meta_cache — bcc-core MetaCacheGuard (F-459): the post/user meta
        // cache guard. A meta read is verified through ProbesReads before
        // its result is cached, and a read it cannot trust caches NOTHING.
        // These counters are how often that happened.
        //   `post_meta_read` — a post-meta cache read could not be trusted.
        //   `user_meta_read` — the same for user meta.
        //   Steady state zero. Gates that must refuse on an untrusted read
        //   consume MetaReadHealth — see F-460 / F-461.
        'meta_cache' => ['post_meta_read', 'user_meta_read'],
        // page_privacy — bcc-trust PageAccess::refuseOverCap() (F-528). A
        // member's Reviews and Disputes tabs, read by anyone else, leave out
        // the SECRET pages that viewer may not see, checking each secret page.
        //   `member_list_over_cap` — the member's list covers more than
        //                            PageAccess::HIDDEN_LIST_CAP secret pages,
        //                            so it was refused (503) rather than
        //                            checked page by page. ⚠ Persistent for
        //                            that member while they stay over the cap,
        //                            so any count means real tabs cannot be
        //                            read; the paired error log names the
        //                            member. Steady state zero.
        'page_privacy' => ['member_list_over_cap'],
        // validator_memo_claim — the validator memo claim's challenges
        // (Wallet\ValidatorMemoChallenge::issue(), design A2).
        //   `crowded_valoper`  — a challenge was issued while 5 or more
        //                        members hold live challenges on the same
        //                        validator: it looks like a phishing
        //                        campaign against that operator. The paired
        //                        warning names the validator. Flag for staff.
        //   `valoper_backstop` — a new member was refused because 50
        //                        challenges are already live on one validator
        //                        (the denial-of-service backstop).
        //   Steady state zero for both.
        'validator_memo_claim' => ['crowded_valoper', 'valoper_backstop'],
        // wallet_challenge — Wallet\ChallengeRepository::transactionState(),
        // the SAVEPOINT / RELEASE probe consume() and consumeInTransaction()
        // ask before they run.
        //   `tx_probe_unknown` — the probe could not tell whether a
        //                        transaction is open (any error other than
        //                        1305 "SAVEPOINT … does not exist"), so the
        //                        consume was REFUSED. Steady state zero; a
        //                        sustained count means wallet sign-in and
        //                        linking are failing (a P1).
        'wallet_challenge' => ['tx_probe_unknown'],
        // db_transaction — bcc-trust's transaction guard: code that starts
        // its own transaction, or must run inside one, asks the connection
        // first (DB\TransactionState::current()).
        //   `probe_unknown`        — the probe could not tell whether a
        //                            transaction is open, so the write was
        //                            REFUSED. Steady state zero; a sustained
        //                            count means those writes are failing.
        //   `nested_start_refused` — code that starts its own transaction
        //                            was called while one was already open,
        //                            and refused. Steady state zero; any
        //                            count is a code path to fix (the paired
        //                            error log names the site).
        //   `required_missing`     — code that must run inside a transaction
        //                            was called outside one, and refused.
        //                            Steady state zero; the paired error log
        //                            names the site.
        'db_transaction' => ['probe_unknown', 'nested_start_refused', 'required_missing'],
        // auth_token — bcc-trust's token revocation writes (JwtToken).
        //   `revoke_write_failed` — a revocation write did not land: the
        //                           revoke-all version bump (a password or
        //                           email change, sign out everywhere, a
        //                           suspension), a sign-out's denylist
        //                           entry, or a refresh's retired-list
        //                           entry. The caller answers 503 or logs it
        //                           and claims nothing. Steady state zero;
        //                           any activation is worth a look.
        'auth_token' => ['revoke_write_failed'],
        // suspension_check — bcc-trust's SuspendedWriteGate, which asks before every write.
        //   `write_refused_unknown` — it could not be read whether the member is
        //                             suspended or banned, so the write was
        //                             answered 503 "try again". Counted once per
        //                             request. Expected steady state is zero; a
        //                             count that stays up means members cannot
        //                             write. bcc-trust records it from the
        //                             release that brings the refusal.
        'suspension_check' => ['write_refused_unknown'],
        // validator_index — bcc-trust's validator index run (F-550).
        //   `solana_shared_identity` — a Solana identity named more than one
        //                              vote account in getVoteAccounts, so
        //                              its row keeps no vote_account and it
        //                              can't be self-claimed until that
        //                              resolves. Counted when an identity
        //                              BECOMES shared (bcc-trust keeps the
        //                              previous run's set per chain), not
        //                              on every run it stays shared, so a
        //                              persistent one can't keep the
        //                              alerter tripped. Expected rare.
        'validator_index' => ['solana_shared_identity'],
        // cosmos_tx_proof — bcc-trust CosmosTxInclusionFetcher: the validator
        // memo claim's check that a Cosmos transaction was included, asked of
        // two independent public node operators per chain. Each event leaves
        // the claim "not yet" (nothing is decided) or the warning email unsent.
        //   - endpoint_disagreement: the two operators returned different
        //     bytes, height, result code or block time for the same hash.
        //   - network_mismatch: a node, or a block header it served, named a
        //     network other than the one BCC pins for the chain.
        //   - contact_disagreement: the operators returned different
        //     security_contact values for a validator, so no warning email is
        //     sent and staff are flagged.
        // Expected steady state zero. A sustained count on one chain means an
        // operator is serving bad data; replace it in CosmosTxProofEndpoints.
        'cosmos_tx_proof' => [
            'endpoint_disagreement', // 2026-11-24 — proof operators disagree on a transaction
            'network_mismatch', // 2026-11-24 — a proof node or header names another network
            'contact_disagreement', // 2026-11-24 — proof operators disagree on a security_contact
        ],
        // solana_vote_authority — bcc-trust SolanaVoteAuthorityFetcher: who
        // controls a Solana validator's vote account (its withdraw authority,
        // the "owner key"), asked of two independent RPC endpoints, for the
        // owner-key claim and the weekly claim re-verify.
        //   - disagreement: the two endpoints gave different answers for the
        //     same vote account. Nothing is decided: the claim is "not now"
        //     and the re-verify skips the claim as unknown. A sustained count
        //     means one endpoint is serving bad or lagging data.
        //   - owner_key_changed: the weekly re-verify found both endpoints
        //     agreeing on a withdraw authority other than the wallet that
        //     proved an owner-key claim. In enforce mode the claim is ended (the
        //     relationship log records it with this reason) and its member is
        //     told; in report mode it is only audited. The withdraw authority
        //     changed (an operator rotates it rarely), so any count needs a
        //     look on the health page.
        // ⚠ BAKE BEFORE ALERTING. DegradationAlerter sums both events against
        // the one shared threshold, so a single owner_key_changed raises no
        // alert by itself: read its count here.
        'solana_vote_authority' => [
            'disagreement', // 2026-12-03 — the two endpoints disagree on a vote account
            'owner_key_changed', // 2026-12-03 — re-verify: an agreed different withdraw authority
        ],
        // member_erasure — bcc-trust's job that removes what a deleted account left behind.
        //   - stuck: a run of the job while an erasure keeps failing or is overdue. Counted once
        //     per run, so a lasting problem crosses DegradationAlerter's threshold within
        //     minutes and a single failed try does not.
        // Expected steady state is zero. bcc-trust records it from the release that brings the job.
        'member_erasure' => [
            'stuck', // 2026-12-22 — an erasure that does not finish by itself
        ],
    ]);

    return $health;
});

// ── Request correlation id (Phase 4c) ──────────────────────────
// Bind a request-scoped id at the REST boundary so every Logger line and the
// response share it (X-Request-Id header + the existing _meta.request_id).
// Prefer X-Request-Id, then the legacy X-BCC-Request-Id (both sanitised in
// RequestContext); otherwise mint one before any handler logging runs.
add_filter('rest_pre_dispatch', static function ($result, $server, $request) {
    if ($request instanceof \WP_REST_Request) {
        $preferred = (string) $request->get_header('X-Request-Id');
        $fallback = (string) $request->get_header('X-BCC-Request-Id');
        if (!\BCC\Core\Http\RequestContext::setRequestIdFromHeaders($preferred, $fallback)) {
            \BCC\Core\Http\RequestContext::requestId();
        }
    }
    return $result;
}, 10, 3);

// ── System health endpoint ─────────────────────────────────────
// Aggregates operational health data from all BCC plugins into a
// single admin-only endpoint for monitoring, alerting, and debugging.

add_action('rest_api_init', function () {
    // Environment-identity probe for the site-URL drift guard. Reads the
    // wp_options ROWS directly — the only way to see past WP_SITEURL/WP_HOME,
    // which make WordPress ignore those rows entirely. Shared-secret gated.
    \BCC\Core\Rest\IdentityEndpoint::register();

    register_rest_route('bcc/v1', '/system/health', [
        'methods'             => \WP_REST_Server::READABLE,
        'permission_callback' => function () { return current_user_can('manage_options'); },
        'callback'            => function () {
            $now = time();

            // ── Redis / object cache status ─────────────────────────────
            $hasRedis = wp_using_ext_object_cache();
            $cacheTestKey = 'bcc_health_probe_' . $now;
            wp_cache_set($cacheTestKey, 1, 'bcc_health', 10);
            $cacheWritable = wp_cache_get($cacheTestKey, 'bcc_health') === 1;
            wp_cache_delete($cacheTestKey, 'bcc_health');

            // ── Rate-limit row count in wp_options ──────────────────────
            // Every family the cleanup cron reaps, counted by escaped prefix
            // LIKE (an index range scan). F-126: the old '~' range counted
            // none of them under a unicode collation.
            $rlRowCount = 0;
            foreach (\BCC\Core\Cron\RateLimitRowCleanup::PREFIXES as $rlPrefix) {
                $rlRowCount += \BCC\Core\Repositories\DbMetricsRepository::countOptionsWithPrefix($rlPrefix);
            }

            // ── Service availability ────────────────────────────────────
            $services = [];
            $contracts = [
                'TrustReadService'       => \BCC\Core\Contracts\TrustReadServiceInterface::class,
                'ScoreContributor'       => \BCC\Core\Contracts\ScoreContributorInterface::class,
                'ScoreReadService'       => \BCC\Core\Contracts\ScoreReadServiceInterface::class,
                'DisputeAdjudicator'     => \BCC\Core\Contracts\DisputeAdjudicationInterface::class,
                'PageOwnerResolver'      => \BCC\Core\Contracts\PageOwnerResolverInterface::class,
                'WalletLinkRead'         => \BCC\Core\Contracts\WalletLinkReadInterface::class,
                'OnchainDataRead'        => \BCC\Core\Contracts\OnchainDataReadInterface::class,
            ];
            foreach ($contracts as $label => $contract) {
                $services[$label] = \BCC\Core\ServiceLocator::hasRealService($contract);
            }

            // ── Read model lag (oldest dirty page age) ──────────────────
            // The cache entry read here is not written by bcc-trust, so on a
            // real site there is nothing to measure: the block says so
            // (null + source 'not_measured') instead of reporting 0.
            $rmLag = \BCC\Core\Observability\ReadModelLag::snapshot(
                wp_cache_get('bcc_rm_dirty_pages', 'bcc_rm_sync'),
                $now
            );

            // ── DB active connections / threads running ──────────────────
            // Use SHOW STATUS (works on MySQL 5.7 and 8.x).
            // information_schema.GLOBAL_STATUS was removed in MySQL 8.0.
            $dbThreadsConnected = \BCC\Core\Repositories\DbMetricsRepository::showGlobalStatusInt('Threads_connected');
            $dbThreadsRunning   = \BCC\Core\Repositories\DbMetricsRepository::showGlobalStatusInt('Threads_running');
            $dbMaxConnections   = \BCC\Core\Repositories\DbMetricsRepository::showSystemVariableInt('max_connections');

            // ── Recalculation queue depth ────────────────────────────────
            // Resolved via RecalcQueueReadInterface so bcc-core does not
            // reach into trust-engine tables. The `source` field
            // disambiguates "trust-engine answered" from "null object
            // because trust-engine is not wired". `pending_pages` is
            // null when the queue is unreachable (either the NullObject
            // is in use, or the real adapter's COUNT query failed) so
            // dashboards can alert on "unknown" distinctly from 0.
            $recalcQueueReal = \BCC\Core\ServiceLocator::hasRealService(
                \BCC\Core\Contracts\RecalcQueueReadInterface::class
            );
            $recalcPending = \BCC\Core\ServiceLocator::resolveRecalcQueueRead()->pendingCount();
            if ($recalcPending === null) {
                $recalcSource = $recalcQueueReal ? 'error' : 'unavailable';
            } else {
                $recalcSource = 'trust_engine';
            }

            // ── Plugin-specific health (pulled via filter) ──────────────
            $pluginHealth = apply_filters('bcc_system_health', []);

            // ── Trust subsystem readiness ────────────────────────────────
            // These checks detect the "plugin active but system inert" state
            // that occurs when BCC_ENCRYPTION_KEY is missing or the trust
            // engine fails to register its ServiceLocator providers.
            $trustSubsystem = [
                'encryption_key_defined'   => defined('BCC_ENCRYPTION_KEY'),
                'trust_read_service_real'  => $services['TrustReadService'] ?? false,
                'dispute_adjudicator_real' => $services['DisputeAdjudicator'] ?? false,
            ];

            // System is degraded if any critical trust subsystem check fails.
            // NullTrustReadService::isSuspended() returns true, which locks
            // out all non-admin users — this is a platform-wide outage.
            $trustHealthy = $trustSubsystem['encryption_key_defined']
                         && $trustSubsystem['trust_read_service_real'];

            $overallStatus = $trustHealthy ? 'ok' : 'degraded';

            $response = rest_ensure_response([
                'status'    => $overallStatus,
                'timestamp' => gmdate('c'),
                'cache'     => [
                    'persistent_object_cache' => $hasRedis,
                    'cache_writable'          => $cacheWritable,
                    'rate_limiter_degraded'   => \BCC\Core\Security\Throttle::isDegraded(),
                    'rate_limit_rows'         => $rlRowCount,
                ],
                'read_model' => [
                    'dirty_pages'      => $rmLag['dirty_pages'],
                    'max_age_seconds'  => $rmLag['max_age_seconds'],
                    'source'           => $rmLag['source'],
                ],
                'recalculation' => [
                    'pending_pages' => $recalcPending,
                    'source'        => $recalcSource,
                ],
                'database' => [
                    'threads_connected' => $dbThreadsConnected,
                    'threads_running'   => $dbThreadsRunning,
                    'max_connections'   => $dbMaxConnections,
                    'utilization_pct'   => $dbMaxConnections > 0
                        ? round(($dbThreadsConnected / $dbMaxConnections) * 100, 1)
                        : 0,
                ],
                'services'  => $services,
                'trust_subsystem' => $trustSubsystem,
                'wp_cron'   => [
                    'disabled'  => defined('DISABLE_WP_CRON') && DISABLE_WP_CRON,
                ],
                'plugins'   => $pluginHealth,
            ]);
            $response->header('Cache-Control', 'private, max-age=60');
            return $response;
        },
    ]);

    // ── Public uptime probe ────────────────────────────────────────
    //
    // Returns HTTP 200 when the system is healthy, HTTP 503 when critical
    // subsystems are degraded. Safe to expose publicly — returns only a
    // minimal {status, checks} payload, no internal counts or DB state.
    //
    // Point an uptime monitor (UptimeRobot, Pingdom, Better Stack) at
    // /wp-json/bcc/v1/system/ping to get alerted when:
    //   - Trust read service is on NullObject fallback (platform down)
    //   - Dispute adjudicator is unavailable
    //   - Score recalculation cron is >15 minutes overdue
    //   - Read model dirty queue has been stuck >10 minutes
    //
    // Cached for 30s to absorb probe storms.
    register_rest_route('bcc/v1', '/system/ping', [
        'methods'             => \WP_REST_Server::READABLE,
        'permission_callback' => '__return_true',
        'callback'            => function () {
            // Serve from cache if fresh — absorbs monitoring traffic.
            $cached = wp_cache_get('ping_result', 'bcc_health');
            if (is_array($cached)) {
                $resp = rest_ensure_response($cached['body']);
                $resp->set_status($cached['http']);
                $resp->header('Cache-Control', 'public, max-age=30');
                return $resp;
            }

            $checks = [];
            $healthy = true;

            // ── Check 1: Trust read service is real (not NullObject) ─
            //
            // Cache-read-only probe (inspectReal) — NEVER call hasRealService()
            // from this public endpoint.  hasRealService() triggers a live
            // apply_filters() resolve on cache miss, which under probe storms
            // amplifies to per-provider registration work on every request.
            // An 'unknown' status (nothing resolved yet this request) is treated
            // as 'ok' for liveness purposes — cold-start probes should not be
            // false-positive-degraded.
            $trustReadStatus = \BCC\Core\ServiceLocator::inspectReal(
                \BCC\Core\Contracts\TrustReadServiceInterface::class
            );
            $checks['trust_read'] = ($trustReadStatus === 'null') ? 'fail' : 'ok';
            if ($trustReadStatus === 'null') $healthy = false;

            // ── Check 2: Dispute adjudicator is real ──────────────────
            $disputeStatus = \BCC\Core\ServiceLocator::inspectReal(
                \BCC\Core\Contracts\DisputeAdjudicationInterface::class
            );
            $checks['dispute_adjudicator'] = ($disputeStatus === 'null') ? 'fail' : 'ok';
            if ($disputeStatus === 'null') $healthy = false;

            // ── Check 3: Score recalc cron freshness ─────────────────
            // Cron writes option 'bcc_trust_last_recalc_run' after each
            // successful run. If older than 15 min, cron has stalled.
            $lastRecalc = (int) get_option('bcc_trust_last_recalc_run', 0);
            $recalcAge  = time() - $lastRecalc;
            if ($lastRecalc === 0) {
                // Grace: system may have just installed — don't fail.
                $checks['score_recalc_cron'] = 'pending';
            } elseif ($recalcAge > 900) {
                $checks['score_recalc_cron'] = 'stale';
                $healthy = false;
            } else {
                $checks['score_recalc_cron'] = 'ok';
            }

            // ── Check 4: Read model dirty queue not stuck ────────────
            // 'not_measured' when nothing writes the entry (today, always):
            // it must not read as 'ok'. It does not make the probe unhealthy
            // either; only a reading that says 'stuck' does, as before.
            $checks['read_model_sync'] = \BCC\Core\Observability\ReadModelLag::pingCheck(
                wp_cache_get('bcc_rm_dirty_pages', 'bcc_rm_sync'),
                time()
            );
            if ($checks['read_model_sync'] === \BCC\Core\Observability\ReadModelLag::CHECK_STUCK) {
                $healthy = false;
            }

            // ── Check 5: Object cache writable ────────────────────────
            $probeKey = 'bcc_ping_probe_' . wp_generate_password(6, false);
            wp_cache_set($probeKey, 1, 'bcc_health', 10);
            $writable = wp_cache_get($probeKey, 'bcc_health') === 1;
            wp_cache_delete($probeKey, 'bcc_health');
            $checks['cache_writable'] = $writable ? 'ok' : 'fail';
            if (!$writable) $healthy = false;

            // Public ping — return ONLY the overall status. The per-check
            // breakdown (cron staleness, adjudicator availability, circuit
            // state) is a reconnaissance signal for attackers timing abuse
            // windows. Full details remain available to authenticated
            // admins via the /system/health endpoint, which uses
            // current_user_can('manage_options') as its permission_callback.
            $body = [
                'status'    => $healthy ? 'ok' : 'degraded',
                'timestamp' => gmdate('c'),
            ];
            $http = $healthy ? 200 : 503;

            // Cache the trimmed public payload only. The detailed $checks
            // array was intentionally dropped — do not re-include it here.
            wp_cache_set('ping_result', ['body' => $body, 'http' => $http], 'bcc_health', 30);

            $resp = rest_ensure_response($body);
            $resp->set_status($http);
            $resp->header('Cache-Control', 'public, max-age=30');
            return $resp;
        },
    ]);
});

