<?php

declare(strict_types=1);

namespace BCC\Core\Tests;

use BCC\Core\CLI\CleanStoredImagesCommand;
use BCC\Core\Media\ImageNormaliser;
use BCC\Core\Media\StoredImageCleaner as Cleaner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

/**
 * The one-time clean-up of pictures stored before uploads were cleaned.
 *
 *   - counts only in a dry run: nothing written, no file name or id in a report;
 *   - a file comes out clean and showing the same pixels, in the same mode and
 *     with the same modification time, and a second run changes nothing;
 *   - a photo stored on its side keeps a one-tag Orientation block and is NEVER
 *     turned; a PNG with a non-upright tag is left alone;
 *   - only member-made pictures are touched; every other is counted;
 *   - the first write error stops the run; a limit stops it too.
 */
final class StoredImageCleanerTest extends TestCase
{
    private const NOTE = 'GPS FakeCam 12.58 -98.76';

    private string $root = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = str_replace('\\', '/', sys_get_temp_dir()) . '/bcc-stored-' . bin2hex(random_bytes(4));
        mkdir($this->root, 0777, true);
    }

    protected function tearDown(): void
    {
        $this->remove($this->root);
        parent::tearDown();
    }

    private function remove(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            @unlink($path);

            return;
        }
        foreach (glob($path . '/{,.}*', GLOB_BRACE) ?: [] as $item) {
            if (basename($item) !== '.' && basename($item) !== '..') {
                $this->remove($item);
            }
        }
        @rmdir($path);
    }

    private function put(string $relative, string $bytes): string
    {
        $path = $this->root . '/' . $relative;
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        file_put_contents($path, $bytes);

        return $path;
    }

    // ── fixtures ───────────────────────────────────────────────────────

    private static function segment(int $marker, string $payload): string
    {
        return "\xFF" . chr($marker) . pack('n', strlen($payload) + 2) . $payload;
    }

    /** A TIFF block with the Orientation tag and some personal data behind it. */
    private static function tiff(int $orientation): string
    {
        return 'II*' . "\0" . pack('V', 8) . pack('v', 1) . pack('vvV', 0x0112, 3, 1) . pack('v', $orientation) . "\0\0"
            . pack('V', 0) . self::NOTE;
    }

    /** A 16x8 four-colour JPEG made by GD, with EXIF (orientation + personal data), a comment and a trailer. */
    private static function photo(int $orientation, bool $withMetadata = true): string
    {
        $im = imagecreatetruecolor(16, 8);
        foreach ([[0, 0, 7, 3, [255, 0, 0]], [8, 0, 15, 3, [0, 255, 0]], [0, 4, 7, 7, [0, 0, 255]], [8, 4, 15, 7, [255, 255, 0]]] as [$x1, $y1, $x2, $y2, $rgb]) {
            imagefilledrectangle($im, $x1, $y1, $x2, $y2, (int) imagecolorallocate($im, $rgb[0], $rgb[1], $rgb[2]));
        }
        ob_start();
        imagejpeg($im, null, 90);
        $jpeg = (string) ob_get_clean();
        if (!$withMetadata) {
            return $jpeg;
        }
        // After SOI: EXIF, a comment; after the end marker: a trailer (a phone's second picture or video).
        return "\xFF\xD8" . self::segment(0xE1, "Exif\0\0" . self::tiff($orientation))
            . self::segment(0xFE, self::NOTE) . substr($jpeg, 2) . 'TRAILER ' . self::NOTE;
    }

    private static function pixels(string $jpeg): string
    {
        $image = imagecreatefromstring($jpeg);
        self::assertNotFalse($image);
        imagesavealpha($image, true);
        ob_start();
        imagepng($image, null, 0);

        return (string) ob_get_clean();
    }

    // ── names and paths ────────────────────────────────────────────────

    /** @return array<string, array{string, bool}> */
    public static function scopeProvider(): array
    {
        return [
            'a member avatar'         => ['peepso/users/12/abc-avatar.jpg', true],
            'a group picture'         => ['peepso/groups/7/cover.jpg', true],
            'a page picture'          => ['peepso/pages/7/logo.png', true],
            'a background'            => ['peepso/backgrounds/x.jpg', true],
            'a blog cover'            => ['uploads/2026/12/cover-image-300x200.jpg', true],
            'an admin media file'     => ['uploads/2026/12/team.jpg', false],
            'a cover-named file elsewhere' => ['somewhere/cover-a.jpg', false],
        ];
    }

    #[DataProvider('scopeProvider')]
    public function testOnlyMemberMadePicturesAreInScope(string $relative, bool $member): void
    {
        self::assertSame($member, Cleaner::isMemberMade($relative));
    }

    public function testAReportNeverShowsAnIdOrAHash(): void
    {
        self::assertSame('peepso/users/#/photos/thumbs', Cleaner::directoryPattern('peepso/users/1234/photos/thumbs/x.jpg'));
        self::assertSame('peepso/users/#/#', Cleaner::directoryPattern('peepso/users/1234/0123456789abcdef0123/x.jpg'));
        self::assertSame('uploads/#/#', Cleaner::directoryPattern('uploads/2026/12/cover-a.jpg'));
    }

    // ── what is looked at ──────────────────────────────────────────────

    public function testALinkIsNeverFollowed(): void
    {
        $this->put('elsewhere/real.jpg', 'x');
        mkdir($this->root . '/peepso', 0777, true);
        if (!@symlink($this->root . '/elsewhere', $this->root . '/peepso/link')) {
            self::markTestSkipped('This host cannot create a symbolic link.');
        }

        $found = array_map(static fn (array $f): string => $f['relative'], iterator_to_array(Cleaner::files($this->root . '/peepso'), false));

        self::assertSame([], $found, 'nothing is reached through a link');
    }

    public function testAFileOverTheSizeCeilingIsNotReadOrChanged(): void
    {
        $bytes = "\xFF\xD8\xFF" . str_repeat("\0", ImageNormaliser::MAX_BYTES);
        $path  = $this->put('peepso/users/1/big.jpg', $bytes);

        $done = Cleaner::process($path, true);

        self::assertSame(Cleaner::TOO_LARGE, $done['outcome']);
        self::assertSame(strlen($bytes), filesize($path));
    }

    public function testItFindsPicturesEverywhereUnderTheContentFolderExceptPluginThemeAndCacheTrees(): void
    {
        foreach (['peepso/users/1/a.jpg', 'uploads/2026/12/b.png', 'brand-new-dir/c.webp', 'plugins/p/d.jpg', 'themes/t/e.jpg', 'cache/f.jpg', 'peepso/plugins/g.jpg', 'peepso/users/1/h.txt', 'peepso/users/1/.bcc-clean-aa.tmp'] as $relative) {
            $this->put($relative, 'x');
        }

        $found = array_map(static fn (array $f): string => $f['relative'], iterator_to_array(Cleaner::files($this->root), false));
        sort($found);

        self::assertSame(['brand-new-dir/c.webp', 'peepso/users/1/a.jpg', 'uploads/2026/12/b.png'], $found);
    }

    // ── a dry run reads and counts, nothing else ───────────────────────

    #[RequiresPhpExtension('gd')]
    public function testACountWritesNothingAndNamesNothing(): void
    {
        $path   = $this->put('peepso/users/4321/photos/secret-name.jpg', self::photo(1));
        $other  = $this->put('uploads/2026/12/team.jpg', self::photo(1));
        $before = [file_get_contents($path), file_get_contents($other)];

        $report = Cleaner::run($this->root, false);

        self::assertSame($before, [file_get_contents($path), file_get_contents($other)]);
        self::assertSame([], glob($this->root . '/peepso/users/4321/photos/.bcc-clean-*') ?: []);
        self::assertSame(['peepso/users/#/photos | jpeg' => [Cleaner::WOULD_CHANGE => 1], 'uploads/#/# | other' => [Cleaner::NOT_IN_SCOPE => 1]], $report['rows']);
        $text = implode("\n", CleanStoredImagesCommand::lines($report, false));
        foreach (['secret-name', '4321', 'team.jpg'] as $leak) {
            self::assertStringNotContainsString($leak, $text);
        }
    }

    // ── the cleaning, per file ─────────────────────────────────────────

    #[RequiresPhpExtension('gd')]
    public function testAPictureComesOutCleanWithTheSamePixelsModeAndTime(): void
    {
        $original = self::photo(1);
        $path     = $this->put('peepso/users/1/a.jpg', $original);
        chmod($path, 0640);
        touch($path, 1_700_000_000);
        clearstatcache();
        $mode = fileperms($path) & 0777;

        $report = Cleaner::run($this->root, true);

        $after = (string) file_get_contents($path);
        self::assertSame(1, $report['changed']);
        self::assertStringNotContainsString('FakeCam', $after, 'the personal data is gone');
        self::assertStringNotContainsString('TRAILER', $after, 'and so is everything after the picture');
        self::assertSame(self::pixels($original), self::pixels($after), 'the picture is the same');
        clearstatcache();
        self::assertSame(1_700_000_000, filemtime($path), 'modification time kept');
        self::assertSame($mode, fileperms($path) & 0777, 'mode kept');
        self::assertSame([], glob($this->root . '/peepso/users/1/.bcc-clean-*') ?: [], 'no temp file left');
    }

    #[RequiresPhpExtension('gd')]
    public function testASecondRunChangesNothing(): void
    {
        $path = $this->put('peepso/users/1/a.jpg', self::photo(1));
        Cleaner::run($this->root, true);
        $once = (string) file_get_contents($path);

        $report = Cleaner::run($this->root, true);

        self::assertSame($once, file_get_contents($path), 'byte for byte');
        self::assertSame(0, $report['changed']);
        self::assertSame([Cleaner::CLEAN => 1], $report['rows']['peepso/users/# | jpeg']);
    }

    #[RequiresPhpExtension('gd')]
    public function testAPhotoOnItsSideKeepsOnlyItsOrientationAndIsNeverTurned(): void
    {
        $original = self::photo(6);
        $path     = $this->put('peepso/users/1/side.jpg', $original);

        Cleaner::run($this->root, true);

        $after = (string) file_get_contents($path);
        $clean = ImageNormaliser::clean($after);
        self::assertNotNull($clean);
        self::assertSame(6, $clean['orientation'], 'it displays exactly as before');
        self::assertStringNotContainsString('FakeCam', $after);
        self::assertSame([16, 8], array_slice((array) getimagesizefromstring($after), 0, 2), 'the pixels are not turned');
        self::assertSame(self::pixels($original), self::pixels($after));

        // A file that already holds only that small block is left byte for byte.
        Cleaner::run($this->root, true);
        self::assertSame($after, file_get_contents($path));
        $report = Cleaner::run($this->root, true);
        self::assertSame(0, $report['changed']);
    }

    #[RequiresPhpExtension('gd')]
    public function testThePictureOfAFileWithATrailerIsUnchangedAndTheTrailerIsGone(): void
    {
        $plain = self::photo(1, false);
        $path  = $this->put('peepso/users/1/a.jpg', $plain . 'a second picture or a video: ' . self::NOTE);

        Cleaner::run($this->root, true);

        $first = ImageNormaliser::clean($plain);
        self::assertNotNull($first);
        self::assertSame($first['bytes'], file_get_contents($path), 'exactly the first picture, cleaned');
        self::assertSame(self::pixels($plain), self::pixels((string) file_get_contents($path)));
    }

    public function testAPngWithANonUprightTagIsLeftAlone(): void
    {
        $chunk = static fn (string $t, string $d): string => pack('N', strlen($d)) . $t . $d . pack('N', crc32($t . $d));
        $png   = "\x89PNG\r\n\x1A\n" . $chunk('IHDR', pack('NNCCCCC', 1, 1, 8, 2, 0, 0, 0))
            . $chunk('eXIf', self::tiff(6)) . $chunk('IDAT', (string) gzcompress("\0\xFF\0\0")) . $chunk('IEND', '');
        $path = $this->put('peepso/users/1/a.png', $png);

        $report = Cleaner::run($this->root, true);

        self::assertSame($png, file_get_contents($path));
        self::assertSame([Cleaner::LEFT_ORIENTED => 1], $report['rows']['peepso/users/# | png']);
    }

    public function testANameWithOtherContentAndATruncatedPictureAreLeftAlone(): void
    {
        $text  = $this->put('peepso/users/1/a.jpg', 'this is not a picture');
        $cut   = $this->put('peepso/users/1/b.jpg', substr(self::photoOrFallback(), 0, 40));
        $keep  = [file_get_contents($text), file_get_contents($cut)];

        $report = Cleaner::run($this->root, true);

        self::assertSame($keep, [file_get_contents($text), file_get_contents($cut)]);
        self::assertSame(0, $report['changed']);
    }

    private static function photoOrFallback(): string
    {
        return extension_loaded('gd') ? self::photo(1) : "\xFF\xD8\xFF\xE0" . str_repeat('A', 80);
    }

    #[RequiresPhpExtension('gd')]
    public function testAPictureOutsideMemberMadeFoldersIsCountedAndNeverTouched(): void
    {
        $path = $this->put('uploads/2026/12/team.jpg', self::photo(1));
        $before = file_get_contents($path);

        $report = Cleaner::run($this->root, true);

        self::assertSame($before, file_get_contents($path));
        self::assertSame([Cleaner::NOT_IN_SCOPE => 1], $report['rows']['uploads/#/# | other']);
    }

    #[RequiresPhpExtension('gd')]
    public function testWhenThePixelsAreNotProvenEqualTheOriginalIsKept(): void
    {
        $path = $this->put('peepso/users/1/a.jpg', self::photo(1));
        $before = file_get_contents($path);

        foreach ([false, null] as $verdict) {
            $done = Cleaner::process($path, true, static fn (string $a, string $b): ?bool => $verdict);

            self::assertSame(Cleaner::KEPT_ORIGINAL, $done['outcome']);
            self::assertSame($before, file_get_contents($path));
            self::assertSame([], glob($this->root . '/peepso/users/1/.bcc-clean-*') ?: []);
        }
    }

    #[RequiresPhpExtension('gd')]
    public function testThePixelComparisonSeesADifferenceAndAnEquality(): void
    {
        $a = self::photo(1, false);
        $im = imagecreatetruecolor(16, 8);
        ob_start();
        imagejpeg($im, null, 90);
        $other = (string) ob_get_clean();

        self::assertTrue(Cleaner::pixelsEqual($a, $a . 'trailing'));
        self::assertFalse(Cleaner::pixelsEqual($a, $other));
        self::assertNull(Cleaner::pixelsEqual($a, 'not a picture'));
    }

    // ── a limit and the first write error ──────────────────────────────

    #[RequiresPhpExtension('gd')]
    public function testALimitStopsAfterThatManyFilesChanged(): void
    {
        foreach ([1, 2, 3] as $id) {
            $this->put("peepso/users/$id/a.jpg", self::photo(1));
        }

        $report = Cleaner::run($this->root, true, 2);

        self::assertSame(2, $report['changed']);
        self::assertSame('the limit was reached', $report['stopped']);
        $left = 0;
        foreach ([1, 2, 3] as $id) {
            $left += str_contains((string) file_get_contents($this->root . "/peepso/users/$id/a.jpg"), 'FakeCam') ? 1 : 0;
        }
        self::assertSame(1, $left, 'one file waits for the next run');
    }

    public function testTheFirstWriteErrorStopsTheRun(): void
    {
        foreach ([1, 2, 3] as $id) {
            $this->put("peepso/users/$id/a.jpg", 'x');
        }
        $seen = 0;
        $processor = static function (string $path, bool $apply) use (&$seen): array {
            $seen++;

            return ['outcome' => $seen === 2 ? Cleaner::WRITE_FAILED : Cleaner::CHANGED, 'kind' => 'jpeg', 'bytes' => 1];
        };

        $report = Cleaner::run($this->root, true, 0, $processor);

        self::assertSame(2, $seen, 'the third file is never looked at');
        self::assertSame('a write failed', $report['stopped']);
        self::assertSame(1, $report['changed']);
    }

    // ── the command's arguments ────────────────────────────────────────

    /** @return array<string, array{list<string>, array<string, mixed>}> */
    public static function badArguments(): array
    {
        return [
            'a positional'           => [['x'], []],
            'an unknown flag'        => [[], ['force' => true]],
            'a valued --apply'       => [[], ['apply' => 'yes']],
            'an empty --confirm'     => [[], ['confirm' => '']],
            'a zero --limit'         => [[], ['limit' => '0']],
            'a word --limit'         => [[], ['limit' => 'many']],
            'a negative --limit'     => [[], ['limit' => '-3']],
        ];
    }

    /**
     * @param list<string>         $args
     * @param array<string, mixed> $assoc
     */
    #[DataProvider('badArguments')]
    public function testBadArgumentsAreRefused(array $args, array $assoc): void
    {
        self::assertFalse(CleanStoredImagesCommand::parse($args, $assoc)['ok']);
    }

    public function testNoOptionsMeansCountOnlyAndTheTokenIsBoundToTheEnvironment(): void
    {
        self::assertSame(['ok' => true, 'apply' => false, 'confirm' => null, 'limit' => 0], CleanStoredImagesCommand::parse([], []));
        self::assertSame(['ok' => true, 'apply' => true, 'confirm' => 'abc', 'limit' => 5], CleanStoredImagesCommand::parse([], ['apply' => true, 'confirm' => 'abc', 'limit' => '5']));
        self::assertNotSame(CleanStoredImagesCommand::token('staging'), CleanStoredImagesCommand::token('production'));
        self::assertSame(16, strlen(CleanStoredImagesCommand::token('staging')));
    }
}
