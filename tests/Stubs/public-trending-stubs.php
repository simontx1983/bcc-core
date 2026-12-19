<?php
/**
 * Doubles for PublicTrendingHashtagsTest (F-168): the REAL
 * PeepSoHashtagRepository::getTrendingPubliclyVisible(), with $wpdb and the
 * transient API faked.
 *
 * $GLOBALS['__pt'] drives them:
 *   transients  key => value: the SHARED store every request sees
 *               (delete_transient() removes it)
 *   local       key => value: THIS request's in-memory copy. get_transient()
 *               answers from it first and keeps a hit there (a miss is not
 *               kept), as the Redis drop-in does (CONVENTIONS trap 23); a
 *               forced wp_cache_get() hit is kept there too; with
 *               no persistent object cache WordPress pins an autoloaded
 *               transient the same way, in the request's options. Our own
 *               set/delete update it; another request's do not (trap 48:
 *               bcc_test_pt_in_another_request()).
 *   ext         false = no persistent object cache (wp_using_ext_object_cache);
 *               default true
 *   fail_set    key => true: set_transient() for that key fails, writes nothing
 *   on_lock     a Closure run right after wp_cache_add() takes a free key
 *               (to act between a stale read and its recount)
 *   ttl         key => seconds the last set_transient() asked for
 *   sets        list<array{0: string, 1: mixed}> every set_transient() call,
 *               in order (key, value)
 *   results     list of scripted query outcomes, consumed one per query():
 *               a list<object> (rows), false (query() fails), or
 *               ['error' => '...'] (query() "succeeds" but sets last_error),
 *               or a Closure run when its query arrives (to act mid-query,
 *               e.g. a bust) that returns one of those
 *   sql         list<string> every statement query() received, rendered
 *
 * wp_cache_add() (the refresh lock) is backed by the shared in-memory
 * object cache (object-cache-stubs.php): it adds only a key not present.
 * A transient is also mirrored there under group `transient`, where
 * WordPress keeps transients when a persistent object cache is in use, so
 * a forced `wp_cache_get($key, 'transient', true)` reads the shared store
 * and an unforced one answers from `local` first (wp_cache_get() below).
 *
 * Required from setUp() of a #[RunTestsInSeparateProcesses] class, never at
 * file scope.
 */

declare(strict_types=1);

namespace {
    if (!function_exists('wp_cache_get')) {
        /**
         * object-cache-stubs.php's read, plus the drop-in's per-request copy
         * of a transient (trap 23), as Redis Object Cache's get() does it:
         * an UNFORCED read in group `transient` answers from `local` first,
         * as get_transient() does; a forced one reads the shared store; a
         * hit from the shared store, forced or not, is kept in `local`
         * (add_to_internal_cache), a miss is not.
         *
         * @return mixed
         */
        function wp_cache_get(string $key, string $group = '', bool $force = false)
        {
            if ($group === 'transient' && !$force
                && isset($GLOBALS['__pt']['local']) && array_key_exists($key, $GLOBALS['__pt']['local'])
            ) {
                return $GLOBALS['__pt']['local'][$key];
            }
            $k = $group . ':' . $key;
            if (!array_key_exists($k, \BccTestPersistentCache::$store)) {
                return false;
            }
            $value = \BccTestPersistentCache::$store[$k];
            if (is_int($value) && \BccTestPersistentCache::$stringifyIntsOnGet) {
                $value = (string) $value;
            }
            if ($group === 'transient') {
                $GLOBALS['__pt']['local'][$key] = $value;
            }
            return $value;
        }
    }

    require_once __DIR__ . '/object-cache-stubs.php';

    if (!function_exists('wp_cache_add')) {
        /** @param mixed $value */
        function wp_cache_add(string $key, $value, string $group = '', int $ttl = 0): bool
        {
            $k = $group . ':' . $key;
            if (array_key_exists($k, \BccTestPersistentCache::$store)) {
                return false;
            }
            \BccTestPersistentCache::$store[$k] = $value;
            if (isset($GLOBALS['__pt']['on_lock']) && $GLOBALS['__pt']['on_lock'] instanceof \Closure) {
                ($GLOBALS['__pt']['on_lock'])();
            }
            return true;
        }
    }

    if (!function_exists('wp_using_ext_object_cache')) {
        function wp_using_ext_object_cache(): bool
        {
            return (bool) ($GLOBALS['__pt']['ext'] ?? true);
        }
    }

    if (!function_exists('wp_json_encode')) {
        /** @param mixed $value */
        function wp_json_encode($value, int $flags = 0): string|false
        {
            return json_encode($value, $flags);
        }
    }

    if (!function_exists('get_transient')) {
        /** @return mixed */
        function get_transient(string $key)
        {
            if (isset($GLOBALS['__pt']['local']) && array_key_exists($key, $GLOBALS['__pt']['local'])) {
                return $GLOBALS['__pt']['local'][$key];
            }
            $value = $GLOBALS['__pt']['transients'][$key] ?? false;
            if ($value !== false) {
                $GLOBALS['__pt']['local'][$key] = $value; // a hit is kept; a miss is not
            }
            return $value;
        }
    }
    if (!function_exists('set_transient')) {
        /** @param mixed $value */
        function set_transient(string $key, $value, int $ttl = 0): bool
        {
            if (!empty($GLOBALS['__pt']['fail_set'][$key])) {
                return false;
            }
            $GLOBALS['__pt']['transients'][$key] = $value;
            $GLOBALS['__pt']['local'][$key]      = $value;
            $GLOBALS['__pt']['ttl'][$key]        = $ttl;
            $GLOBALS['__pt']['sets'][]           = [$key, $value];
            \BccTestPersistentCache::$store['transient:' . $key] = $value;
            return true;
        }
    }
    if (!function_exists('delete_transient')) {
        function delete_transient(string $key): bool
        {
            $had = array_key_exists($key, $GLOBALS['__pt']['transients']);
            unset($GLOBALS['__pt']['transients'][$key], $GLOBALS['__pt']['local'][$key]);
            unset(\BccTestPersistentCache::$store['transient:' . $key]);
            return $had;
        }
    }

    if (!function_exists('bcc_test_pt_in_another_request')) {
        /**
         * Run $fn as ANOTHER request would (trap 48): with its own, empty
         * in-memory copy, so what it writes reaches only the shared store.
         * This request's copy is put back afterwards, untouched.
         */
        function bcc_test_pt_in_another_request(\Closure $fn): mixed
        {
            $mine = $GLOBALS['__pt']['local'] ?? [];
            $GLOBALS['__pt']['local'] = [];
            try {
                return $fn();
            } finally {
                $GLOBALS['__pt']['local'] = $mine;
            }
        }
    }

    if (!class_exists('PublicTrendingFakeWpdb', false)) {
        final class PublicTrendingFakeWpdb
        {
            public string $prefix   = 'wp_';
            public string $posts    = 'wp_posts';
            public string $postmeta = 'wp_postmeta';
            public string $options  = 'wp_options';
            public string $last_error = '';
            /** @var list<object>|null */
            public ?array $last_result = null;

            /** @param mixed ...$args */
            public function prepare(string $query, ...$args): string
            {
                $next = 0;
                $sql  = (string) preg_replace_callback('/%%|%[ds]/', static function (array $m) use (&$next, $args): string {
                    if ($m[0] === '%%') {
                        return '%';
                    }
                    $value = $args[$next++] ?? '<<UNBOUND>>';
                    return $m[0] === '%d' ? (string) (int) $value : "'" . (string) $value . "'";
                }, $query);
                \PHPUnit\Framework\TestCase::assertSame(count($args), $next, 'every bound argument must have a placeholder');
                return (string) preg_replace('/\s+/', ' ', $sql);
            }

            public function esc_like(string $text): string
            {
                return addcslashes($text, '_%\\');
            }

            /** @return int|false */
            public function query(string $sql)
            {
                $GLOBALS['__pt']['sql'][] = $sql;
                $outcome = array_shift($GLOBALS['__pt']['results']);
                if ($outcome instanceof \Closure) {
                    $outcome = $outcome();
                }
                if ($outcome === false || $outcome === null) {
                    // A failure path that leaves last_result STALE, like wpdb's !ready guard.
                    return false;
                }
                if (is_array($outcome) && isset($outcome['error'])) {
                    $this->last_error = (string) $outcome['error'];
                    return 0;
                }
                $this->last_result = $outcome;
                return count($outcome);
            }
        }
    }
}
