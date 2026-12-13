<?php

declare(strict_types=1);

namespace {
    final class CachedAvatarReadProbe
    {
        /** @var list<array{keys:list<string>,group:string}> */
        public static array $reads = [];
    }

    final class PeepSoUser
    {
        public static function get_instance(int $userId): never
        {
            throw new \RuntimeException('Optional cached avatars must not initialize a native user.');
        }
    }
}

namespace BCC\Core\PeepSo {
    /** @param list<string> $keys @return array<string,mixed> */
    function wp_cache_get_multiple(array $keys, string $group = ''): array
    {
        \CachedAvatarReadProbe::$reads[] = ['keys' => $keys, 'group' => $group];
        return \wp_cache_get_multiple($keys, $group);
    }

    function wp_cache_set(string $key, mixed $value, string $group = '', int $ttl = 0): never
    {
        throw new \RuntimeException('A cached-only avatar read must not write the cache.');
    }

    function get_avatar_url(int $userId): never
    {
        throw new \RuntimeException('A cached-only avatar read must not generate an avatar.');
    }
}
