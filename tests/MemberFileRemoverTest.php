<?php

declare(strict_types=1);

namespace BCC\Core\Tests;

use BCC\Core\Media\MemberFileRemover;
use PHPUnit\Framework\TestCase;

/**
 * A stored file is removed only when it is proven to sit inside the folder the caller named.
 *
 * Each refusal case checks the END STATE on disk, not only the answer: the file it could have
 * reached is still there, byte for byte. A link is made with a real symlink, or a real junction
 * on a Windows host that cannot make symlinks; where neither can be made the case SKIPS, so
 * read the skip count before treating the link refusals as proven on a given run.
 */
final class MemberFileRemoverTest extends TestCase
{
    private string $base;
    private string $root;
    private string $outside;

    /** @var list<string> */
    private array $links = [];

    protected function setUp(): void
    {
        $tmp = realpath(sys_get_temp_dir());
        self::assertNotFalse($tmp);
        $this->base = str_replace('\\', '/', $tmp) . '/bcc-remover-' . bin2hex(random_bytes(6));
        $this->root = $this->base . '/users';
        $this->outside = $this->base . '/elsewhere';
        mkdir($this->root, 0777, true);
        mkdir($this->outside, 0777, true);
        file_put_contents($this->outside . '/keep.jpg', 'precious');
    }

    protected function tearDown(): void
    {
        $this->cleanUp();
    }

    public function testItRemovesAFileInsideTheRoot(): void
    {
        $this->put('7/photos/a.jpg', 'x');

        self::assertSame(MemberFileRemover::REMOVED, MemberFileRemover::removeFile($this->root, $this->root . '/7/photos/a.jpg'));
        self::assertFileDoesNotExist($this->root . '/7/photos/a.jpg');
        self::assertDirectoryExists($this->root . '/7/photos', 'only the file goes, not its folder');
    }

    public function testAFileThatIsAlreadyGoneIsMissingNotAnError(): void
    {
        mkdir($this->root . '/7', 0777, true);

        self::assertSame(MemberFileRemover::MISSING, MemberFileRemover::removeFile($this->root, $this->root . '/7/a.jpg'));
        self::assertSame(MemberFileRemover::MISSING, MemberFileRemover::removeFile($this->root, $this->root . '/8/photos/a.jpg'), 'a missing parent is missing too');
    }

    public function testARootWithATrailingSeparatorAndMixedSeparatorsWorks(): void
    {
        $this->put('7/a.jpg', 'x');

        self::assertSame(
            MemberFileRemover::REMOVED,
            MemberFileRemover::removeFile($this->root . '/', str_replace('/', DIRECTORY_SEPARATOR, $this->root . '/7') . '/a.jpg')
        );
    }

    /** @return array<string, array{string}> */
    public static function outsidePaths(): array
    {
        return [
            'a sibling folder whose name starts like the root' => ['../users-other/a.jpg'],
            'a path that climbs out' => ['7/../../elsewhere/keep.jpg'],
            'a single dot part' => ['7/./a.jpg'],
            'the root itself' => [''],
            'a path with a NUL byte' => ["7/a.jpg\0.png"],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('outsidePaths')]
    public function testAPathOutsideTheRootIsRefusedAndNothingIsRemoved(string $relative): void
    {
        $this->put('7/a.jpg', 'x');
        mkdir($this->base . '/users-other', 0777, true);
        file_put_contents($this->base . '/users-other/a.jpg', 'neighbour');

        $path = $relative === '' ? $this->root : $this->root . '/' . $relative;

        self::assertSame(MemberFileRemover::REFUSED, MemberFileRemover::removeFile($this->root, $path));
        self::assertFileExists($this->outside . '/keep.jpg');
        self::assertFileExists($this->base . '/users-other/a.jpg');
        self::assertFileExists($this->root . '/7/a.jpg');
    }

    public function testAPathWrittenOutsideTheRootIsRefusedEvenWhenItExists(): void
    {
        self::assertSame(MemberFileRemover::REFUSED, MemberFileRemover::removeFile($this->root, $this->outside . '/keep.jpg'));
        self::assertSame('precious', file_get_contents($this->outside . '/keep.jpg'));
    }

    public function testAFolderIsNotAFile(): void
    {
        $this->put('7/photos/a.jpg', 'x');

        self::assertSame(MemberFileRemover::REFUSED, MemberFileRemover::removeFile($this->root, $this->root . '/7/photos'));
        self::assertFileExists($this->root . '/7/photos/a.jpg');
    }

    public function testARootThatDoesNotExistRefusesEverything(): void
    {
        self::assertSame(MemberFileRemover::REFUSED, MemberFileRemover::removeFile($this->base . '/nope', $this->base . '/nope/a.jpg'));
        self::assertSame(MemberFileRemover::REFUSED, MemberFileRemover::removeTree($this->base . '/nope', $this->base . '/nope/7')['status']);
        self::assertSame(MemberFileRemover::REFUSED, MemberFileRemover::removeFile('', '/a.jpg'));
    }

    public function testALinkToAFileIsRefusedAndItsTargetIsKept(): void
    {
        $this->put('7/real.jpg', 'x');
        $this->links[] = $this->root . '/7/link.jpg';
        if (!@symlink($this->outside . '/keep.jpg', $this->root . '/7/link.jpg')) {
            self::markTestSkipped('This host cannot make a file symlink.');
        }

        self::assertSame(MemberFileRemover::REFUSED, MemberFileRemover::removeFile($this->root, $this->root . '/7/link.jpg'));
        self::assertSame('precious', file_get_contents($this->outside . '/keep.jpg'));
        self::assertTrue(is_link($this->root . '/7/link.jpg'), 'the link is not removed either');
    }

    public function testAFileBelowALinkedFolderIsRefusedAndNothingOutsideIsRemoved(): void
    {
        mkdir($this->root . '/7', 0777, true);
        $this->linkDir($this->root . '/7/photos', $this->outside);

        self::assertSame(MemberFileRemover::REFUSED, MemberFileRemover::removeFile($this->root, $this->root . '/7/photos/keep.jpg'));
        self::assertSame('precious', file_get_contents($this->outside . '/keep.jpg'));
    }

    public function testALinkToAnotherMembersFolderInsideTheRootIsRefused(): void
    {
        $this->put('8/photos/a.jpg', 'neighbour');
        mkdir($this->root . '/7', 0777, true);
        $this->linkDir($this->root . '/7/photos', $this->root . '/8/photos');

        self::assertSame(MemberFileRemover::REFUSED, MemberFileRemover::removeFile($this->root, $this->root . '/7/photos/a.jpg'));
        self::assertSame(MemberFileRemover::REFUSED, MemberFileRemover::removeTree($this->root, $this->root . '/7/photos')['status']);
        self::assertFileExists($this->root . '/8/photos/a.jpg', 'a link that stays inside the users folder still must not be followed');
    }

    public function testALinkedRootFolderForTheMemberIsRefusedAsATree(): void
    {
        $this->linkDir($this->root . '/7', $this->outside);

        $result = MemberFileRemover::removeTree($this->root, $this->root . '/7');

        self::assertSame(MemberFileRemover::REFUSED, $result['status']);
        self::assertSame('precious', file_get_contents($this->outside . '/keep.jpg'));
        self::assertNull(MemberFileRemover::measureTree($this->root, $this->root . '/7'));
    }

    public function testATreeIsRemovedWithItsFilesAndFolders(): void
    {
        $this->put('7/avatar.jpg', '12345');
        $this->put('7/photos/a.jpg', '1234');
        $this->put('7/photos/thumbs/a-s.jpg', '12');
        $this->put('7/photos/.hidden', '1');
        $this->put('8/keep.jpg', 'neighbour');

        $result = MemberFileRemover::removeTree($this->root, $this->root . '/7');

        self::assertSame(MemberFileRemover::REMOVED, $result['status']);
        self::assertSame(4, $result['files']);
        self::assertSame(12, $result['bytes']);
        self::assertDirectoryDoesNotExist($this->root . '/7');
        self::assertFileExists($this->root . '/8/keep.jpg');
        self::assertDirectoryExists($this->root, 'the root stays');
    }

    public function testMeasuringATreeChangesNothing(): void
    {
        $this->put('7/a.jpg', '123');
        $this->put('7/photos/b.jpg', '45');

        self::assertSame(['files' => 2, 'bytes' => 5], MemberFileRemover::measureTree($this->root, $this->root . '/7'));
        self::assertFileExists($this->root . '/7/photos/b.jpg');
    }

    public function testATreeWithALinkInsideIsLeftWholeNotTrimmed(): void
    {
        $this->put('7/a.jpg', 'x');
        $this->put('7/photos/b.jpg', 'y');
        $this->linkDir($this->root . '/7/photos/out', $this->outside);

        $result = MemberFileRemover::removeTree($this->root, $this->root . '/7');

        self::assertSame(MemberFileRemover::REFUSED, $result['status']);
        self::assertFileExists($this->root . '/7/a.jpg', 'no file of a refused tree is removed');
        self::assertFileExists($this->root . '/7/photos/b.jpg');
        self::assertSame('precious', file_get_contents($this->outside . '/keep.jpg'));
    }

    public function testTheRootItselfIsNeverRemovedAsATree(): void
    {
        $this->put('7/a.jpg', 'x');

        self::assertSame(MemberFileRemover::REFUSED, MemberFileRemover::removeTree($this->root, $this->root)['status']);
        self::assertSame(MemberFileRemover::REFUSED, MemberFileRemover::removeTree($this->root, $this->root . '/7/..')['status']);
        self::assertFileExists($this->root . '/7/a.jpg');
    }

    public function testATreeThatIsAFileIsRefused(): void
    {
        $this->put('7', 'a file named like a folder');

        self::assertSame(MemberFileRemover::REFUSED, MemberFileRemover::removeTree($this->root, $this->root . '/7')['status']);
        self::assertFileExists($this->root . '/7');
    }

    public function testATreeThatDoesNotExistIsMissing(): void
    {
        self::assertSame(MemberFileRemover::MISSING, MemberFileRemover::removeTree($this->root, $this->root . '/7')['status']);
    }

    public function testATreeWithTooManyEntriesIsRefusedWholeAndTheCapIsExact(): void
    {
        $this->put('7/a', '1');
        $this->put('7/b', '1');
        $this->put('7/c', '1');

        $refused = MemberFileRemover::removeTree($this->root, $this->root . '/7', 2);
        self::assertSame(MemberFileRemover::REFUSED, $refused['status']);
        self::assertFileExists($this->root . '/7/a');
        self::assertNull(MemberFileRemover::measureTree($this->root, $this->root . '/7', 2));

        self::assertSame(['files' => 3, 'bytes' => 3], MemberFileRemover::measureTree($this->root, $this->root . '/7', 3), 'three entries fit a cap of three');
        self::assertSame(MemberFileRemover::REMOVED, MemberFileRemover::removeTree($this->root, $this->root . '/7', 3)['status']);
    }

    public function testATreeDeeperThanTheLimitIsRefusedAndOneAtTheLimitIsNot(): void
    {
        $atLimit = '7' . str_repeat('/d', MemberFileRemover::MAX_DEPTH);
        $this->put($atLimit . '/f', '1');
        self::assertSame(MemberFileRemover::REMOVED, MemberFileRemover::removeTree($this->root, $this->root . '/7')['status']);

        $tooDeep = '8' . str_repeat('/d', MemberFileRemover::MAX_DEPTH + 1);
        $this->put($tooDeep . '/f', '1');
        self::assertSame(MemberFileRemover::REFUSED, MemberFileRemover::removeTree($this->root, $this->root . '/8')['status']);
        self::assertFileExists($this->root . '/' . $tooDeep . '/f');
    }

    public function testAFileThatCannotBeRemovedIsFailedNotReportedRemoved(): void
    {
        if (DIRECTORY_SEPARATOR === '\\' || (function_exists('posix_geteuid') && posix_geteuid() === 0)) {
            self::markTestSkipped('A read-only folder does not stop this user (Windows, or root).');
        }
        $this->put('7/a.jpg', 'x');
        chmod($this->root . '/7', 0555);

        try {
            self::assertSame(MemberFileRemover::FAILED, MemberFileRemover::removeFile($this->root, $this->root . '/7/a.jpg'));
            self::assertSame(MemberFileRemover::FAILED, MemberFileRemover::removeTree($this->root, $this->root . '/7')['status']);
        } finally {
            chmod($this->root . '/7', 0755);
        }
        self::assertFileExists($this->root . '/7/a.jpg');
    }

    private function put(string $relative, string $bytes): void
    {
        $path = $this->root . '/' . $relative;
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        file_put_contents($path, $bytes);
    }

    /** A folder link: a real symlink, or a real junction where symlinks cannot be made. */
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

    /** Removes a test tree. The links this test made are removed FIRST, as links, so nothing is followed. */
    private function cleanUp(): void
    {
        foreach ($this->links as $link) {
            if (!file_exists($link) && !is_link($link)) {
                continue;
            }
            // A junction or folder symlink goes with rmdir on Windows; a symlink with unlink elsewhere.
            if (!@rmdir($link)) {
                @unlink($link);
            }
        }
        self::wipe($this->base);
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
            @chmod($path, 0777);
            @rmdir($path);

            return;
        }
        if (file_exists($path)) {
            @unlink($path);
        }
    }
}
