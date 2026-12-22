<?php

declare(strict_types=1);

namespace BCC\Core\Tests;

use BCC\Core\CLI\CleanOrphanedFoldersCommand;
use BCC\Core\CLI\CleanStoredImagesCommand;
use BCC\Core\Media\MemberFileRemover;
use BCC\Core\Media\MemberFolders;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Stubs/member-folders-stubs.php';

/**
 * A member's picture folder goes when the member is gone, and ONLY then.
 *
 * Every case checks the end state on disk: the folders that must stay are there with their
 * bytes, the ones that must go are not. The member lookup is a stub with two switches: who
 * exists, and whether the database fails (a failed read also answers "no such member", which must
 * never be taken for "gone").
 *
 * Where the users folder is, and the command's output, are checked in separate processes: those
 * cases define WP_CONTENT_DIR, a PeepSo class and WP_CLI (Stubs/member-folders-process-stubs.php),
 * none of which may leak into other suites.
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
        $GLOBALS['wpdb'] = new \wpdb();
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

    // ── PeepSo's data-export files ───────────────────────────────────────

    public function testTheExportOfAMemberWhoIsGoneIsRemovedAndNothingBesideIt(): void
    {
        $this->put('../personaldata/41/abc.zip', 'a');
        $this->put('../personaldata/41/json/personal-data.json', 'b');
        $this->put('../personaldata/4/abc.zip', 'neighbour');
        $this->put('../personaldata/410/abc.zip', 'neighbour');
        $this->put('../personaldata/41.zip', 'a file beside it');
        $this->put('41/avatar.jpg', 'the picture folder has its own step');

        $result = MemberFolders::removeExportsFor(41, $this->base . '/peepso');

        self::assertSame(['status' => MemberFileRemover::REMOVED, 'files' => 2, 'bytes' => 2], $result);
        self::assertSame(['4', '41.zip', '410'], array_values(array_diff((array) scandir($this->base . '/peepso/personaldata', SCANDIR_SORT_ASCENDING), ['.', '..'])));
        self::assertFileExists($this->base . '/peepso/personaldata/410/abc.zip');
        self::assertFileExists($this->users . '/41/avatar.jpg');
        self::assertSame(MemberFileRemover::MISSING, MemberFolders::removeExportsFor(41, $this->base . '/peepso')['status']);
    }

    public function testAnExportStaysUnlessTheMemberIsProvenGone(): void
    {
        $this->put('../personaldata/41/abc.zip', 'a');
        $root = $this->base . '/peepso';

        $GLOBALS['__bcc_mf_users'][41] = true;
        self::assertSame(MemberFolders::STATUS_MEMBER_EXISTS, MemberFolders::removeExportsFor(41, $root)['status']);
        $GLOBALS['__bcc_mf_users'] = [];
        $GLOBALS['__bcc_mf_fail']  = true;
        self::assertSame(MemberFolders::STATUS_MEMBER_EXISTS, MemberFolders::removeExportsFor(41, $root)['status']);
        $GLOBALS['__bcc_mf_fail'] = false;
        self::assertSame(MemberFolders::STATUS_UNAVAILABLE, MemberFolders::removeExportsFor(0, $root)['status']);
        self::assertSame(MemberFolders::STATUS_UNAVAILABLE, MemberFolders::removeExportsFor(-41, $root)['status']);
        self::assertSame(MemberFolders::STATUS_UNAVAILABLE, MemberFolders::removeExportsFor(41, $this->base . '/nowhere')['status']);
        self::assertSame(MemberFolders::STATUS_UNAVAILABLE, MemberFolders::removeExportsFor(41, '')['status']);

        self::assertFileExists($root . '/personaldata/41/abc.zip');
    }

    /** @return array<string, array{string, string}> the link, and what it points at below `elsewhere` */
    public static function exportLinks(): array
    {
        return [
            'the folder of all exports' => ['personaldata', ''],
            'the member\'s folder'      => ['personaldata/41', '/41'],
            'a folder inside it'        => ['personaldata/41/video', '/41'],
        ];
    }

    #[DataProvider('exportLinks')]
    public function testALinkOnTheWayToAnExportIsNeverFollowed(string $link, string $target): void
    {
        $outside = $this->base . '/elsewhere';
        mkdir($outside . '/41', 0777, true);
        file_put_contents($outside . '/41/keep.zip', 'precious');
        @mkdir(dirname($this->base . '/peepso/' . $link), 0777, true);
        $this->linkDir($this->base . '/peepso/' . $link, $outside . $target);

        self::assertSame(MemberFileRemover::REFUSED, MemberFolders::removeExportsFor(41, $this->base . '/peepso')['status']);

        self::assertSame('precious', file_get_contents($outside . '/41/keep.zip'));
        self::assertFileExists($this->base . '/peepso/' . $link);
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

    // ── where the users folder is ───────────────────────────────────────

    /**
     * The bug: under WP-CLI PeepSo does not boot and answers a bare separator. Taken as a folder it
     * gave "/users", and every count read zero. The stub follows the real PeepSo code path, and the
     * first assertion checks that it really answers the separator: a stub answering '' would agree
     * with the old code, which already handled ''.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testUnderWpCliTheWpContentFolderIsUsedNotTheBareSeparatorPeepSoAnswers(): void
    {
        $this->processWorld($this->base);

        self::assertSame(DIRECTORY_SEPARATOR, \PeepSo::get_peepso_dir(), 'the stub answers what PeepSo answers unbooted');
        self::assertSame($this->users, MemberFolders::usersRoot());

        $this->put('41/a.jpg', '1');
        $report = MemberFolders::run(false);
        self::assertSame('', $report['stopped']);
        self::assertSame(1, $report['folders'], 'the real users folder was read');
    }

    /** @return array<string, array{string}> */
    public static function separatorsOnly(): array
    {
        return ['a slash (a Linux host)' => ['/'], 'a backslash (a Windows host)' => ['\\'], 'two slashes' => ['//']];
    }

    /** Whatever the host's separator, a PeepSo answer that is nothing but separators is not a folder. */
    #[DataProvider('separatorsOnly')]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testAPeepSoAnswerOfOnlySeparatorsIsNeverTheFolder(string $answer): void
    {
        $this->processWorld($this->base);
        $GLOBALS['__bcc_mf_peepso_filter'] = $answer;

        self::assertSame($answer, \PeepSo::get_peepso_dir());
        self::assertSame($this->users, MemberFolders::usersRoot());
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testUnderWpCliTheStoredPeepSoFolderSettingIsUsed(): void
    {
        $this->processWorld($this->base);
        $GLOBALS['__bcc_mf_options']['peepso_config'] = ['site_peepso_dir' => $this->base . '/elsewhere/peepso', 'other' => 'x'];

        self::assertSame($this->base . '/elsewhere/peepso/users', MemberFolders::usersRoot());
    }

    /** @return array<string, array{mixed}> */
    public static function settingsThatNameNoFolder(): array
    {
        return ['empty (PeepSo then uses its default)' => [''], 'only a separator' => ['/'], 'not a string' => [['x']]];
    }

    #[DataProvider('settingsThatNameNoFolder')]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testASettingThatNamesNoFolderFallsBackToWpContent(mixed $setting): void
    {
        $this->processWorld($this->base);
        $GLOBALS['__bcc_mf_options']['peepso_config'] = ['site_peepso_dir' => $setting];

        self::assertSame($this->users, MemberFolders::usersRoot());
    }

    /**
     * On a web request PeepSo's own answer still comes first. It is made to differ from the stored
     * setting (as a `peepso_working_directory` filter would), so the order is what is tested.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testARealPeepSoFolderIsStillUsedFirst(): void
    {
        $this->processWorld($this->base);
        $GLOBALS['__bcc_mf_peepso_booted']            = true;
        $GLOBALS['__bcc_mf_options']['peepso_config'] = ['site_peepso_dir' => $this->base . '/from-setting'];
        $GLOBALS['__bcc_mf_peepso_filter']           = str_replace('/', '\\', $this->base) . '\\from-peepso\\';

        self::assertSame($this->base . '/from-peepso/users', MemberFolders::usersRoot());
    }

    // ── a run that could not look says so ───────────────────────────────

    public function testARunThatCannotReadTheUsersFolderSaysWhyInsteadOfCountingZero(): void
    {
        $missing = MemberFolders::run(false, 0, $this->base . '/nowhere');
        self::assertSame(MemberFolders::STOP_NOT_FOUND, $missing['stopped']);
        self::assertTrue(MemberFolders::couldNotLook($missing['stopped']));
        self::assertSame(MemberFolders::STOP_NOT_FOUND, MemberFolders::run(true, 0, $this->base . '/nowhere', $this->base . '/run.lock')['stopped']);

        $noRoot = MemberFolders::run(true, 0, '');
        self::assertSame(MemberFolders::STOP_NO_ROOT, $noRoot['stopped']);
        self::assertTrue(MemberFolders::couldNotLook($noRoot['stopped']));

        self::assertSame(['Not counted: the users folder was not found.'], CleanOrphanedFoldersCommand::lines($missing, false));
        self::assertSame(['Not counted: no users folder could be worked out.'], CleanOrphanedFoldersCommand::lines($noRoot, true));
    }

    public function testARunThatDidLookIsNotTakenForOneThatCouldNot(): void
    {
        foreach (['', MemberFolders::STOP_LIMIT, MemberFolders::STOP_LOCKED, 'the users folder holds more entries than one run reads'] as $stopped) {
            self::assertFalse(MemberFolders::couldNotLook($stopped), $stopped);
        }

        $report = MemberFolders::run(false, 0, $this->users);
        self::assertSame('', $report['stopped']);
        self::assertStringContainsString('Member folders found: 0.', implode("\n", CleanOrphanedFoldersCommand::lines($report, false)), 'an empty folder that was read is "nothing found"');
    }

    /** `wp bcc-core clean-orphans` on a folder it cannot find: the reason and the folder it looked for, an error, never "Counted.". */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testTheCommandFailsAndNamesTheFolderWhenItCannotReadIt(): void
    {
        $content = $this->base . '/no-such-content';
        $this->processWorld($content);

        $exit = $this->invokeCommand();

        $cli = $GLOBALS['__bcc_mf_cli'];
        self::assertSame(CleanStoredImagesCommand::EXIT_FAILED, $exit);
        self::assertContains('Not counted: the users folder was not found.', $cli['log']);
        self::assertContains('Users folder looked for: ' . $content . '/peepso/users', $cli['log']);
        self::assertSame(['Nothing was counted or removed: the users folder was not found.'], $cli['error']);
        self::assertSame([], $cli['success'], 'never "Counted."');
        self::assertNotContains('COUNT ONLY — nothing was removed.', $cli['log']);
    }

    /** The control for the case above: the same command on a folder it can read counts and says "Counted.". */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testTheCommandCountsWhenItCanReadTheFolder(): void
    {
        $this->processWorld($this->base);
        $this->put('41/a.jpg', '1');

        $exit = $this->invokeCommand();

        $cli = $GLOBALS['__bcc_mf_cli'];
        self::assertNull($exit);
        self::assertContains('Member folders found: 1. Their member still exists: 0.', $cli['log']);
        self::assertSame(['Counted.'], $cli['success']);
        self::assertSame([], $cli['error']);
    }

    /** The separate-process world: wp-content at $contentDir, PeepSo present but not booted (WP-CLI). */
    private function processWorld(string $contentDir): void
    {
        self::assertFalse(defined('WP_CONTENT_DIR'), 'this case must run in its own process');
        define('WP_CONTENT_DIR', $contentDir);
        require_once __DIR__ . '/Stubs/member-folders-process-stubs.php';
        $GLOBALS['__bcc_mf_options']       = [];
        $GLOBALS['__bcc_mf_peepso_booted'] = false;
        $GLOBALS['__bcc_mf_peepso_filter'] = null;
        $GLOBALS['__bcc_mf_cli']           = ['log' => [], 'error' => [], 'success' => []];
    }

    /** Runs the command; the exit code it halted with, or null when it returned. */
    private function invokeCommand(): ?int
    {
        try {
            (new CleanOrphanedFoldersCommand())([], []);
        } catch (\BccMfCliHalt $halt) {
            return $halt->exitCode;
        }

        return null;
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
