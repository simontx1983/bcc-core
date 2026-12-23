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
 *   local_oc    "group:key" => value: THIS request's in-memory copy of every
 *               other object-cache group (the group deny list's generation
 *               and list among them), with the same rules: wp_cache_get()
 *               answers from it unless forced and keeps a hit, a miss is
 *               not kept, and this request's own set/add/incr/delete update
 *               it. Another request's writes reach only the shared store.
 *   nonopen_db  list<int>: the non-open group ids the DATABASE holds. The
 *               deny-list query (PeepSoGroupRepository::
 *               getNonOpenGroupIdsStrict()) is answered from it, newest id
 *               first as its ORDER BY asks, without consuming `results`
 *   nonopen_fail true: that query fails (query() returns false)
 *   nonopen_sql list<string> every deny-list query, rendered (kept out of
 *               `sql`, which holds the trending repository's statements)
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
 *               e.g. a bust) that returns one of those; it receives the
 *               rendered SQL, so an answer can depend on what it excludes
 *   sql         list<string> every statement query() received, rendered
 *
 * The object-cache functions below replace object-cache-stubs.php's (they
 * are defined first) with the same shared store plus the per-request copy.
 * wp_cache_add() (the refresh lock) adds only a key not in the shared store.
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
    if (!function_exists('bcc_test_pt_local_put')) {
        /**
         * Keep $value in THIS request's copy: group `transient` in `local`
         * (keyed as get_transient() keys it), every other group in
         * `local_oc`.
         *
         * @param mixed $value
         */
        function bcc_test_pt_local_put(string $key, string $group, $value): void
        {
            if ($group === 'transient') {
                $GLOBALS['__pt']['local'][$key] = $value;
                return;
            }
            $GLOBALS['__pt']['local_oc'][$group . ':' . $key] = $value;
        }

        function bcc_test_pt_local_drop(string $key, string $group): void
        {
            if ($group === 'transient') {
                unset($GLOBALS['__pt']['local'][$key]);
                return;
            }
            unset($GLOBALS['__pt']['local_oc'][$group . ':' . $key]);
        }

        /** @return array{0: bool, 1: mixed} found, value */
        function bcc_test_pt_local_get(string $key, string $group): array
        {
            $copy = $group === 'transient' ? ($GLOBALS['__pt']['local'] ?? []) : ($GLOBALS['__pt']['local_oc'] ?? []);
            $k    = $group === 'transient' ? $key : $group . ':' . $key;
            return array_key_exists($k, $copy) ? [true, $copy[$k]] : [false, null];
        }
    }

    if (!function_exists('wp_cache_get')) {
        /**
         * object-cache-stubs.php's read, plus the drop-in's per-request copy
         * (trap 23), as Redis Object Cache's get() does it: an UNFORCED read
         * answers from this request's copy first; a forced one reads the
         * shared store; a hit from the shared store, forced or not, is kept
         * in the copy (add_to_internal_cache), a miss is not.
         *
         * @return mixed
         */
        function wp_cache_get(string $key, string $group = '', bool $force = false)
        {
            if (!$force) {
                [$found, $value] = bcc_test_pt_local_get($key, $group);
                if ($found) {
                    return $value;
                }
            }
            $k = $group . ':' . $key;
            if (!array_key_exists($k, \BccTestPersistentCache::$store)) {
                return false;
            }
            $value = \BccTestPersistentCache::$store[$k];
            if (is_int($value) && \BccTestPersistentCache::$stringifyIntsOnGet) {
                $value = (string) $value;
            }
            bcc_test_pt_local_put($key, $group, $value);
            return $value;
        }
    }

    if (!function_exists('wp_cache_set')) {
        /** @param mixed $value */
        function wp_cache_set(string $key, $value, string $group = '', int $ttl = 0): bool
        {
            \BccTestPersistentCache::$store[$group . ':' . $key] = $value;
            bcc_test_pt_local_put($key, $group, $value);
            return true;
        }
    }

    if (!function_exists('wp_cache_add')) {
        /** @param mixed $value */
        function wp_cache_add(string $key, $value, string $group = '', int $ttl = 0): bool
        {
            $k = $group . ':' . $key;
            if (array_key_exists($k, \BccTestPersistentCache::$store)) {
                return false;
            }
            \BccTestPersistentCache::$store[$k] = $value;
            bcc_test_pt_local_put($key, $group, $value);
            if (isset($GLOBALS['__pt']['on_lock']) && $GLOBALS['__pt']['on_lock'] instanceof \Closure) {
                ($GLOBALS['__pt']['on_lock'])();
            }
            return true;
        }
    }

    if (!function_exists('wp_cache_delete')) {
        function wp_cache_delete(string $key, string $group = ''): bool
        {
            unset(\BccTestPersistentCache::$store[$group . ':' . $key]);
            bcc_test_pt_local_drop($key, $group);
            return true;
        }
    }

    if (!function_exists('wp_cache_incr')) {
        /** @return int|false Redis INCR: on the shared value; a missing key starts at 0 */
        function wp_cache_incr(string $key, int $offset = 1, string $group = '')
        {
            $k       = $group . ':' . $key;
            $current = \BccTestPersistentCache::$store[$k] ?? null;
            $next    = (is_numeric($current) ? (int) $current : 0) + $offset;
            \BccTestPersistentCache::$store[$k] = $next;
            bcc_test_pt_local_put($key, $group, $next);
            return $next;
        }
    }

    require_once __DIR__ . '/object-cache-stubs.php';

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
            $mine   = $GLOBALS['__pt']['local'] ?? [];
            $mineOc = $GLOBALS['__pt']['local_oc'] ?? [];
            $GLOBALS['__pt']['local']    = [];
            $GLOBALS['__pt']['local_oc'] = [];
            try {
                return $fn();
            } finally {
                $GLOBALS['__pt']['local']    = $mine;
                $GLOBALS['__pt']['local_oc'] = $mineOc;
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
                if (preg_match("/\bp\.post_type\s*=\s*'peepso-group'/", $sql) === 1) {
                    return $this->answerNonOpenQuery($sql);
                }
                $GLOBALS['__pt']['sql'][] = $sql;
                if (count($GLOBALS['__pt']['sql']) > 50) {
                    // No test here runs this many: a recount that never ends fails, it does not hang.
                    throw new \LogicException('more than 50 statements: the recount does not stop');
                }
                $outcome = array_shift($GLOBALS['__pt']['results']);
                if ($outcome instanceof \Closure) {
                    $outcome = $outcome($sql);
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

            /** The deny-list query, answered from the database model `nonopen_db`. */
            private function answerNonOpenQuery(string $sql): int|false
            {
                $GLOBALS['__pt']['nonopen_sql'][] = $sql;
                if (!empty($GLOBALS['__pt']['nonopen_fail'])) {
                    return false;
                }
                $this->last_error = '';
                $ids = array_map('intval', $GLOBALS['__pt']['nonopen_db'] ?? []);
                rsort($ids); // ORDER BY p.ID DESC
                $this->last_result = array_map(static fn (int $id): object => (object) ['ID' => (string) $id], $ids);
                return count($ids);
            }

            /** @return list<mixed> column $x of the last result */
            public function get_col(?string $query = null, int $x = 0): array
            {
                $out = [];
                foreach ($this->last_result ?? [] as $row) {
                    $values = array_values((array) $row);
                    $out[]  = $values[$x] ?? null;
                }
                return $out;
            }
        }
    }
}
