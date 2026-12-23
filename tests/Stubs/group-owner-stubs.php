<?php
/**
 * Stubs for the PeepSoGroupWriter tests on owners and members (appoint, transfer, staff): PeepSo's group model on the test database, the
 * advisory lock and the suspension read. Loaded only inside a PHPUnit subprocess.
 *
 *   $GLOBALS['__go']  busy        list<string>      lock keys somebody else holds
 *                     locks       list<string>      "+key" / "-key", in order
 *                     suspended   array<int, ?bool> per account; null = could not be read
 *                     pointer_ok  bool              PeepSoGroup::update() reaches the database
 *                     cleaned     list<int>         posts dropped from the object cache
 *                     counted     list<int>         groups whose member count was refreshed
 *                     actions     list<array>       do_action() calls
 */

declare(strict_types=1);

namespace BCC\Core\DB {
    final class AdvisoryLock
    {
        public static function acquire(string $key, int $wait): bool
        {
            if (in_array($key, $GLOBALS['__go']['busy'], true)) {
                return false;
            }
            $GLOBALS['__go']['locks'][] = '+' . $key;

            return true;
        }

        public static function release(string $key): void
        {
            $GLOBALS['__go']['locks'][] = '-' . $key;
        }
    }
}

namespace BCC\Core\Permissions {
    final class Permissions
    {
        public static function suspensionState(?int $userId = null, bool $allowAdminBypass = true): ?bool
        {
            // An administrator must not get past this by being one.
            return $allowAdminBypass ? false : ($GLOBALS['__go']['suspended'][$userId] ?? $GLOBALS['__go']['default_suspension']);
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

    final class PeepSoGroup
    {
        private int $id = 0;
        private int $owner = 0;

        public function __construct(int $groupId)
        {
            global $wpdb;
            $wpdb->query("SELECT ID, post_author FROM {$wpdb->posts} WHERE ID = {$groupId} AND post_type = 'peepso-group' AND post_status <> 'trash'");
            if (isset($wpdb->last_result[0])) {
                $this->id    = (int) $wpdb->last_result[0]->ID;
                $this->owner = (int) $wpdb->last_result[0]->post_author;
            }
        }

        public function get(string $property): int
        {
            return $property === 'id' ? $this->id : $this->owner;
        }

        /** @param array{owner_id: int} $data */
        public function update(array $data): void
        {
            global $wpdb;
            if ($GLOBALS['__go']['pointer_ok']) {
                $wpdb->query("UPDATE {$wpdb->posts} SET post_author = {$data['owner_id']} WHERE ID = {$this->id}");
            }
        }
    }

    function clean_post_cache(int $id): void
    {
        $GLOBALS['__go']['cleaned'][] = $id;
    }

    final class PeepSoGroupUsers
    {
        public function __construct(private int $groupId)
        {
        }

        public function update_members_count(): void
        {
            $GLOBALS['__go']['counted'][] = $this->groupId;
        }
    }

    function do_action(string $hook, mixed ...$args): void
    {
        $GLOBALS['__go']['actions'][] = [$hook, ...$args];
    }
}
