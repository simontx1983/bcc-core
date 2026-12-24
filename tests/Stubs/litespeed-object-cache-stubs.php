<?php

/**
 * An object cache that counts the way LiteSpeed Cache 7.9.4's drop-in does.
 * {@see object-cache-stubs.php} follows Redis; this one differs in three ways:
 *
 *   - incr and decr store the new number WITHOUT a lifetime;
 *   - a request that already touched a key goes on from its own copy;
 *   - incr answers false for a missing key instead of creating it.
 *
 * add() asks the shared store, so only one request can win a key, and get()
 * with $force reads past the request's own copy.
 *
 * newRequest() starts a request and resume() goes back to an earlier one, so
 * a test can let requests overlap. $now is the clock lifetimes run by. Load
 * it in a separate process, before any other cache stub.
 */

declare(strict_types=1);

final class LiteSpeedLikeCache
{
    public static int $now = 0;
    /** @var array<string, array{mixed, int}> id => value, end of its lifetime (0: none) */
    private static array $shared = [];
    /** @var array<int, array<string, mixed>> request => its own copies */
    private static array $own = [];
    /** @var array<int, array<string, true>> request => what it did not find */
    private static array $missed = [];
    private static int $request = 0;

    public static function reset(int $now): void
    {
        self::$now     = $now;
        self::$shared  = [];
        self::$own     = [];
        self::$missed  = [];
        self::$request = 0;
    }

    public static function newRequest(): int
    {
        self::$request             = count(self::$own) + 1;
        self::$own[self::$request] = [];

        return self::$request;
    }

    public static function resume(int $request): void
    {
        self::$request = $request;
    }

    /** The store drops a key; requests keep the copies they have. */
    public static function evict(string $key, string $group): void
    {
        unset(self::$shared["{$group}.{$key}"]);
    }

    public static function get(string $id, bool $force = false): mixed
    {
        $r = self::$request;
        if (!$force && array_key_exists($id, self::$own[$r] ?? [])) {
            return self::$own[$r][$id];
        }
        if ((!$force && isset(self::$missed[$r][$id])) || !self::isLive($id)) {
            unset(self::$own[$r][$id]);
            self::$missed[$r][$id] = true;
            return false;
        }
        unset(self::$missed[$r][$id]);

        return self::$own[$r][$id] = self::$shared[$id][0];
    }

    public static function set(string $id, mixed $value, int $ttl): bool
    {
        self::$own[self::$request][$id] = $value;
        self::$shared[$id]              = [$value, $ttl > 0 ? self::$now + $ttl : 0];
        unset(self::$missed[self::$request][$id]);

        return true;
    }

    public static function add(string $id, mixed $value, int $ttl): bool
    {
        if (self::isLive($id)) {
            // A request that had missed the key takes the winner's value.
            if (isset(self::$missed[self::$request][$id])) {
                self::get($id, true);
            }
            return false;
        }

        return self::set($id, $value, $ttl);
    }

    public static function step(string $id, int $by): int|false
    {
        $value = self::get($id);
        if ($value === false) {
            return false;
        }
        $value = max(0, (is_numeric($value) ? (int) $value : 0) + $by);
        self::set($id, $value, 0);

        return $value;
    }

    public static function delete(string $id): bool
    {
        $was = self::isLive($id);
        unset(self::$own[self::$request][$id], self::$shared[$id]);

        return $was;
    }

    private static function isLive(string $id): bool
    {
        return isset(self::$shared[$id])
            && (self::$shared[$id][1] === 0 || self::$shared[$id][1] > self::$now);
    }
}

function wp_cache_get(string $key, string $group = '', bool $force = false): mixed { return LiteSpeedLikeCache::get("{$group}.{$key}", $force); }
function wp_cache_set(string $key, mixed $value, string $group = '', int $ttl = 0): bool { return LiteSpeedLikeCache::set("{$group}.{$key}", $value, $ttl); }
function wp_cache_add(string $key, mixed $value, string $group = '', int $ttl = 0): bool { return LiteSpeedLikeCache::add("{$group}.{$key}", $value, $ttl); }
function wp_cache_incr(string $key, int $by = 1, string $group = ''): int|false { return LiteSpeedLikeCache::step("{$group}.{$key}", $by); }
function wp_cache_decr(string $key, int $by = 1, string $group = ''): int|false { return LiteSpeedLikeCache::step("{$group}.{$key}", -$by); }
function wp_cache_delete(string $key, string $group = ''): bool { return LiteSpeedLikeCache::delete("{$group}.{$key}"); }
function wp_using_ext_object_cache(): bool { return true; }
