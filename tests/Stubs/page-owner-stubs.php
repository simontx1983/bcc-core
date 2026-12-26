<?php
/**
 * Doubles for PageOwnerFreshTest: the REAL PeepSo, Permissions and
 * ServiceLocator on top of a cache that outlives a request
 * (object-cache-stubs.php), a database that grants every lock, and
 * bcc-trust's resolver reading $GLOBALS['__owners'] (page id => user id).
 *
 * The resolver sits at the name ServiceLocator accepts. Safe only because the
 * test runs in separate processes; required from setUp(), never at file scope.
 */

declare(strict_types=1);

namespace {
    require_once __DIR__ . '/object-cache-stubs.php';

    $GLOBALS['wpdb'] = new class {
        public string $last_error = '';

        public function prepare(string $sql, mixed ...$args): string
        {
            return $sql;
        }

        public function get_var(string $sql): string
        {
            return '1';
        }

        public function query(string $sql): int
        {
            return 1;
        }
    };

    if (!function_exists('get_current_user_id')) {
        function get_current_user_id(): int
        {
            return $GLOBALS['__current_user'] ?? 0;
        }
    }

    if (!function_exists('apply_filters')) {
        function apply_filters(string $hook, mixed $value, mixed ...$args): mixed
        {
            return $hook === 'bcc.resolve.page_owner_resolver' ? new \BCC\Trust\Core\Services\PageOwnerResolver() : $value;
        }
    }
}

namespace BCC\Trust\Core\Services {
    if (!class_exists(PageOwnerResolver::class, false)) {
        final class PageOwnerResolver implements \BCC\Core\Contracts\PageOwnerResolverInterface
        {
            public function getPageOwner(int $pageId): int
            {
                return $GLOBALS['__owners'][$pageId] ?? 0;
            }

            public function getPageForOwner(int $userId): int
            {
                return (int) array_search($userId, $GLOBALS['__owners'], true);
            }
        }
    }
}
