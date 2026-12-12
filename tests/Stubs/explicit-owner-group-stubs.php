<?php

declare(strict_types=1);

namespace {
    final class ExplicitGroupWorld
    {
        public static int $actor = 41;
        public static int $nextId = 101;
        public static array $posts = [];
        public static array $members = [];
        public static array $events = [];
        public static bool $pinned = false;
        public static bool $lockBusy = false;
        public static bool $joinFails = false;
        public static bool $roleFails = false;
        public static bool $deleteFails = false;
        public static bool $publishFails = false;
        public static bool $hookThrows = false;
        public static bool $unknownState = false;
        public static int $reads = 0;
        public static array $unknownAt = [];
        public static bool $actorPromoted = false;
        public static ?int $privacy = 1;
        public static bool $insertThrowsAfterWrite = false;
    }
    function get_current_user_id(): int { return ExplicitGroupWorld::$actor; }
    function wp_insert_post(array $data, bool $error = false): int
    {
        if (!ExplicitGroupWorld::$pinned) { throw new \LogicException('Unpinned native post insert.'); }
        $id = ExplicitGroupWorld::$nextId++;
        ExplicitGroupWorld::$events[] = ['insert', $id, $data, get_current_user_id()];
        ExplicitGroupWorld::$posts[$id] = $data;
        if (ExplicitGroupWorld::$insertThrowsAfterWrite) { throw new \RuntimeException('Injected unavailable insertion result.'); }
        return $id;
    }
    function wp_update_post(array $data, bool $error = false): int
    {
        if (!ExplicitGroupWorld::$pinned) { throw new \LogicException('Unpinned native post update.'); }
        $id = $data['ID'];
        ExplicitGroupWorld::$events[] = ['update', $id, $data, get_current_user_id()];
        if (!ExplicitGroupWorld::$publishFails) { ExplicitGroupWorld::$posts[$id] = $data + ExplicitGroupWorld::$posts[$id]; }
        return $id;
    }
    function wp_delete_post(int $id, bool $force = false): object|false
    {
        if (!ExplicitGroupWorld::$pinned) { throw new \LogicException('Unpinned native post delete.'); }
        ExplicitGroupWorld::$events[] = ['delete', $id];
        if (ExplicitGroupWorld::$deleteFails) { return false; }
        unset(ExplicitGroupWorld::$posts[$id]);
        return (object) ['ID' => $id];
    }
    function is_wp_error(mixed $value): bool { return $value instanceof \WP_Error; }
    function do_action(string $hook, mixed ...$args): void
    {
        ExplicitGroupWorld::$events[] = ['hook', $hook, get_current_user_id()];
        if ($hook === 'peepso_action_group_create' && ExplicitGroupWorld::$hookThrows) { throw new \RuntimeException('Injected postpublication hook failure.'); }
    }
    final class PeepSoGroup
    {
        public const POST_TYPE = 'peepso-group';
        private int $id;
        public function __construct(?int $id = null, ?array $data = null)
        {
            if ($id === null) { ExplicitGroupWorld::$actorPromoted = true; throw new \LogicException('Null-ID constructor promotes the current actor.'); }
            $this->id = $id;
            ExplicitGroupWorld::$events[] = ['sdk_load', $id, get_current_user_id()];
        }
        public function get(string $key): mixed { return $key === 'id' ? $this->id : (ExplicitGroupWorld::$posts[$this->id]['post_' . $key] ?? null); }
    }
    final class PeepSoGroupUser
    {
        public function __construct(private int $groupId, private ?int $userId = null, mixed $group = null)
        {
            if ($userId === null) { ExplicitGroupWorld::$actorPromoted = true; throw new \LogicException('Owner setup must name its user.'); }
        }
        public function member_join(): bool
        {
            ExplicitGroupWorld::$events[] = ['join', $this->groupId, $this->userId, get_current_user_id()];
            if (ExplicitGroupWorld::$joinFails) { return false; }
            ExplicitGroupWorld::$members[$this->groupId][$this->userId] = 'member';
            return true;
        }
        public function member_modify(string $role): bool
        {
            ExplicitGroupWorld::$events[] = ['role', $this->groupId, $this->userId, $role, get_current_user_id()];
            if (ExplicitGroupWorld::$roleFails) { return false; }
            ExplicitGroupWorld::$members[$this->groupId][$this->userId] = $role;
            return true;
        }
        public function member_leave(): bool
        {
            ExplicitGroupWorld::$events[] = ['leave', $this->groupId, $this->userId, get_current_user_id()];
            unset(ExplicitGroupWorld::$members[$this->groupId][$this->userId]);
            return true;
        }
    }
}
namespace BCC\Core\DB {
    final class AdvisoryLock
    {
        public static function acquire(string $key, int $wait = 0): bool { \ExplicitGroupWorld::$events[] = ['lock', $key]; return !\ExplicitGroupWorld::$lockBusy; }
        public static function release(string $key): void { \ExplicitGroupWorld::$events[] = ['unlock', $key]; }
    }
}
namespace BCC\Core\Log { final class Logger { public static function error(string $message, array $context = []): void {} public static function warning(string $message, array $context = []): void {} } }
namespace BCC\Core\PeepSo {
    final class PeepSoAddPostGuard
    {
        public static function pinOnly(array $driven, callable $write): mixed
        {
            $old = \ExplicitGroupWorld::$pinned; \ExplicitGroupWorld::$pinned = true;
            try { return $write(); } finally { \ExplicitGroupWorld::$pinned = $old; }
        }
    }
}
namespace BCC\Core\Repositories {
    final class PeepSoGroupPrivacy
    {
        public const CLOSED = 1;
        public static function privacyForGroup(int $groupId): ?int { return \ExplicitGroupWorld::$privacy; }
    }
    final class PeepSoGroupRepository
    {
        public static function getNewGroupState(int $groupId): ?array
        {
            ++\ExplicitGroupWorld::$reads;
            if (\ExplicitGroupWorld::$unknownState || in_array(\ExplicitGroupWorld::$reads, \ExplicitGroupWorld::$unknownAt, true)) { return null; }
            $post = \ExplicitGroupWorld::$posts[$groupId] ?? null;
            return ['post' => $post === null ? null : ['owner_id' => $post['post_author'], 'status' => $post['post_status'], 'type' => $post['post_type']],
                'members' => \ExplicitGroupWorld::$members[$groupId] ?? []];
        }
    }
}
