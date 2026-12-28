<?php

declare(strict_types=1);

namespace BCC\Core\PeepSo\Tests;

use BCC\Core\PeepSo\PeepSoBlockWriter;
use BCC\Core\PeepSo\PeepSoFollowWriter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * unblock() and unfollow() tell a failed write apart from a done one, so a
 * caller can say so, or write it down, instead of reporting success.
 */
#[CoversClass(PeepSoBlockWriter::class)]
#[CoversClass(PeepSoFollowWriter::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class PeepSoUndoFailureSignalTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/Stubs/follow-writer-stubs.php';
        \PeepSoUserFollower::$stored     = null;
        \PeepSoUserFollower::$saveResult = 1;
        $GLOBALS['bcc_undo_actions']     = [];
        if (!function_exists('do_action')) {
            eval('function do_action(string $hook, mixed ...$args): void { $GLOBALS["bcc_undo_actions"][] = $hook; }');
        }
    }

    private static function deleteAnswers(int|false $result): void
    {
        $GLOBALS['wpdb'] = new class ($result) {
            public string $prefix = 'wp_';
            /** @var list<array{string, array<string, int>}> */
            public array $deletes = [];

            public function __construct(private readonly int|false $result)
            {
            }

            /**
             * @param array<string, int> $where
             * @param list<string> $format
             */
            public function delete(string $table, array $where, array $format = []): int|false
            {
                $this->deletes[] = [$table, $where];
                return $this->result;
            }
        };
    }

    public function testARemovedBlockIsTrue(): void
    {
        self::deleteAnswers(1);

        self::assertTrue(PeepSoBlockWriter::unblock(10, 20));
        self::assertSame(
            [['wp_peepso_blocks', ['blk_user_id' => 10, 'blk_blocked_id' => 20]]],
            $GLOBALS['wpdb']->deletes
        );
        self::assertSame(['peepso_user_unblocked'], $GLOBALS['bcc_undo_actions']);
    }

    public function testNothingToUnblockIsFalse(): void
    {
        self::deleteAnswers(0);

        self::assertFalse(PeepSoBlockWriter::unblock(10, 20));
        self::assertFalse(PeepSoBlockWriter::unblock(0, 20));
        self::assertSame([], $GLOBALS['bcc_undo_actions']);
    }

    public function testAFailedUnblockIsNullAndNobodyIsToldOfAnUnblock(): void
    {
        self::deleteAnswers(false);

        self::assertNull(PeepSoBlockWriter::unblock(10, 20));
        self::assertSame([], $GLOBALS['bcc_undo_actions']);
    }

    public function testAnEndedFollowIsTrue(): void
    {
        \PeepSoUserFollower::$stored = 1;

        self::assertTrue(PeepSoFollowWriter::unfollow(10, 20));
        self::assertSame(0, \PeepSoUserFollower::$stored);
        self::assertSame([[20, 10, false]], \PeepSoUserFollower::$constructed);
    }

    public function testAFollowEndedBySomeoneElseMeanwhileIsTrue(): void
    {
        \PeepSoUserFollower::$stored     = 1;
        \PeepSoUserFollower::$saveResult = 0; // the update ran and changed no row

        self::assertTrue(PeepSoFollowWriter::unfollow(10, 20));
    }

    public function testAnAlreadyEndedFollowIsTrueAndWritesNothing(): void
    {
        \PeepSoUserFollower::$stored     = 0;
        \PeepSoUserFollower::$saveResult = false; // a write would fail

        self::assertTrue(PeepSoFollowWriter::unfollow(10, 20));
    }

    public function testAFailedUnfollowIsFalse(): void
    {
        \PeepSoUserFollower::$stored     = 1;
        \PeepSoUserFollower::$saveResult = false;

        self::assertFalse(PeepSoFollowWriter::unfollow(10, 20));
        self::assertSame(1, \PeepSoUserFollower::$stored, 'the follow still stands');
    }

    public function testNoFollowIsFalse(): void
    {
        self::assertFalse(PeepSoFollowWriter::unfollow(10, 20));
    }
}
