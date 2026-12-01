<?php

namespace BCC\Core\Security;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Lightweight rate-limit helper for the BCC ecosystem.
 *
 * Production requirement: EITHER bcc-trust's atomic RateLimiter OR a
 * persistent object cache (Redis / Memcached) must be available. When neither
 * is present, allow() FAILS CLOSED for every action at the isReady() gate.
 * A previous release carried a wp_options-backed sliding-window fallback;
 * that fallback caused write amplification on the most-contended WP table
 * under load and has been removed. See self::isReady() and the admin notice
 * in bcc-core/bcc-core.php.
 */
final class Throttle
{
    /**
     * Action identifiers that must fail-closed (deny) on cache-backend
     * failure. Any action not in this list gets the process-level
     * backstop (which also denies today, but the behaviour is explicit
     * here so a future restructuring that re-introduces soft-degrade
     * for non-critical actions cannot silently relax abuse protection
     * on a mutating endpoint.)
     */
    private const CRITICAL_ACTIONS = [
        // bcc-trust mutating actions (votes, disputes, wallet verifies)
        'vote', 'endorse', 'wallet_verify', 'report',
        'flag', 'verify', 'report_user',
        'dispute_submit', 'panel_vote',
        // bcc-peepso mutating AJAX actions. Previously relied on the
        // always-deny processLevelBackstop to fail closed; explicit
        // membership here prevents that implicit reliance from breaking
        // if the backstop policy ever widens again.
        'bcc_peepso.inline_edit',
        'bcc_peepso.visibility',
        'bcc_peepso.gallery_upload',
        'bcc_peepso.gallery_delete',
        'bcc_peepso.gallery_reorder',
        'bcc_peepso.gallery_bulk_delete',
        'bcc_peepso.repeater_delete',
        'bcc_peepso.repeater_reorder',
    ];

    /** @var bool Whether the system has detected a Redis/object-cache failure this request. */
    private static bool $degraded = false;

    /** @var bool Have we already consulted the shared degraded flag this request? */
    private static bool $sharedDegradedChecked = false;

    /**
     * Per-request set of (error-class, action) keys already logged. Prevents
     * a single PHP worker from writing the same "backend down" error line
     * hundreds of times during a cache outage — when every rate-limited
     * endpoint fails identically within one request lifecycle, one log line
     * per error-class-per-action carries all the diagnostic signal without
     * flooding disk and log-aggregation pipelines.
     *
     * @var array<string, true>
     */
    private static array $loggedOnce = [];

    /**
     * The most recent allow() call that was DENIED in this request:
     * {limit, window, at, retry_after}. Lets a bcc_rate_limited 429 carry
     * precise Retry-After / X-RateLimit-* values without every call site
     * threading them (Phase 6 contract fix).
     *
     * F-289: written ONLY on a deny. It used to be written on every call, so
     * a 429 that no throttle caused (a cooldown, the captcha step-up) picked
     * up whichever bucket had last let the request through. An allowed call
     * now leaves it alone, so a later 429 of another kind finds null, and an
     * earlier denial a caller chose to work around is still the one
     * recorded. `retry_after` is the seconds until a retry would pass (the
     * time left, not the window). See denied().
     *
     * @var array{limit: int, window: int, at: int, retry_after: int}|null
     */
    private static ?array $lastDenial = null;

    /**
     * Shared degraded marker: site option storing the UNIX timestamp of the
     * most recent cache-layer failure observed by ANY PHP worker. When the
     * persistent object cache (Redis/Memcached) flaps, every worker
     * previously re-discovered the failure independently via wp_cache_incr
     * returning false — each discovery cost a cache round-trip and the
     * per-process $degraded flag never propagated. The option is authoritative
     * for ~30 seconds; stale entries self-expire on the first check after
     * DEGRADED_TTL passes.
     */
    private const DEGRADED_OPTION_KEY = 'bcc_throttle_degraded_until';
    private const DEGRADED_TTL        = 30;
    /** Minimum seconds between option writes to avoid hammering wp_options. */
    private const DEGRADED_WRITE_THROTTLE = 5;

    /**
     * Whether the rate limiter is operating in degraded mode.
     *
     * Other plugins can check this to tighten their own behavior:
     *   if (Throttle::isDegraded()) { // reduce batch sizes, skip optional cache reads }
     *
     * Returns true when:
     *   - this process has already observed a cache failure (sticky per-request), OR
     *   - another worker wrote the shared DEGRADED_OPTION_KEY within DEGRADED_TTL.
     */
    public static function isDegraded(): bool
    {
        if (self::$degraded) {
            return true;
        }
        self::loadSharedDegraded();
        return self::$degraded;
    }

    /**
     * The most recent DENIED allow() call in this request —
     * {limit, window, at, retry_after} — for the bcc-trust Envelope to attach
     * Retry-After / X-RateLimit-* to a bcc_rate_limited 429. Null when no
     * call has been denied (F-289). `retry_after` is the seconds from `at`
     * until a retry would pass.
     *
     * @return array{limit: int, window: int, at: int, retry_after: int}|null
     */
    public static function lastDenial(): ?array
    {
        return self::$lastDenial;
    }

    /**
     * Record a deny for lastDenial() and return false, so each deny in
     * allow() reads `return self::denied(…)`.
     */
    private static function denied(int $limit, int $window, int $retryAfter): bool
    {
        self::$lastDenial = [
            'limit'       => $limit,
            'window'      => $window,
            'at'          => time(),
            'retry_after' => max(1, $retryAfter),
        ];
        return false;
    }

    /**
     * F-289: seconds until a retry on the bcc-trust RateLimiter bucket $key
     * would pass — the time left, solved from the bucket's own counts. A
     * bcc-trust without retryAfterByKey() answers the window, the value
     * Retry-After always carried.
     */
    private static function rateLimiterRetryAfter(string $key, int $limit, int $window): int
    {
        // Feature-detected: retryAfterByKey() ships in a later bcc-trust
        // than this bcc-core may run beside.
        $retryAfter = ['\\BCC\\Trust\\Core\\Security\\RateLimiter', 'retryAfterByKey'];
        if (is_callable($retryAfter)) {
            $seconds = call_user_func($retryAfter, $key, $limit, $window);
            if (is_int($seconds)) {
                return $seconds;
            }
        }
        return $window;
    }

    /**
     * Read the shared degraded flag once per request. A site option is used
     * (not a cache entry) because the whole point is to signal cache failure.
     */
    private static function loadSharedDegraded(): void
    {
        if (self::$sharedDegradedChecked) {
            return;
        }
        self::$sharedDegradedChecked = true;

        $until = (int) get_option(self::DEGRADED_OPTION_KEY, 0);
        if ($until > 0 && $until > time()) {
            self::$degraded = true;
        }
    }

    /**
     * Propagate the in-process degraded flag to a shared store so other
     * workers short-circuit without rediscovering the same cache failure.
     * Throttled to at most one write per DEGRADED_WRITE_THROTTLE seconds.
     */
    private static function markSharedDegraded(): void
    {
        // Observability counter — records every transition into degraded
        // mode so operators can detect "we were degraded for N minutes
        // last hour" before users notice. Recorded BEFORE the option-write
        // throttle so every request hitting a degraded path contributes
        // to the per-hour bucket; the option write itself stays throttled.
        \BCC\Core\Observability\DegradationMetrics::record('throttle');

        $now       = time();
        $existing  = (int) get_option(self::DEGRADED_OPTION_KEY, 0);
        // Only write if the existing marker is absent, expired, or about to
        // expire. This keeps wp_options writes to once per bout of degradation.
        if ($existing > $now + (self::DEGRADED_TTL - self::DEGRADED_WRITE_THROTTLE)) {
            return;
        }
        update_option(self::DEGRADED_OPTION_KEY, $now + self::DEGRADED_TTL, false);
    }

    /**
     * Whether a safe rate-limiter backend is available.
     *
     * Returns true when EITHER:
     *  - bcc-trust's atomic RateLimiter class is loaded, OR
     *  - WordPress is using a persistent object cache (Redis / Memcached).
     *
     * When false, allow() returns false for every action (fail-closed).
     * Consumed by the bcc-core admin notice and the disputes /health
     * endpoint so operators can detect a missing backend before abuse
     * protection silently disengages.
     */
    public static function isReady(): bool
    {
        // Post-M1 the canonical namespace is BCC\Trust\Core\Security; the
        // earlier BCC\Trust\Security alias no longer exists. Without this
        // fix, isReady() silently downgrades to the wp_using_ext_object_cache
        // branch alone, which masks the bcc-trust RateLimiter being
        // available as a backend.
        return class_exists('\\BCC\\Trust\\Core\\Security\\RateLimiter')
            || wp_using_ext_object_cache();
    }

    /**
     * Opt-in production guard for ambiguous trusted-proxy configuration.
     *
     * Returns true when ALL of the following hold:
     *   - BCC_REQUIRE_TRUSTED_PROXY_CONFIG is defined (operator opt-in), AND
     *   - proxy-style headers (CF-Connecting-IP, X-Forwarded-For, X-Real-IP)
     *     are present on the request, AND
     *   - no trusted-proxy config resolved (no constant, no filter, no CF
     *     opt-in with REMOTE_ADDR inside a CF range).
     *
     * In that state, getClientIp() would fall through to REMOTE_ADDR — on a
     * proxied deployment that collapses the whole tenant base into a single
     * shared rate-limit bucket, masking attacks behind legitimate traffic.
     * Operators who know they're behind a proxy should either declare the
     * proxy (BCC_TRUSTED_PROXY_IPS / bcc_trusted_proxy_ips filter / Cloudflare
     * opt-in) or leave BCC_REQUIRE_TRUSTED_PROXY_CONFIG undefined.
     */
    public static function shouldDenyForProxyConfig(): bool
    {
        if (!defined('BCC_REQUIRE_TRUSTED_PROXY_CONFIG') || !BCC_REQUIRE_TRUSTED_PROXY_CONFIG) {
            return false;
        }

        $hasProxyHeaders = !empty($_SERVER['HTTP_CF_CONNECTING_IP'])
            || !empty($_SERVER['HTTP_X_FORWARDED_FOR'])
            || !empty($_SERVER['HTTP_X_REAL_IP']);

        if (!$hasProxyHeaders) {
            return false;
        }

        if (defined('BCC_TRUSTED_PROXY_IPS') && BCC_TRUSTED_PROXY_IPS !== '') {
            return false;
        }

        $filtered = apply_filters('bcc_trusted_proxy_ips', null);
        if (is_array($filtered) && !empty($filtered)) {
            return false;
        }

        $cfOptIn = (defined('BCC_BEHIND_CLOUDFLARE') && BCC_BEHIND_CLOUDFLARE)
            || (bool) apply_filters('bcc_behind_cloudflare', false);

        if ($cfOptIn) {
            $remoteAddr = $_SERVER['REMOTE_ADDR'] ?? '';
            if ($remoteAddr !== '' && self::remoteAddrIsCloudflare($remoteAddr)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Operational snapshot for health endpoints. Stable JSON shape:
     *   [
     *     'rate_limiter_ready' => bool,
     *     'backend'            => 'trust_engine' | 'object_cache' | 'none',
     *     'degraded'           => bool,
     *   ]
     *
     * @return array{rate_limiter_ready: bool, backend: string, degraded: bool}
     */
    public static function health(): array
    {
        if (class_exists('\\BCC\\Trust\\Core\\Security\\RateLimiter')) {
            $backend = 'trust_engine';
        } elseif (wp_using_ext_object_cache()) {
            $backend = 'object_cache';
        } else {
            $backend = 'none';
        }

        return [
            'rate_limiter_ready' => self::isReady(),
            'backend'            => $backend,
            'degraded'           => self::$degraded,
            'last_success_ts'    => self::lastSuccessTs(),
        ];
    }

    /** wp_cache group + key for the liveness probe. */
    private const LIVENESS_CACHE_GROUP = 'bcc_throttle_liveness';
    private const LIVENESS_CACHE_KEY   = 'last_success_ts';

    /** Site-option fallback when no persistent cache exists. Write-throttled. */
    private const LIVENESS_OPTION_KEY  = 'bcc_throttle_last_success_ts';
    private const LIVENESS_OPTION_TTL  = 60;

    /**
     * Record a successful rate-limit increment.
     *
     * Writes the current UNIX timestamp so /disputes/health can distinguish
     * "backend is up and passing requests" from "backend looks up but nothing
     * has incremented in N minutes". Writes are cheap with a persistent cache;
     * without one, falls back to a rate-limited site option so the metric is
     * still meaningful without burning a wp_options write per request.
     */
    private static function touchLastSuccess(): void
    {
        $now = time();

        if (wp_using_ext_object_cache()) {
            // Persistent cache: overwrite-on-every-success is cheap.
            wp_cache_set(self::LIVENESS_CACHE_KEY, $now, self::LIVENESS_CACHE_GROUP, 0);
            return;
        }

        // No persistent cache → rate-limit the option write to once per
        // LIVENESS_OPTION_TTL seconds so a burst of successes does not
        // pound wp_options.
        $last = (int) get_option(self::LIVENESS_OPTION_KEY, 0);
        if ($now - $last >= self::LIVENESS_OPTION_TTL) {
            update_option(self::LIVENESS_OPTION_KEY, $now, false);
        }
    }

    /**
     * UNIX timestamp of the most recent successful rate-limit increment,
     * or 0 if unknown. Cache first, option second.
     */
    public static function lastSuccessTs(): int
    {
        $cached = wp_cache_get(self::LIVENESS_CACHE_KEY, self::LIVENESS_CACHE_GROUP);
        if (is_int($cached) && $cached > 0) {
            return $cached;
        }
        return (int) get_option(self::LIVENESS_OPTION_KEY, 0);
    }

    /**
     * Check if an action should be allowed under rate limits.
     *
     * @param string      $action      Action identifier (e.g. 'gallery_upload').
     * @param int         $limit       Max requests per window.
     * @param int         $window      Window in seconds.
     * @param string|null $key         Custom key (defaults to action_userId).
     * @param bool        $countDenied F-290. true (the default, every existing
     *                                 caller): a DENIED call still uses up a
     *                                 slot — pessimistic accounting, so a
     *                                 sustained flooder gets nothing until it
     *                                 stops. false (opt-in, auth routes only): a
     *                                 denied call is not recorded, so a member
     *                                 retrying while blocked doesn't extend the
     *                                 block; a flooder then gets exactly $limit
     *                                 per window. The increment stays atomic
     *                                 (increment, then give the slot back on a
     *                                 deny), so there is no check-then-act race.
     * @return bool True if allowed, false if throttled.
     */
    public static function allow(string $action, int $limit = 10, int $window = 60, ?string $key = null, bool $countDenied = true): bool
    {
        // Every deny below goes through denied(), which records it for the
        // Envelope's Retry-After / X-RateLimit-*. An allowed call records
        // nothing (F-289).

        // Fail-closed when proxy config is ambiguous AND operator has opted
        // in via BCC_REQUIRE_TRUSTED_PROXY_CONFIG. Without this, a site that
        // sits behind a reverse proxy but has not declared it will resolve
        // every request's client IP to the proxy's own address, so rate
        // limiting buckets the whole tenant base into a shared slot. The
        // opt-in makes the "production but unconfigured" state refuse
        // traffic loudly instead of silently mis-bucketing it.
        if (self::shouldDenyForProxyConfig()) {
            self::logOnce('proxy_config_ambiguous_' . $action, static function () use ($action): void {
                \BCC\Core\Log\Logger::error('[Throttle] BCC_REQUIRE_TRUSTED_PROXY_CONFIG set but no trusted-proxy config resolved — denying', [
                    'action' => $action,
                ]);
            });
            return self::denied($limit, $window, $window);
        }

        // FAIL CLOSED when no safe backend is available. Previously this
        // function silently fell through to a wp_options-backed sliding
        // window which, under load, created severe write amplification on
        // the most-contended WP table and turned abuse protection into a
        // site-wide slowdown vector. Operators MUST provision Redis (or
        // the bcc-trust RateLimiter) — the bcc-core admin notice flags
        // the missing backend so this deny-all state is loud, not silent.
        // Short-circuit if another worker has already recorded a cache failure.
        // Cheap — static per-request after the first call.
        self::loadSharedDegraded();

        if (!self::isReady()) {
            self::$degraded = true;
            self::markSharedDegraded();
            self::logOnce('no_backend_' . $action, static function () use ($action): void {
                \BCC\Core\Log\Logger::error('[Throttle] No rate-limiter backend available — denying', [
                    'action' => $action,
                ]);
            });
            return self::denied($limit, $window, $window);
        }

        $key = self::bucketKey($action, $key);

        // Prefer bcc-trust's atomic RateLimiter when available. An older
        // bcc-trust whose allowByKey() takes three parameters ignores the
        // fourth, which leaves the pessimistic default in place.
        if (class_exists('\\BCC\\Trust\\Core\\Security\\RateLimiter')) {
            $ok = \BCC\Trust\Core\Security\RateLimiter::allowByKey($key, $limit, $window, $countDenied);
            if ($ok) {
                self::touchLastSuccess();
                return true;
            }
            // A sliding window: the wait is anywhere from 0 to two windows,
            // so ask the bucket rather than advertise its window.
            return self::denied($limit, $window, self::rateLimiterRetryAfter($key, $limit, $window));
        }

        // With persistent object cache (Redis/Memcached): use atomic wp_cache.
        // Its bucket is one fixed TTL of $window from the first call, so the
        // window is the most a retry can have to wait.
        if (wp_using_ext_object_cache()) {
            return self::allowViaObjectCache($action, $key, $limit, $window, $countDenied)
                || self::denied($limit, $window, $window);
        }

        // Unreachable by construction: isReady() returns true iff the
        // bcc-trust RateLimiter class is loaded OR WordPress is using a
        // persistent object cache, and both paths above return before this
        // point. A previous release shipped a wp_options-backed sliding-
        // window fallback here — that fallback caused write amplification on
        // the most-contended WP table under load, and bcc-core now fails
        // closed at the isReady() gate instead. If this throw ever fires,
        // someone has broken the invariant in isReady() — do not silently
        // recover.
        throw new \LogicException(
            '[Throttle] allow() reached unreachable branch — isReady() invariant violated'
        );
    }

    /**
     * F-290: give back the slot an allowed call used, for a request that a
     * LATER limit then refused (password sign-in: when a per-account bucket
     * says no, the buckets the request already passed get their slots back,
     * so the refused request costs nothing). Not for successes: a correct
     * password stays counted. Same bucket as
     * allow($action, …, $window, $key): pass the same action, window and key.
     * Never takes a bucket below zero. With the bcc-trust RateLimiter, a
     * release after a window boundary takes the slot from the NEW window
     * (see RateLimiter::releaseByKey). Best-effort: a missing backend, or a
     * bcc-trust without releaseByKey(), is a silent no-op — the call then
     * simply stays counted, the safe direction.
     */
    public static function release(string $action, int $window = 60, ?string $key = null): void
    {
        $key = self::bucketKey($action, $key);

        if (class_exists('\\BCC\\Trust\\Core\\Security\\RateLimiter')) {
            // Feature-detected: releaseByKey() ships in a later bcc-trust
            // than this bcc-core may run beside.
            $release = ['\\BCC\\Trust\\Core\\Security\\RateLimiter', 'releaseByKey'];
            if (is_callable($release)) {
                call_user_func($release, $key, $window);
            }
            return;
        }

        if (wp_using_ext_object_cache()) {
            $cache_key = 'bcc_throttle_' . md5($key);
            $hits      = wp_cache_get($cache_key, 'bcc_throttle');
            if (is_int($hits) && $hits > 0) {
                wp_cache_decr($cache_key, 1, 'bcc_throttle');
            }
        }
    }

    /**
     * The bucket key allow() and release() share: the caller's key, else
     * "bcc_throttle_{action}_{userId}" for a signed-in caller, else the
     * anonymous caller's network.
     */
    private static function bucketKey(string $action, ?string $key): string
    {
        $user_id = get_current_user_id();
        if ($user_id === 0 && $key === null) {
            // Fallback to IP for anonymous users to avoid shared bucket.
            // Normalize to /24 (IPv4) or /48 (IPv6) subnet to bound cardinality.
            // A /24 covers 256 IPs → one bucket per household/office, preventing
            // unbounded DB growth from rotating IPs (mobile, VPN, Tor). See
            // normalizeIpToSubnet() for why IPv6 is /48, not /64 (F-126).
            //
            // CROSS-PLUGIN BOUNDARY: bcc-trust's IpResolver is the one IP
            // source every bcc-trust consumer (votes, fingerprints, audit,
            // RateLimiter) uses, so anonymous throttle keys follow it too.
            // It honours the Cloudflare opt-in, and delegates back to
            // clientIp() here when trusted proxies are declared (F-125).
            // Today bcc-trust is always present alongside bcc-core in
            // production, but this class_exists() guard is
            // intentional: it preserves the architectural seam so
            // bcc-core can theoretically run standalone (test fixtures,
            // a future plugin split). Do NOT delete without first
            // committing to "bcc-core REQUIRES bcc-trust" as a hard
            // dep — today bcc-trust requires bcc-core, not vice versa.
            $ip  = class_exists('\\BCC\\Trust\\Core\\Security\\IpResolver')
                ? \BCC\Trust\Core\Security\IpResolver::getClientIp()
                : self::getClientIp();
            $subnet = self::normalizeIpToSubnet($ip);
            $key = "bcc_throttle_{$action}_ip_" . md5($subnet);
        }
        return $key ?? "bcc_throttle_{$action}_{$user_id}";
    }

    /** The persistent-object-cache path of allow(). */
    private static function allowViaObjectCache(string $action, string $key, int $limit, int $window, bool $countDenied): bool
    {
        $cache_key = 'bcc_throttle_' . md5($key);
        $added = wp_cache_add($cache_key, 1, 'bcc_throttle', $window);
        if ($added) {
            // Liveness round-trip: wp_cache_add can return true against
            // a local in-memory fallback when the persistent backend is
            // disconnected, producing per-worker buckets instead of the
            // intended shared bucket. Read back: if the value is not
            // exactly 1, the store is degraded and we must fail-closed
            // for mutating actions so attackers cannot multiply their
            // effective rate limit by the PHP-FPM pool size.
            $verify = wp_cache_get($cache_key, 'bcc_throttle');
            if ((int) $verify !== 1) {
                self::$degraded = true;
                self::markSharedDegraded();
                $critical = in_array($action, self::CRITICAL_ACTIONS, true);
                if ($critical) {
                    self::logOnce('liveness_fail_' . $action, static function () use ($action, $cache_key, $verify): void {
                        \BCC\Core\Log\Logger::error('[Throttle] wp_cache_add liveness failed — mutating action denied', [
                            'action' => $action, 'key' => $cache_key,
                            'verify' => var_export($verify, true),
                        ]);
                    });
                    return false;
                }
                return self::processLevelBackstop($action, $limit);
            }
            self::touchLastSuccess();
            return true;
        }
        $hits = wp_cache_incr($cache_key, 1, 'bcc_throttle');
        // Strict-typing guard: any non-positive-int return from
        // wp_cache_incr means the backend is unusable for atomic
        // counting on this request. Drop-in object caches vary on
        // the error return (false, 0, null, string); treat anything
        // that's not a clean positive int as degraded.
        if (!is_int($hits) || $hits <= 0) {
            self::$degraded = true;
            self::markSharedDegraded();
            // Cache backend broken (Redis outage, connection reset, etc.).
            // Differentiate by action criticality:
            //   - Mutating/abuse-prone actions → deny (fail-closed)
            //   - Read-only/low-risk actions   → allow with process-level backstop
            $critical = in_array($action, self::CRITICAL_ACTIONS, true);

            if ($critical) {
                self::logOnce('redis_down_' . $action, static function () use ($action, $cache_key): void {
                    \BCC\Core\Log\Logger::error('[Throttle] Redis down — mutating action denied', [
                        'action' => $action, 'key' => $cache_key,
                    ]);
                });
                return false;
            }

            // Non-critical reads: allow up to a per-process cap to prevent
            // a single PHP worker from hammering the DB when Redis is down.
            // This caps damage per-worker; nginx/CDN handles global rate.
            return self::processLevelBackstop($action, $limit);
        }
        $allowed = $hits <= $limit;
        if ($allowed) {
            self::touchLastSuccess();
        } elseif (!$countDenied) {
            // F-290 opt-in: give the denied call's slot back.
            wp_cache_decr($cache_key, 1, 'bcc_throttle');
        }
        return $allowed;
    }

    /**
     * Process-level backstop — now ALWAYS fail-closed.
     *
     * The prior implementation allowed up to $limit calls per action per
     * PHP worker when Redis was unavailable. That "soft degrade" covered
     * the read-only, non-critical actions — but in practice it meant a
     * Redis outage silently relaxed abuse protection across the whole
     * fleet of PHP workers (each worker got its own budget), creating
     * an attacker-friendly window whenever infrastructure flapped.
     *
     * New policy: if Redis is unavailable AND we reached this path, the
     * action is denied outright. The isReady() gate at the top of allow()
     * also denies calls when no backend is available, so this path is
     * mostly dead code retained for completeness / future restructuring.
     *
     * @param string $action Action identifier.
     * @param int    $limit  (unused — retained for ABI stability)
     * @return bool Always false.
     */
    private static function processLevelBackstop(string $action, int $limit): bool
    {
        unset($limit); // parameter kept for signature stability

        self::$degraded = true;
        self::markSharedDegraded();

        self::logOnce('backstop_' . $action, static function () use ($action): void {
            \BCC\Core\Log\Logger::warning('[Throttle] Process-level backstop denied (Redis down)', [
                'action' => $action,
            ]);
        });

        return false;
    }

    /**
     * Invoke $logger only once per request for a given $key. Used to dedup
     * the high-volume "backend down" error lines so a Redis outage does not
     * generate hundreds of identical log entries per request lifecycle. The
     * callable indirection avoids building the log context (var_export, etc.)
     * on every suppressed call.
     */
    private static function logOnce(string $key, callable $logger): void
    {
        if (isset(self::$loggedOnce[$key])) {
            return;
        }
        self::$loggedOnce[$key] = true;
        if (class_exists('\\BCC\\Core\\Log\\Logger')) {
            $logger();
        }
    }

    /**
     * Default Cloudflare IPv4 ranges (as published at
     * https://www.cloudflare.com/ips-v4). Used as the fallback when
     * the site transient is empty. An operator may override via the
     * `bcc_trusted_proxy_ips` filter if their topology is different.
     */
    private const CF_IPV4_DEFAULT = [
        '173.245.48.0/20',
        '103.21.244.0/22',
        '103.22.200.0/22',
        '103.31.4.0/22',
        '141.101.64.0/18',
        '108.162.192.0/18',
        '190.93.240.0/20',
        '188.114.96.0/20',
        '197.234.240.0/22',
        '198.41.128.0/17',
        '162.158.0.0/15',
        '104.16.0.0/13',
        '104.24.0.0/14',
        '172.64.0.0/13',
        '131.0.72.0/22',
    ];

    /**
     * Default Cloudflare IPv6 ranges (https://www.cloudflare.com/ips-v6).
     */
    private const CF_IPV6_DEFAULT = [
        '2400:cb00::/32',
        '2606:4700::/32',
        '2803:f800::/32',
        '2405:b500::/32',
        '2405:8100::/32',
        '2a06:98c0::/29',
        '2c0f:f248::/32',
    ];

    /** Site transient key + TTL for the cached CF ranges. */
    private const CF_RANGES_TRANSIENT = 'bcc_cf_ip_ranges';
    private const CF_RANGES_TTL       = 604800; // 7 days.

    /**
     * The operator-declared trusted proxies (F-125): BCC_TRUSTED_PROXY_IPS
     * (comma-separated exact IPs), else the bcc_trusted_proxy_ips filter (an
     * array of IP literals; anything else is ignored, fail-closed). Empty when
     * none is declared — the production default.
     *
     * Public so bcc-trust's IpResolver resolves through THIS resolver when a
     * proxy is declared, instead of ignoring the setting (F-125).
     *
     * @return list<string>
     */
    public static function trustedProxies(): array
    {
        if (defined('BCC_TRUSTED_PROXY_IPS') && BCC_TRUSTED_PROXY_IPS !== '') {
            return array_map('trim', explode(',', (string) BCC_TRUSTED_PROXY_IPS));
        }

        /** @var mixed $filtered */
        $filtered = function_exists('apply_filters') ? apply_filters('bcc_trusted_proxy_ips', null) : null;
        if (is_array($filtered) && !empty($filtered)) {
            return array_values(array_filter(array_map(
                static fn($v) => is_string($v) ? trim($v) : '',
                $filtered
            )));
        }
        return [];
    }

    /**
     * The client IP as this resolver sees it (Modes 1–4: declared proxies,
     * then the Cloudflare opt-in, then REMOTE_ADDR). 'invalid_remote' when
     * REMOTE_ADDR is not a valid IP.
     *
     * Public for bcc-trust's IpResolver (F-125), which delegates here only
     * when trustedProxies() is non-empty.
     */
    public static function clientIp(): string
    {
        return self::getClientIp();
    }

    /**
     * Extract the real client IP behind reverse proxies.
     *
     * Four modes, in order of preference:
     *
     * 1. BCC_TRUSTED_PROXY_IPS constant defined → strict allowlist.
     * 2. `bcc_trusted_proxy_ips` filter returns a non-empty list → strict
     *    allowlist from the filter (hot-swappable without redeploy).
     * 3. REMOTE_ADDR falls inside the cached Cloudflare IPv4/IPv6 ranges
     *    AND CF-Connecting-IP is present → trust CF-Connecting-IP.
     *    Validation is NOT optional here — see C1 fix.
     * 4. Otherwise → REMOTE_ADDR. If production (WP_DEBUG off) and no
     *    trusted-proxy config was resolved, log an error once so the
     *    operator is alerted without crashing the site.
     *
     * This closes the CF-Connecting-IP spoof vector that let any direct
     * attacker bypass rate limits by sending a forged header.
     */
    private static function getClientIp(): string
    {
        $remoteAddr = $_SERVER['REMOTE_ADDR'] ?? '';

        if (!filter_var($remoteAddr, FILTER_VALIDATE_IP)) {
            return 'invalid_remote';
        }

        // ── Modes 1/2: declared trusted proxies (constant, else filter) ──
        // See trustedProxies(). When an allowlist exists, a request from a
        // listed proxy resolves through its X-Forwarded-For (right-walk);
        // any other request is treated as direct. Either way Mode 3 is not
        // consulted, exactly as before.
        $trusted = self::trustedProxies();
        if ($trusted !== []) {
            if (self::isTrustedProxy($remoteAddr, $trusted)) {
                $ip = self::extractProxyClientIp($trusted);
                if ($ip !== null) {
                    return $ip;
                }
            }

            // REMOTE_ADDR not in allowlist — treat request as direct.
            return $remoteAddr;
        }

        // ── Mode 3: Cloudflare auto-detect (operator opt-in + validated) ─
        // CF-Connecting-IP is only trusted when:
        //   (a) the operator has explicitly opted in via the
        //       BCC_BEHIND_CLOUDFLARE constant (or the 'bcc_behind_cloudflare'
        //       filter for hot-swappable config), AND
        //   (b) REMOTE_ADDR is actually in a published Cloudflare range.
        //
        // Without the opt-in gate, any site whose traffic happens to
        // transit a CF-proxied egress (shared SaaS hosts, cloud egress
        // pools) would trust a header the SITE was never behind CF for —
        // letting any attacker on that egress spoof arbitrary client IPs.
        // With the opt-in gate, operators who are actually behind CF get
        // the validated fast path and everyone else falls through to
        // Mode 4 (direct REMOTE_ADDR).
        $cfOptIn = (defined('BCC_BEHIND_CLOUDFLARE') && BCC_BEHIND_CLOUDFLARE)
            || (bool) apply_filters('bcc_behind_cloudflare', false);

        if (
            $cfOptIn
            && !empty($_SERVER['HTTP_CF_CONNECTING_IP'])
            && self::remoteAddrIsCloudflare($remoteAddr)
        ) {
            $cfIp = trim((string) $_SERVER['HTTP_CF_CONNECTING_IP']);
            if (filter_var($cfIp, FILTER_VALIDATE_IP)) {
                return $cfIp;
            }
        }

        // ── Mode 4: Direct / unconfigured ───────────────────────────────
        // Proxy headers present but REMOTE_ADDR is not Cloudflare AND no
        // trusted-proxy config is resolved → we must NOT trust those
        // headers. The log severity is keyed to wp_get_environment_type()
        // so only production pages ops; staging/development/local stay
        // at warning level to avoid alert fatigue from legitimate dev setups.
        if (
            !empty($_SERVER['HTTP_CF_CONNECTING_IP'])
            || !empty($_SERVER['HTTP_X_FORWARDED_FOR'])
            || !empty($_SERVER['HTTP_X_REAL_IP'])
        ) {
            $envType = function_exists('wp_get_environment_type')
                ? wp_get_environment_type()
                : 'production';

            if ($envType === 'production') {
                self::logMissingProxyConfig(
                    'Proxy headers present but REMOTE_ADDR not in BCC_TRUSTED_PROXY_IPS, '
                    . 'bcc_trusted_proxy_ips filter, or Cloudflare ranges — headers ignored.'
                );
            } else {
                self::warnMissingProxyConfig(
                    'proxy headers present without trusted-proxy config (env=' . $envType . ')'
                );
            }
        }

        return $remoteAddr;
    }

    /**
     * True when $remoteAddr falls inside any cached Cloudflare range.
     *
     * Ranges are cached as a site transient for 7 days to avoid any
     * per-request network or option I/O beyond a single transient read.
     */
    private static function remoteAddrIsCloudflare(string $remoteAddr): bool
    {
        $ranges = self::getCloudflareRanges();
        $isV4   = filter_var($remoteAddr, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;
        $list   = $isV4 ? ($ranges['v4'] ?? []) : ($ranges['v6'] ?? []);

        foreach ($list as $cidr) {
            if (self::ipInCidr($remoteAddr, $cidr)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Cached Cloudflare ranges. Falls back to the hardcoded defaults
     * when the transient is missing or malformed.
     *
     * @return array{v4: list<string>, v6: list<string>}
     */
    private static function getCloudflareRanges(): array
    {
        $cached = function_exists('get_site_transient')
            ? get_site_transient(self::CF_RANGES_TRANSIENT)
            : false;

        if (
            is_array($cached)
            && isset($cached['v4'], $cached['v6'])
            && is_array($cached['v4'])
            && is_array($cached['v6'])
        ) {
            /** @var array{v4: list<string>, v6: list<string>} $cached */
            return $cached;
        }

        $ranges = [
            'v4' => self::CF_IPV4_DEFAULT,
            'v6' => self::CF_IPV6_DEFAULT,
        ];

        if (function_exists('set_site_transient')) {
            set_site_transient(self::CF_RANGES_TRANSIENT, $ranges, self::CF_RANGES_TTL);
        }

        return $ranges;
    }

    /**
     * Match an IP literal against a CIDR block (IPv4 or IPv6).
     */
    private static function ipInCidr(string $ip, string $cidr): bool
    {
        if (strpos($cidr, '/') === false) {
            return $ip === $cidr;
        }
        [$subnet, $bitsStr] = explode('/', $cidr, 2);
        $bits = (int) $bitsStr;

        $ipBin  = @inet_pton($ip);
        $netBin = @inet_pton($subnet);
        if ($ipBin === false || $netBin === false) {
            return false;
        }
        if (strlen($ipBin) !== strlen($netBin)) {
            return false;
        }

        $fullBytes = intdiv($bits, 8);
        $remainder = $bits % 8;

        if ($fullBytes > 0 && substr($ipBin, 0, $fullBytes) !== substr($netBin, 0, $fullBytes)) {
            return false;
        }

        if ($remainder === 0) {
            return true;
        }

        $mask = (0xFF << (8 - $remainder)) & 0xFF;
        return (ord($ipBin[$fullBytes]) & $mask) === (ord($netBin[$fullBytes]) & $mask);
    }

    /**
     * Extract client IP from proxy headers (called only when proxy is trusted).
     *
     * SECURITY: deliberately does NOT consult HTTP_CF_CONNECTING_IP. That
     * header is Cloudflare-specific and is reserved for the Mode-3 CF
     * auto-detect path, which validates REMOTE_ADDR is in a published
     * Cloudflare range before trusting it. If a non-Cloudflare proxy is
     * allowlisted here (Modes 1/2) and that proxy fails to strip
     * CF-Connecting-IP, an attacker can spoof it through the proxy and
     * poison any IP's bucket. By restricting this extractor to standard
     * forwarding header (X-Forwarded-For), the explicit allowlist remains
     * safe even against proxies with sloppy header policies. Operators on
     * Cloudflare with an explicit BCC_TRUSTED_PROXY_IPS allowlist can rely
     * on X-Forwarded-For (which CF also sends). X-Real-IP is not consulted
     * (F-54): a client can send its own.
     *
     * @param list<string> $trusted the operator's trusted-proxy allowlist
     */
    private static function extractProxyClientIp(array $trusted): ?string
    {
        // X-Forwarded-For is walked from the RIGHT (F-54). Each proxy APPENDS
        // the peer it saw, so the leftmost entries are whatever the client
        // chose to send; taking entry [0] let any client behind a trusted
        // proxy pick its own bucket IP. Only TRUSTED hops are skipped: the
        // first untrusted hop IS the client as our edge saw it — returned if
        // it is a valid IP, otherwise null (caller falls back to REMOTE_ADDR).
        // The walk never continues left past a malformed hop, because
        // everything left of it is client-controlled.
        //
        // No X-Real-IP fallback: a client can send its own, and whether a
        // given proxy overwrites it is configuration we cannot see. When XFF
        // is missing or names only trusted proxies, the caller uses
        // REMOTE_ADDR.
        if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
            $hops = array_reverse(array_map('trim', explode(',', (string) $_SERVER['HTTP_X_FORWARDED_FOR'])));
            foreach ($hops as $hop) {
                if (self::isTrustedProxy($hop, $trusted)) {
                    continue;
                }
                return filter_var($hop, FILTER_VALIDATE_IP) ? $hop : null;
            }
        }
        return null;
    }

    /**
     * Is $ip one of the operator-declared trusted proxies? The ONE membership
     * test for both REMOTE_ADDR (Modes 1/2) and the X-Forwarded-For walk.
     * Exact-literal match for now; widen it here (e.g. CIDR) and both uses
     * follow.
     *
     * @param list<string> $trusted
     */
    private static function isTrustedProxy(string $ip, array $trusted): bool
    {
        return in_array($ip, $trusted, true);
    }

    /**
     * Log a one-time warning per request when proxy headers are present
     * but BCC_TRUSTED_PROXY_IPS is not configured.
     */
    private static function warnMissingProxyConfig(string $reason): void
    {
        static $warned = false;
        if ($warned) {
            return;
        }
        $warned = true;

        if (class_exists('\\BCC\\Core\\Log\\Logger')) {
            // F-607: a keyed fingerprint, not the address. This line answers
            // "is REMOTE_ADDR allowlisted?", and that question never needs
            // the address itself. ⚠ The key stays `remote_addr`: renaming it
            // to `remote_address` would make the Logger's substring match
            // treat it as a WALLET and fingerprint it as one.
            \BCC\Core\Log\Logger::warning('[Throttle] BCC_TRUSTED_PROXY_IPS not configured — ' . $reason
                . '. Rate limiting may be less effective. Define BCC_TRUSTED_PROXY_IPS in wp-config.php.', [
                'remote_addr' => \BCC\Core\Log\Logger::fingerprintIp((string) ($_SERVER['REMOTE_ADDR'] ?? '')),
            ]);
        }
    }

    /**
     * Log a one-time ERROR per request when production config is missing.
     *
     * Distinct from warnMissingProxyConfig() because on production
     * (WP_DEBUG off) spoofed proxy headers are an actively exploitable
     * misconfig, not a dev-time notice. We log-error instead of throwing
     * so the site stays up while ops is paged.
     */
    private static function logMissingProxyConfig(string $reason): void
    {
        static $errored = false;
        if ($errored) {
            return;
        }
        $errored = true;

        if (class_exists('\\BCC\\Core\\Log\\Logger')) {
            // F-607: fingerprinted, for the same reason as
            // warnMissingProxyConfig() above.
            \BCC\Core\Log\Logger::error('[Throttle] Trusted-proxy config missing in production — ' . $reason, [
                'remote_addr' => \BCC\Core\Log\Logger::fingerprintIp((string) ($_SERVER['REMOTE_ADDR'] ?? '')),
            ]);
        }
    }

    /**
     * Normalize an IP address to the network an anonymous bucket is keyed on.
     *
     * IPv4 → /24 (1.2.3.4 → 1.2.3.0).
     * IPv4-mapped IPv6 (::ffff:1.2.3.4, what a dual-stack socket reports for
     * an IPv4 peer) → that IPv4's /24. Masked as IPv6, every such client
     * would share ONE bucket ("::"), since the first 10 bytes are zero.
     * IPv6 → /48 (2001:db8:abcd:12::1 → 2001:db8:abcd::).
     * Invalid → returned as-is (md5 still hashes it safely).
     *
     * F-126 — why /48 and not /64. A /64 is usually one subscriber, but it is
     * not what an abuser holds: a site gets a /48 (RFC 6177), and a free
     * tunnel-broker account or a cheap VPS hands one out. Keyed at /64, one
     * /48 is 65,536 fresh buckets — the limit is meaningless and every bucket
     * is a new wp_options row. At /48 an address block costs the same per
     * bucket as an IPv4 /24, and this matches bcc-trust's RateLimiter, which
     * has keyed IPv6 at /48 since it was written. The cost is the IPv4 /24
     * trade-off again: unrelated anonymous visitors in one /48 (a carrier
     * pool, an office) share a bucket. That only affects anonymous traffic:
     * signed-in callers are keyed per account.
     */
    private static function normalizeIpToSubnet(string $ip): string
    {
        // IPv4: mask to /24
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $parts = explode('.', $ip);
            $parts[3] = '0';
            return implode('.', $parts);
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            // $ip is validated above, so inet_pton()/inet_ntop() cannot fail
            // in practice. Fail safe by returning the unnormalized IP: rate
            // limiting still works, just at a finer granularity.
            $packed = inet_pton($ip);
            if ($packed === false || strlen($packed) !== 16) {
                return $ip;
            }

            // IPv4-mapped (::ffff:a.b.c.d): key on the IPv4 /24.
            if (substr($packed, 0, 12) === str_repeat("\0", 10) . "\xff\xff") {
                $v4 = inet_ntop(substr($packed, 12, 4));
                return $v4 === false ? $ip : self::normalizeIpToSubnet($v4);
            }

            // Keep the first 6 bytes (/48), zero the subnet-ID and host part.
            $ntop = inet_ntop(substr($packed, 0, 6) . str_repeat("\0", 10));
            return $ntop === false ? $ip : $ntop;
        }

        return $ip;
    }
}
