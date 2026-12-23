<?php
/**
 * Stubs for PeepSoGroupWriterEditTest: PeepSo's group model as it is written (which field goes to the
 * post, which to the meta table, and that it answers nothing), and WordPress around it: slashes, an
 * object cache for posts, save filters. Loaded only inside a PHPUnit subprocess.
 *
 *   $GLOBALS['__ge']  busy        list<string>    lock keys somebody else holds
 *                     locks       list<string>    "+key" / "-key", in order
 *                     dir         string          the community's picture folder, with a separator
 *                     cache       array<int, WP_Post>
 *                     filter      ?\Closure       what the save filters do to a (slashed) text
 *                     lose        list<string>    'text' / 'privacy' / 'file': that write does not happen
 *                     throw       bool            the post write throws
 *                     sent        list<array>     what reached PeepSoGroup::update()
 *                     request     list<array>     $_POST as wp_update_post() saw it
 *                     actions     list<array>     do_action() calls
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
            $post = ['ID' => $this->id];
            foreach ($data as $key => $value) {
                if ($key === 'privacy') {
                    if (!in_array('privacy', $GLOBALS['__ge']['lose'], true)) {
                        $wpdb->query($wpdb->prepare("UPDATE {$wpdb->postmeta} SET meta_value = %s WHERE post_id = %d AND meta_key = 'peepso_group_privacy'", $value, $this->id));
                    }
                    continue;
                }
                $post[['name' => 'post_title', 'description' => 'post_content'][$key]] = $value;
            }
            if (count($post) > 1) {
                wp_update_post($post);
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

    /** @param array<string, string|int> $post slashed, as WordPress expects it */
    function wp_update_post(array $post): int
    {
        global $wpdb;
        $GLOBALS['__ge']['request'][] = $_POST;
        if ($GLOBALS['__ge']['throw']) {
            throw new \RuntimeException('a listener failed');
        }
        if (in_array('text', $GLOBALS['__ge']['lose'], true)) {
            return 0;
        }
        foreach (['post_title', 'post_content'] as $field) {
            if (isset($post[$field])) {
                $stored = wp_unslash(sanitize_post_field($field, (string) $post[$field], (int) $post['ID'], 'db'));
                $wpdb->query($wpdb->prepare("UPDATE {$wpdb->posts} SET {$field} = %s WHERE ID = %d", $stored, $post['ID']));
            }
        }

        return (int) $post['ID'];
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
        $GLOBALS['__ge']['actions'][] = [$hook, ...$args];
    }
}
