<?php

declare(strict_types=1);

namespace BCC\Core\Tests;

use BCC\Core\CLI\CleanOrphanedFoldersCommand;
use BCC\Core\CLI\CleanStoredImagesCommand;
use BCC\Core\Media\MemberFileRemover;
use BCC\Core\Media\MemberFolders;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Stubs/member-folders-stubs.php';

/**
 * A member's picture folder goes when the member is gone, and ONLY then.
 *
 * Every case checks the end state on disk: the folders that must stay are there with their
 * bytes, the ones that must go are not. The member lookup is a stub with two switches: who
 * exists, and whether the database fails (a failed read also answers "no such member", which must
 * never be taken for "gone").
 */
final class MemberFoldersTest extends TestCase
{
    private string $base;
    private string $users;

    /** @var list<string> */
    private array $links = [];

    /** @var mixed */
    private $savedWpdb;

    protected function setUp(): void
    {
        $tmp = realpath(sys_get_temp_dir());
        self::assertNotFalse($tmp);
        $this->base  = str_replace('\\', '/', $tmp) . '/bcc-folders-' . bin2hex(random_bytes(6));
        $this->users = $this->base . '/peepso/users';
        mkdir($this->users, 0777, true);

        $this->savedWpdb = $GLOBALS['wpdb'] ?? null;
        $GLOBALS['wpdb'] = new class {
            public string $last_error = '';
        };
        $GLOBALS['__bcc_mf_users'] = [];
        $GLOBALS['__bcc_mf_fail']  = false;
    }

    protected function tearDown(): void
    {
        foreach ($this->links as $link) {
            if (file_exists($link) || is_link($link)) {
                @rmdir($link) || @unlink($link);
            }
        }
        self::wipe($this->base);
        unset($GLOBALS['__bcc_mf_users'], $GLOBALS['__bcc_mf_fail']);
        if ($this->savedWpdb === null) {
            unset($GLOBALS['wpdb']);
        } else {
            $GLOBALS['wpdb'] = $this->savedWpdb;
        }
    }

    public function testTheFolderOfAMemberWhoIsGoneIsRemoved(): void
    {
        $this->put('41/avatar.jpg', 'a');
        $this->put('41/photos/p.jpg', 'b');
        $this->put('42/avatar.jpg', 'neighbour');
        $GLOBALS['__bcc_mf_users'][42] = true;

        $result = MemberFolders::removeFor(41, $this->users);

        self::assertSame(MemberFileRemover::REMOVED, $result['status']);
        self::assertSame(2, $result['files']);
        self::assertDirectoryDoesNotExist($this->users . '/41');
        self::assertFileExists($this->users . '/42/avatar.jpg');
    }

    public function testAMemberWhoStillExistsKeepsTheFolder(): void
    {
        $this->put('41/avatar.jpg', 'a');
        $GLOBALS['__bcc_mf_users'][41] = true;

        self::assertSame(MemberFolders::STATUS_MEMBER_EXISTS, MemberFolders::removeFor(41, $this->users)['status']);
        self::assertFileExists($this->users . '/41/avatar.jpg');
    }

    public function testADatabaseFailureIsNeverTakenForAMemberBeingGone(): void
    {
        $this->put('41/avatar.jpg', 'a');
        $GLOBALS['__bcc_mf_fail'] = true;

        self::assertSame(MemberFolders::STATUS_MEMBER_EXISTS, MemberFolders::removeFor(41, $this->users)['status']);
        self::assertFileExists($this->users . '/41/avatar.jpg');
        self::assertFalse(MemberFolders::isGone(41));
    }

    public function testWithNoDatabaseObjectNobodyIsGone(): void
    {
        unset($GLOBALS['wpdb']);

        self::assertFalse(MemberFolders::isGone(41));
    }

    public function testAnIdThatIsNotAMemberIdRemovesNothing(): void
    {
        $this->put('41/avatar.jpg', 'a');

        self::assertSame(MemberFolders::STATUS_UNAVAILABLE, MemberFolders::removeFor(0, $this->users)['status']);
        self::assertSame(MemberFolders::STATUS_UNAVAILABLE, MemberFolders::removeFor(-41, $this->users)['status']);
        self::assertFileExists($this->users . '/41/avatar.jpg');
    }

    public function testAMemberWithNoFolderIsMissingNotAnError(): void
    {
        self::assertSame(MemberFileRemover::MISSING, MemberFolders::removeFor(41, $this->users)['status']);
        self::assertSame(MemberFileRemover::MISSING, MemberFolders::removeFor(41, $this->base . '/nowhere')['status']);
    }

    public function testACountChangesNothingAndNamesNothing(): void
    {
        $this->put('41/a.jpg', '123');
        $this->put('42/a.jpg', '45');
        $this->put('43/a.jpg', 'live');
        $GLOBALS['__bcc_mf_users'][43] = true;

        $report = MemberFolders::run(false, 0, $this->users);

        self::assertSame(3, $report['folders']);
        self::assertSame(1, $report['kept']);
        self::assertSame(2, $report['orphans']);
        self::assertSame(2, $report['files']);
        self::assertSame(5, $report['bytes']);
        self::assertSame(0, $report['removed']);
        self::assertFileExists($this->users . '/41/a.jpg');
        self::assertFileExists($this->users . '/42/a.jpg');
        self::assertSame(
            ['folders', 'kept', 'other', 'links', 'orphans', 'files', 'bytes', 'refused', 'removed', 'failed', 'stopped'],
            array_keys($report),
            'a report is counts only'
        );
        foreach ($report as $value) {
            self::assertTrue(is_int($value) || $value === '', 'no id, name or path in a report');
        }
    }

    public function testAnApplyRemovesTheFoldersOfGoneMembersAndNothingElse(): void
    {
        $this->put('41/a.jpg', '1');
        $this->put('43/a.jpg', 'live');
        $this->put('abc123/a.jpg', 'a token workspace');
        $this->put('007/a.jpg', 'not a plain whole number');
        file_put_contents($this->users . '/44', 'a file with a member-like name');
        file_put_contents($this->users . '/index.html', '');
        $GLOBALS['__bcc_mf_users'][43] = true;

        $report = MemberFolders::run(true, 0, $this->users, $this->base . '/run.lock');

        self::assertSame(1, $report['removed']);
        self::assertSame(1, $report['kept']);
        self::assertSame(4, $report['other']);
        self::assertDirectoryDoesNotExist($this->users . '/41');
        self::assertFileExists($this->users . '/43/a.jpg');
        self::assertFileExists($this->users . '/abc123/a.jpg');
        self::assertFileExists($this->users . '/007/a.jpg');
        self::assertFileExists($this->users . '/44');
        self::assertFileExists($this->users . '/index.html');
    }

    public function testASecondApplyChangesNothing(): void
    {
        $this->put('41/a.jpg', '1');

        MemberFolders::run(true, 0, $this->users, $this->base . '/run.lock');
        $again = MemberFolders::run(true, 0, $this->users, $this->base . '/run.lock');

        self::assertSame(0, $again['orphans']);
        self::assertSame(0, $again['removed']);
    }

    public function testTheLimitStopsTheRunAfterThatManyFolders(): void
    {
        foreach ([41, 42, 43] as $id) {
            $this->put($id . '/a.jpg', '1');
        }

        $report = MemberFolders::run(true, 2, $this->users, $this->base . '/run.lock');

        self::assertSame(2, $report['removed']);
        self::assertSame(MemberFolders::STOP_LIMIT, $report['stopped']);
        $left = array_filter([41, 42, 43], fn (int $id): bool => is_dir($this->users . '/' . $id));
        self::assertCount(1, $left);
    }

    public function testAFolderWithALinkInsideIsLeftWholeAndCounted(): void
    {
        $this->put('41/a.jpg', '1');
        $outside = $this->base . '/elsewhere';
        mkdir($outside, 0777, true);
        file_put_contents($outside . '/keep.jpg', 'precious');
        $this->linkDir($this->users . '/41/out', $outside);

        $report = MemberFolders::run(true, 0, $this->users, $this->base . '/run.lock');

        self::assertSame(1, $report['orphans']);
        self::assertSame(1, $report['refused']);
        self::assertSame(0, $report['removed']);
        self::assertFileExists($this->users . '/41/a.jpg');
        self::assertSame('precious', file_get_contents($outside . '/keep.jpg'));
    }

    public function testACountSaysWhichFoldersItWouldLeaveWhole(): void
    {
        $this->put('41/a.jpg', '1');
        $outside = $this->base . '/elsewhere';
        mkdir($outside, 0777, true);
        $this->linkDir($this->users . '/41/out', $outside);

        $report = MemberFolders::run(false, 0, $this->users);

        self::assertSame(1, $report['orphans']);
        self::assertSame(1, $report['refused']);
        self::assertSame(0, $report['files'], 'a folder that would be refused adds nothing to the counts of what would go');
    }

    public function testALinkAmongTheMemberFoldersIsNeverFollowed(): void
    {
        $outside = $this->base . '/elsewhere';
        mkdir($outside, 0777, true);
        file_put_contents($outside . '/keep.jpg', 'precious');
        $this->linkDir($this->users . '/41', $outside);

        $report = MemberFolders::run(true, 0, $this->users, $this->base . '/run.lock');

        self::assertSame(1, $report['links']);
        self::assertSame(0, $report['removed']);
        self::assertSame('precious', file_get_contents($outside . '/keep.jpg'));
    }

    public function testAnApplyWhileAnotherRunHoldsTheLockChangesNothing(): void
    {
        $this->put('41/a.jpg', '1');
        $lockFile = $this->base . '/run.lock';
        $held = fopen($lockFile, 'cb');
        self::assertNotFalse($held);
        self::assertTrue(flock($held, LOCK_EX | LOCK_NB));

        try {
            $report = MemberFolders::run(true, 0, $this->users, $lockFile);
        } finally {
            flock($held, LOCK_UN);
            fclose($held);
        }

        self::assertSame(MemberFolders::STOP_LOCKED, $report['stopped']);
        self::assertSame(0, $report['removed']);
        self::assertFileExists($this->users . '/41/a.jpg');
    }

    public function testACountDoesNotNeedTheLock(): void
    {
        $this->put('41/a.jpg', '1');
        $lockFile = $this->base . '/run.lock';
        $held = fopen($lockFile, 'cb');
        self::assertNotFalse($held);
        flock($held, LOCK_EX | LOCK_NB);

        try {
            $report = MemberFolders::run(false, 0, $this->users, $lockFile);
        } finally {
            flock($held, LOCK_UN);
            fclose($held);
        }

        self::assertSame(1, $report['orphans']);
    }

    public function testTheCommandReportNamesNoIdAndItsTokenIsItsOwn(): void
    {
        $lines = implode("\n", CleanOrphanedFoldersCommand::lines([
            'folders' => 5, 'kept' => 3, 'other' => 1, 'links' => 1, 'orphans' => 2, 'files' => 7, 'bytes' => 1234,
            'refused' => 1, 'removed' => 1, 'failed' => 0, 'stopped' => '',
        ], true));

        self::assertStringContainsString('Folders whose member is gone: 2 (7 file(s), 1,234 bytes)', $lines);
        self::assertStringContainsString('Removed: 1', $lines);
        self::assertSame(16, strlen(CleanOrphanedFoldersCommand::token('staging')));
        self::assertNotSame(CleanOrphanedFoldersCommand::token('staging'), CleanOrphanedFoldersCommand::token('production'), 'bound to the environment');
        self::assertNotSame(CleanOrphanedFoldersCommand::token('staging'), CleanStoredImagesCommand::token('staging'), 'not interchangeable with the other command');
    }

    private function put(string $relative, string $bytes): void
    {
        $path = $this->users . '/' . $relative;
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        file_put_contents($path, $bytes);
    }

    private function linkDir(string $link, string $target): void
    {
        $this->links[] = $link;
        if (@symlink($target, $link)) {
            return;
        }
        if (DIRECTORY_SEPARATOR === '\\') {
            @exec('cmd /c mklink /J "' . str_replace('/', '\\', $link) . '" "' . str_replace('/', '\\', $target) . '" 2>&1');
            clearstatcache();
            if (file_exists($link)) {
                return;
            }
        }
        self::markTestSkipped('This host cannot make a folder link.');
    }

    private static function wipe(string $path): void
    {
        if (is_link($path)) {
            @unlink($path) || @rmdir($path);

            return;
        }
        if (is_dir($path)) {
            foreach (scandir($path) ?: [] as $name) {
                if ($name !== '.' && $name !== '..') {
                    self::wipe($path . '/' . $name);
                }
            }
            @rmdir($path);

            return;
        }
        if (file_exists($path)) {
            @unlink($path);
        }
    }
}
