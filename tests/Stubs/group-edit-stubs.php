<?php
/**
 * Stubs for PeepSoGroupWriterEditTest: PeepSo's group model as it is written (which field goes to the
 * post, which to the meta table, and that it answers nothing), and WordPress around it: slashes, an
 * object cache for posts, save filters. Loaded only inside a PHPUnit subprocess.
 *
 *   $GLOBALS['__ge']  busy        list<string>    lock keys somebody else holds
 *                     locks       list<string>    "+key" / "-key", in order
 *                     waited      ?\Closure       what somebody else did before the lock was free
 *                     dir         string          the community's picture folder, with a separator
 *                     cache       array<int, WP_Post>
 *                     filter      ?\Closure       what the save filters do to a (slashed) text
 *                     lose        list<string>    'privacy' / 'file': that write does not happen
 *                     throw       bool            a listener on the saved post, or on the removed cover file, throws
 *                     sent        list<array>     what reached PeepSoGroup::update()
 *                     request     list<array>     $_POST as the listeners on the saved post saw it
 *                     saved       list<array>     [hook, id, name the listener sees], in order
 *                     actions     list<array>     every other do_action() call
 */

declare(strict_types=1);

namespace BCC\Core\DB {
    final class AdvisoryLock
    {
        public static function acquire(string $key, int $wait): bool
        {
            if (in_array($key, $GLOBALS['__ge']['busy'], true)) {
                return false;
            }
            if ($GLOBALS['__ge']['waited'] !== null) {
                $GLOBALS['__ge']['waited']();
            }
            $GLOBALS['__ge']['locks'][] = '+' . $key;

            return true;
        }

        public static function release(string $key): void
        {
            $GLOBALS['__ge']['locks'][] = '-' . $key;
        }
    }
}

namespace BCC\Core\Log {
    final class Logger
    {
        /** @param array<string, mixed> $context */
        public static function warning(string $message, array $context = []): void
        {
        }

        /** @param array<string, mixed> $context */
        public static function error(string $message, array $context = []): void
        {
        }
    }
}

namespace {
    require_once __DIR__ . '/pdo-wpdb.php';

    final class WP_Post
    {
        public string $post_type = 'peepso-group';

        public function __construct(public int $ID, public string $post_title, public string $post_content)
        {
        }
    }

    final class PeepSoGroup
    {
        private int $id = 0;

        public function __construct(int $groupId)
        {
            global $wpdb;
            $wpdb->query("SELECT ID FROM {$wpdb->posts} WHERE ID = {$groupId} AND post_type = 'peepso-group' AND post_status <> 'trash'");
            $this->id = (int) ($wpdb->last_result[0]->ID ?? 0);
        }

        public function get(string $property): int
        {
            return $property === 'id' ? $this->id : throw new \LogicException($property);
        }

        /** @param array<string, string|int> $data */
        public function update(array $data): void
        {
            global $wpdb;
            $GLOBALS['__ge']['sent'][] = $data;
            if (array_keys($data) !== ['privacy']) {
                throw new \LogicException('PeepSo stores everything but the privacy with the whole post');
            }
            if (!in_array('privacy', $GLOBALS['__ge']['lose'], true)) {
                $wpdb->query($wpdb->prepare("UPDATE {$wpdb->postmeta} SET meta_value = %s WHERE post_id = %d AND meta_key = 'peepso_group_privacy'", $data['privacy'], $this->id));
            }
        }

        public function get_image_dir(): string
        {
            return $GLOBALS['__ge']['dir'];
        }

        public function delete_cover_photo(): bool
        {
            global $wpdb;
            $file = $this->get_image_dir() . $this->meta('peepso_group_cover_hash') . '-cover.jpg';
            $had  = file_exists($file);
            if ($had && !in_array('file', $GLOBALS['__ge']['lose'], true)) {
                unlink($file);
            }
            if ($GLOBALS['__ge']['throw']) {
                throw new \RuntimeException('a listener failed');
            }
            $wpdb->query("DELETE FROM {$wpdb->postmeta} WHERE post_id = {$this->id} AND meta_key = 'group_cover_photo'");

            return $had;
        }

        private function meta(string $key): string
        {
            global $wpdb;
            $wpdb->query("SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = {$this->id} AND meta_key = '{$key}'");

            return (string) ($wpdb->last_result[0]->meta_value ?? '');
        }
    }

    function wp_slash(string $value): string
    {
        return addslashes($value);
    }

    function wp_unslash(string $value): string
    {
        return stripslashes($value);
    }

    /** WordPress runs the save filters on slashed text. */
    function sanitize_post_field(string $field, string $value, int $postId, string $context): string
    {
        if ($context !== 'db') {
            throw new \LogicException('only the save filters');
        }
        $filter = $GLOBALS['__ge']['filter'];

        return $filter === null ? $value : $filter($value, $field);
    }

    function current_time(string $type, bool $gmt = false): string
    {
        return $type === 'mysql' ? ($gmt ? '2026-01-02 08:00:00' : '2026-01-02 03:00:00') : throw new \LogicException($type);
    }

    function wp_after_insert_post(WP_Post $post, bool $update, ?WP_Post $before): void
    {
        do_action('wp_after_insert_post', $post->ID, $post, $update);
        $GLOBALS['__ge']['before'] = $before?->post_title;
    }

    function get_post(int $id): ?WP_Post
    {
        global $wpdb;
        if (!isset($GLOBALS['__ge']['cache'][$id])) {
            if ($wpdb->query("SELECT ID, post_title, post_content FROM {$wpdb->posts} WHERE ID = {$id}") !== 1) {
                return null;
            }
            $row = $wpdb->last_result[0];
            $GLOBALS['__ge']['cache'][$id] = new WP_Post((int) $row->ID, (string) $row->post_title, (string) $row->post_content);
        }

        return $GLOBALS['__ge']['cache'][$id];
    }

    function clean_post_cache(int $id): void
    {
        unset($GLOBALS['__ge']['cache'][$id]);
    }

    function do_action(string $hook, mixed ...$args): void
    {
        if (preg_match('/^(edit_post|save_post|wp_insert_post|wp_after_insert_post)/', $hook) !== 1) {
            $GLOBALS['__ge']['actions'][] = [$hook, ...$args];

            return;
        }
        $GLOBALS['__ge']['request'][] = $_POST;
        $GLOBALS['__ge']['saved'][]   = [$hook, $args[0], $args[1]->post_title];
        if ($GLOBALS['__ge']['throw']) {
            throw new \RuntimeException('a listener failed');
        }
    }
}
