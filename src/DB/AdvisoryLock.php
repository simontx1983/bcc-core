<?php

namespace BCC\Core\DB;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * MySQL session-scoped advisory locks.
 *
 * Thin wrapper around `GET_LOCK` / `RELEASE_LOCK` so service classes do not
 * touch `$wpdb` directly. Locks are session-scoped: MySQL releases them
 * automatically when the connection drops, which means a crashed PHP worker
 * cannot leave a stale lock behind. That property is what makes these the
 * right primitive for cron deduplication and for narrowing race windows
 * around critical sections.
 *
 * NOT a substitute for the wp_options/object-cache lock used by
 * `BCC\PeepSo\Repositories\LockRepository` — that one survives PHP crashes
 * via TTL self-healing and is the right tool when you need a lock to outlive
 * the request that took it. Use this when you want the opposite: automatic
 * release on disconnect.
 *
 * A lock name counts for the whole database server, so the name sent there
 * carries the site: see {@see self::nameOnServer()}. Callers pass their own
 * plain key, and release with the same key.
 *
 * Class is non-final by design so plugin-specific lock classes can extend it
 * to add domain-flavoured key namespacing while inheriting the primitive.
 */
class AdvisoryLock
{
    /** MySQL refuses a longer lock name. */
    private const MAX_NAME = 64;

    /** Hex characters that stand for the site, and for a key too long to send whole. */
    private const SITE_LENGTH = 12;
    private const HASH_LENGTH = 16;

    /**
     * Keys whose plain name bcc-trust also uses in SQL of its own, to release
     * the lock or to ask whether this connection holds it. Under another name
     * that SQL would miss the lock, so these are sent as they are until
     * bcc-trust asks nameOnServer() too.
     */
    private const PLAIN_KEYS       = ['bcc_vrl_append', 'bcc_disputes_auto_resolve', 'bcc_disputes_reconcile'];
    private const PLAIN_KEY_PREFIX = 'bcc_ann_pin_';

    /**
     * The name a key has on the database server: the site, then the key.
     *
     * The site is the database name and the table prefix together. One server
     * can hold several databases, and one database several sites, so neither
     * is enough alone. Only a hash of the two is sent.
     *
     * A key too long for the limit keeps its start and gets a hash of the
     * whole key, so two long keys never meet by being cut.
     *
     * Without a database name (some test doubles) the key stays as it is.
     */
    public static function nameOnServer(string $key): string
    {
        global $wpdb;

        // Protected in wpdb and served by __get(), like dbh in TransactionState.
        $database = isset($wpdb->dbname) ? (string) $wpdb->dbname : '';
        if ($database === ''
            || in_array($key, self::PLAIN_KEYS, true)
            || str_starts_with($key, self::PLAIN_KEY_PREFIX)
        ) {
            return $key;
        }

        $site = substr(hash('sha256', $database . '|' . $wpdb->prefix), 0, self::SITE_LENGTH) . ':';
        $room = self::MAX_NAME - strlen($site);
        if (strlen($key) <= $room) {
            return $site . $key;
        }

        // Whole characters only: a cut one would not be valid text.
        $start = (string) preg_replace('/[^A-Za-z0-9_:.-]/', '_', $key);

        return $site . substr($start, 0, $room - self::HASH_LENGTH - 1)
            . ':' . substr(hash('sha256', $key), 0, self::HASH_LENGTH);
    }

    /**
     * Acquire a MySQL advisory lock.
     *
     * @param string $key     The caller's key; the site is added here.
     * @param int    $timeout Seconds to wait for the lock (0 = non-blocking).
     * @return bool True if acquired, false if held by another session or on error.
     */
    public static function acquire(string $key, int $timeout = 0): bool
    {
        global $wpdb;
        // Distinguish NULL (driver/permission error) from 0 (held by peer).
        // Prior (int)-cast collapsed both to 0, so transient MySQL errors
        // silently became "locked elsewhere" and cron handlers no-op'd
        // indefinitely without any log trail. Explicit null-check surfaces
        // the failure class so callers (and operators) can react.
        $raw = $wpdb->get_var(
            $wpdb->prepare('SELECT GET_LOCK(%s, %d)', self::nameOnServer($key), $timeout)
        );
        if ($raw === null) {
            if (class_exists('\\BCC\\Core\\Log\\Logger')) {
                \BCC\Core\Log\Logger::error('[bcc-core] AdvisoryLock::acquire GET_LOCK returned NULL', [
                    'key'     => $key,
                    'timeout' => $timeout,
                    'db_error' => $wpdb->last_error,
                ]);
            }
            return false;
        }
        return (int) $raw === 1;
    }

    /**
     * Release a MySQL advisory lock previously acquired by this session,
     * by the key it was acquired with.
     *
     * RELEASE_LOCK return values:
     *   - 1    → lock was held by this session and is now released.
     *   - 0    → lock exists but was not held by this session (no-op).
     *   - NULL → lock did not exist, OR the driver errored.
     *
     * The 0 path is not an error — releasing a lock you do not own is
     * normal for finally-block semantics.  The NULL path is ambiguous on
     * MySQL: "did not exist" looks identical to "driver error" at this
     * call site.  We log the last_error text when it is non-empty so a
     * genuine driver failure is traceable; a clean "did not exist" NULL
     * leaves last_error blank and stays silent.
     */
    public static function release(string $key): void
    {
        global $wpdb;
        $raw = $wpdb->get_var(
            $wpdb->prepare('SELECT RELEASE_LOCK(%s)', self::nameOnServer($key))
        );

        if ($raw === null && !empty($wpdb->last_error)) {
            if (class_exists('\\BCC\\Core\\Log\\Logger')) {
                \BCC\Core\Log\Logger::error('[bcc-core] AdvisoryLock::release RELEASE_LOCK errored', [
                    'key'      => $key,
                    'db_error' => (string) $wpdb->last_error,
                ]);
            }
        }
    }
}
