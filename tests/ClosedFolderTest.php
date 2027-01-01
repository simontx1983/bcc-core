<?php

declare(strict_types=1);

namespace BCC\Core\Tests;

use BCC\Core\Media\ClosedFolder;
use PHPUnit\Framework\TestCase;

/** Every case looks at the files on disk, not only at the answer. */
final class ClosedFolderTest extends TestCase
{
    private const NAME = '0123456789abcdef0123456789abcdef/0';

    private string $base;
    private string $web;
    private string $root;
    private string $closed;

    protected function setUp(): void
    {
        $tmp = realpath(sys_get_temp_dir());
        self::assertNotFalse($tmp);
        $this->base   = str_replace('\\', '/', $tmp) . '/bcc-closed-' . bin2hex(random_bytes(6));
        $this->web    = $this->base . '/web';
        $this->root   = $this->web . '/content';
        $this->closed = $this->base . '/closed';
        mkdir($this->root . '/7/photos', 0777, true);
        mkdir($this->closed);
        file_put_contents($this->root . '/7/photos/a.jpg', 'picture');
        touch($this->root . '/7/photos/a.jpg', 1700000000);
    }

    protected function tearDown(): void
    {
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->base, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->base);
    }

    public function testAFileGoesInAndComesBackUnchanged(): void
    {
        $place = $this->root . '/7/photos/a.jpg';

        self::assertSame(ClosedFolder::MOVED, $this->folder()->takeIn($this->root, $place, self::NAME));
        self::assertFileDoesNotExist($place);
        self::assertSame('picture', file_get_contents($this->closed . '/' . self::NAME));
        self::assertTrue($this->folder()->holds(self::NAME));

        self::assertSame(ClosedFolder::MOVED, $this->folder()->putBack(self::NAME, $this->root, $place));
        clearstatcache();
        self::assertSame('picture', file_get_contents($place));
        self::assertSame(1700000000, filemtime($place));
        self::assertFalse($this->folder()->holds(self::NAME));
        self::assertSame(['.', '..'], scandir($this->closed), 'the empty case folder goes');
    }

    public function testACaseFolderStaysWhileItHoldsAnotherFile(): void
    {
        file_put_contents($this->root . '/7/photos/b.jpg', 'second');
        $second = substr(self::NAME, 0, -1) . '1';
        $this->folder()->takeIn($this->root, $this->root . '/7/photos/a.jpg', self::NAME);
        $this->folder()->takeIn($this->root, $this->root . '/7/photos/b.jpg', $second);

        $this->folder()->putBack(self::NAME, $this->root, $this->root . '/7/photos/a.jpg');

        self::assertSame('second', file_get_contents($this->closed . '/' . $second));
    }

    public function testNothingIsEverWrittenOver(): void
    {
        $place = $this->root . '/7/photos/a.jpg';
        $this->folder()->takeIn($this->root, $place, self::NAME);
        file_put_contents($place, 'a new one');

        self::assertSame(ClosedFolder::REFUSED, $this->folder()->takeIn($this->root, $place, self::NAME));
        self::assertSame(ClosedFolder::REFUSED, $this->folder()->putBack(self::NAME, $this->root, $place));
        self::assertSame('a new one', file_get_contents($place));
        self::assertSame('picture', file_get_contents($this->closed . '/' . self::NAME));
    }

    public function testAFileThatIsNotThereIsMissing(): void
    {
        self::assertSame(ClosedFolder::MISSING, $this->folder()->takeIn($this->root, $this->root . '/7/photos/b.jpg', self::NAME));
        self::assertSame(ClosedFolder::MISSING, $this->folder()->putBack(self::NAME, $this->root, $this->root . '/7/photos/b.jpg'));
    }

    /** The CI server has a second disk in memory; where there is none, nothing can be tried. */
    public function testBetweenTwoDisksNothingMoves(): void
    {
        $memory = '/dev/shm';
        if (!is_dir($memory) || !is_writable($memory) || stat($memory)['dev'] === stat($this->base)['dev']) {
            self::markTestSkipped('only one disk here');
        }
        $far = $memory . '/bcc-closed-' . bin2hex(random_bytes(6));
        mkdir($far, 0700);
        try {
            $folder = ClosedFolder::at($far, $this->base . '/web');
            self::assertNotNull($folder);
            self::assertSame(ClosedFolder::FAILED, $folder->takeIn($this->root, $this->root . '/7/photos/a.jpg', self::NAME));
            self::assertFileExists($this->root . '/7/photos/a.jpg');
            self::assertFalse($folder->holds(self::NAME));
        } finally {
            @rmdir($far . '/' . dirname(self::NAME));
            rmdir($far);
        }
    }

    public function testAFileWhoseFolderIsGoneStaysClosed(): void
    {
        $place = $this->root . '/7/photos/a.jpg';
        $this->folder()->takeIn($this->root, $place, self::NAME);
        rmdir($this->root . '/7/photos');

        self::assertSame(ClosedFolder::MISSING, $this->folder()->putBack(self::NAME, $this->root, $place));
        self::assertTrue($this->folder()->holds(self::NAME));
        self::assertDirectoryDoesNotExist($this->root . '/7/photos');
    }

    public function testAPathOutsideTheRootIsRefused(): void
    {
        file_put_contents($this->web . '/wp-config.php', 'secret');

        self::assertSame(ClosedFolder::REFUSED, $this->folder()->takeIn($this->root, $this->root . '/../wp-config.php', self::NAME));
        self::assertSame(ClosedFolder::REFUSED, $this->folder()->takeIn($this->root, $this->root . '/7/photos', self::NAME), 'a folder');
        self::assertFileExists($this->web . '/wp-config.php');

        $this->folder()->takeIn($this->root, $this->root . '/7/photos/a.jpg', self::NAME);
        self::assertSame(ClosedFolder::REFUSED, $this->folder()->putBack(self::NAME, $this->root, $this->root . '/../a.jpg'));
        self::assertFileDoesNotExist($this->web . '/a.jpg');
    }

    public function testOnlyItsOwnKindOfNameIsTaken(): void
    {
        foreach (['../../web/x', 'a.jpg', str_repeat('a', 32), str_repeat('a', 32) . '/../0', self::NAME . "\n", ''] as $name) {
            self::assertSame(ClosedFolder::REFUSED, $this->folder()->takeIn($this->root, $this->root . '/7/photos/a.jpg', $name), $name);
        }
        self::assertFileExists($this->root . '/7/photos/a.jpg');
    }

    public function testAFolderWithAnAddressIsNotUsed(): void
    {
        mkdir($this->web . '/closed');

        self::assertNull(ClosedFolder::at($this->web . '/closed', $this->web), 'inside the web folder');
        self::assertNull(ClosedFolder::at($this->web, $this->web), 'the web folder');
        self::assertNull(ClosedFolder::at($this->base, $this->web), 'around the web folder');
        self::assertNull(ClosedFolder::at($this->base . '/nowhere', $this->web));
        self::assertNull(ClosedFolder::at('', $this->web));
        self::assertNull(ClosedFolder::at($this->closed, ''));
        self::assertNotNull(ClosedFolder::at($this->closed, $this->web));
    }

    public function testWithoutTheSettingThereIsNoFolder(): void
    {
        self::assertFalse(defined(ClosedFolder::SETTING));
        self::assertNull(ClosedFolder::fromSettings());
    }

    private function folder(): ClosedFolder
    {
        $folder = ClosedFolder::at($this->closed, $this->web);
        self::assertNotNull($folder);

        return $folder;
    }
}
