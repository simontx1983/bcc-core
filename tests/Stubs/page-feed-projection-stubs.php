<?php

declare(strict_types=1);

namespace {
    final class PageProjectionWorld
    {
        public static array $primedUsers = [];
        public static array $identityQueries = [];
    }
}

namespace BCC\Core\Feed {
    function cache_users(array $ids): void
    {
        \PageProjectionWorld::$primedUsers = array_merge(\PageProjectionWorld::$primedUsers, $ids);
        if (array_intersect($ids, [41, 42]) !== []) {
            throw new \LogicException('Page actors must never enter personal hydration.');
        }
    }
    function _prime_post_caches(array $ids, bool $terms = true, bool $meta = true): void {}
    function get_users(array $args): array
    {
        \PageProjectionWorld::$identityQueries[] = $args['include'];
        return array_map(static fn(int $id): object => (object) ['ID' => $id, 'display_name' => 'Legacy member', 'user_login' => 'internal-login'], $args['include']);
    }
    function get_user_meta(int $id, string $key, bool $single = false): string { return ''; }
}

namespace BCC\Core\PeepSo {
    final class PeepSoMediaCache
    {
        public static function avatarUrlBulk(array $ids): array { return array_fill_keys($ids, ''); }
    }
}

namespace BCC\Core\Repositories {
    final class UserMetaRepository
    {
        public static function valuesOrUnknown(array $ids, array $keys): ?array { return []; }
    }
}
