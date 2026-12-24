<?php
/**
 * Stubs for PeepSoStatusWriterRepostSeamTest (F-346).
 *
 * ⚠⚠ SUBPROCESS-ONLY. This declares `\PeepSoActivity`, a class that exists
 * for real whenever PeepSo is loaded; a declaration cannot be undone and the
 * first one wins for the rest of the process. The consuming test is
 * `#[RunTestsInSeparateProcesses]` + `#[PreserveGlobalState(false)]`.
 *
 * `add_post()` is a SPY as well as a stub: what the writer must get right is
 * the `$extra` it HANDS OVER, which no return value can show. PeepSo decides
 * `act_access` from `$extra['act_access']` if present and otherwise falls
 * back to the author's PROFILE level, so "did we pass it, and what" is the
 * whole behaviour under test.
 *
 * The functions below are shadowed inside `BCC\Core\PeepSo` rather than
 * globally: PHP resolves an unqualified call to the current namespace first,
 * and a global declaration would be the shared-WordPress-function trap this
 * suite warns about elsewhere.
 *
 * Fixture ($GLOBALS['__bcc_swa']):
 *   meta[<uid>]  => mixed  stored peepso_last_used_post_privacy (omit = unset)
 *   add_post     => list<array{owner: int, author: int, extra: array}>  spy log
 */

declare(strict_types=1);

namespace {
    if (!class_exists('PeepSoActivity', false)) {
        class PeepSoActivity
        {
            public const MODULE_ID = 1;

            private static ?self $instance = null;

            public static function get_instance(): self
            {
                return self::$instance ??= new self();
            }

            /**
             * @param array<string, mixed> $extra
             * @return int
             */
            public function add_post($owner, $author, $content, $extra = array())
            {
                unset($content);
                $GLOBALS['__bcc_swa']['add_post'][] = [
                    'owner'  => (int) $owner,
                    'author' => (int) $author,
                    'extra'  => is_array($extra) ? $extra : [],
                ];

                return 4242; // a plausible wp_post id
            }
        }
    }

    // Minimal $wpdb: resolveActIdForPost() runs AFTER add_post(), so it only
    // has to not fatal. It returns a non-zero act_id so create() reports
    // success and the test reads a realistic result shape.
    // attachToGroup()'s writer drops the post's meta cache after a write.
    if (!\function_exists('wp_cache_delete')) {
        /** @param int|string $key */
        function wp_cache_delete($key, string $group = ''): bool
        {
            unset($key, $group);

            return true;
        }
    }

    if (!isset($GLOBALS['__bcc_swa_wpdb_installed'])) {
        $GLOBALS['__bcc_swa_wpdb_installed'] = true;
        $GLOBALS['wpdb'] = new class {
            public string $prefix = 'wp_';
            public string $postmeta = 'wp_postmeta';
            public string $usermeta = 'wp_usermeta';
            public string $last_error = '';
            public int $insert_id = 0;
            /** @var list<object> */
            public array $last_result = [];

            /**
             * The group privacy read (PeepSoGroupPrivacy, F-460) that
             * attachToGroup() stamps from: a successful read with no
             * privacy row, so the group reads open. No test here asserts
             * the stamp; GroupSyndicationGateTest does. attachToGroup()'s
             * single-row writes succeed (one row inserted, with an id).
             *
             * @param string $sql
             */
            public function query($sql): int
            {
                $this->last_error  = '';
                $this->last_result = [];
                if (str_contains((string) $sql, 'FROM wp_usermeta')) {
                    foreach ($GLOBALS['__bcc_swa']['meta'] ?? [] as $userId => $value) {
                        $this->last_result[] = (object) [
                            'user_id'    => (string) $userId,
                            'meta_key'   => 'peepso_last_used_post_privacy',
                            'meta_value' => (string) $value,
                        ];
                    }

                    return count($this->last_result);
                }
                if (str_starts_with(ltrim((string) $sql), 'INSERT INTO wp_postmeta')) {
                    $this->insert_id++;

                    return 1;
                }

                return 0;
            }

            /** @param mixed ...$args */
            public function prepare(string $sql, ...$args): string
            {
                unset($args);

                return $sql;
            }

            /** @param string $sql */
            public function get_var($sql): string
            {
                unset($sql);

                return '777';
            }
        };
    }
}

namespace BCC\Core\PeepSo {
    if (!\function_exists('BCC\Core\PeepSo\remove_filter')) {
        function remove_filter(string $hook, mixed $cb, int $priority = 10): bool
        {
            unset($hook, $cb, $priority);

            return true;
        }
    }

    // attachToGroup() reads post meta on the group path.
    if (!\function_exists('BCC\Core\PeepSo\get_post_meta')) {
        /** @return mixed */
        function get_post_meta($postId, $key = '', $single = false)
        {
            unset($postId, $key, $single);

            return '';
        }
    }

    if (!\function_exists('BCC\Core\PeepSo\update_post_meta')) {
        function update_post_meta($postId, $key, $value): bool
        {
            unset($postId, $key, $value);

            return true;
        }
    }

    if (!\function_exists('BCC\Core\PeepSo\do_action')) {
        function do_action($hook, ...$args): void
        {
            unset($hook, $args);
        }
    }
}
