<?php
/**
 * F-30 stubs for PeepSoFollowWriter: the block read, PeepSo's follower
 * class and the uf_id read-back, all at their FQNs. Loaded only by
 * PeepSoFollowWriterBlockGateTest and PeepSoUndoFailureSignalTest, which run
 * in separate processes.
 */

declare(strict_types=1);

namespace BCC\Core\Repositories {
    if (!class_exists(PeepSoBlockRepository::class, false)) {
        final class PeepSoBlockRepository
        {
            /** @var bool|null the verdict isMutuallyBlockedOrUnknown() returns */
            public static ?bool $verdict = false;

            /** @var list<array{int, int}> */
            public static array $asked = [];

            public static function isMutuallyBlockedOrUnknown(int $userA, int $userB): ?bool
            {
                self::$asked[] = [$userA, $userB];
                return self::$verdict;
            }
        }
    }
}

namespace BCC\Core\Observability {
    if (!class_exists(DegradationMetrics::class, false)) {
        final class DegradationMetrics
        {
            public static function record(string $subsystem, string $event): void
            {
            }
        }
    }
}

namespace BCC\Core\Log {
    if (!class_exists(Logger::class, false)) {
        final class Logger
        {
            /** @param array<string, mixed> $context */
            public static function warning(string $message, array $context = []): void
            {
            }
        }
    }
}

namespace {
    if (!class_exists('PeepSoUserFollower', false)) {
        final class PeepSoUserFollower
        {
            /** @var list<array{int, int, bool}> (passive, active, create) */
            public static array $constructed = [];

            /** The stored uf_follow, or null when the pair has no row. */
            public static ?int $stored = null;

            /** What PeepSo's save() hands on from wpdb::update(). */
            public static int|false $saveResult = 1;

            public int $is_follower = 0;
            public int|string $follow = 0;

            public function __construct(int $passiveUserId, int $activeUserId, bool $create = false)
            {
                self::$constructed[] = [$passiveUserId, $activeUserId, $create];
                if (self::$stored !== null) {
                    $this->is_follower = 1;
                    $this->follow      = (string) self::$stored; // as a database row has it
                }
            }

            public function set(string $prop, int $value): int|false|null
            {
                if ($this->is_follower === 0 || $prop !== 'follow') {
                    return null;
                }
                $this->follow = $value;
                if (self::$saveResult !== false) {
                    self::$stored = $value;
                }
                return self::$saveResult;
            }
        }
    }
}
