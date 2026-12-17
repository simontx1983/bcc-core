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
        // Only folder names on a fixed list are shown: an id, a hash, a handle or a name never is.
        foreach (['u1234', 'grp-77', 'ab12cd34', 'jane.doe', 'janedoe', 'ABC'] as $part) {
            self::assertSame('peepso/users/#', Cleaner::directoryPattern('peepso/users/' . $part . '/x.jpg'), $part);
        }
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


    // ── a picture too large to compare is never decoded ───────────────

    /** A tiny PNG whose header declares $w x $h; with $text it carries a text chunk. */
    private static function pngDeclaring(int $w, int $h, bool $text): string
    {
        $chunk = static fn (string $type, string $data): string => pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
        $png   = "\x89PNG\r\n\x1A\n" . $chunk('IHDR', pack('NNCCCCC', $w, $h, 8, 2, 0, 0, 0));
        if ($text) {
            $png .= $chunk('tEXt', "Comment\0" . self::NOTE);
        }

        return $png . $chunk('IDAT', (string) gzcompress("\0\xFF\x00\x00")) . $chunk('IEND', '');
    }

    /** @return array<string, array{int, int}> */
    public static function oversizeProvider(): array
    {
        return [
            'a side over the ceiling' => [12000, 12000],
            'an area over the ceiling' => [9000, 9000],
            'a long thin one'         => [10001, 2],
        ];
    }

    #[DataProvider('oversizeProvider')]
    public function testASmallFileDeclaringAHugePictureIsNeverDecoded(int $w, int $h): void
    {
        $bytes = self::pngDeclaring($w, $h, true);
        $path  = $this->put('peepso/users/1/huge.png', $bytes);
        $compared = 0;

        foreach ([false, true] as $apply) {
            $done = Cleaner::process($path, $apply, static function () use (&$compared): bool {
                $compared++;

                return true;
            });

            self::assertSame(Cleaner::TOO_LARGE_WITH_METADATA, $done['outcome']);
            self::assertSame($bytes, file_get_contents($path), 'left as it is');
        }
        self::assertSame(0, $compared, 'no decode, no comparison');
    }

    public function testTheMemoryLeftDecidesWhetherAPictureIsDecoded(): void
    {
        $bytes = self::pngDeclaring(5000, 4000, false); // within the side and area limits: 20 million pixels
        $path  = $this->put('peepso/users/1/big.png', $bytes);
        $limit = (string) ini_get('memory_limit');
        try {
            if (@ini_set('memory_limit', '200M') === false) {
                self::markTestSkipped('The memory limit cannot be lowered here.');
            }
            $done = Cleaner::process($path, true);
        } finally {
            ini_set('memory_limit', $limit);
        }

        self::assertSame(Cleaner::TOO_LARGE, $done['outcome'], 'no metadata in it, and not enough memory to compare');
        self::assertSame($bytes, file_get_contents($path));
    }

    public function testTooLargeIsCountedOnItsOwnLineSplitByMetadata(): void
    {
        $this->put('peepso/users/1/a.png', self::pngDeclaring(12000, 12000, true));
        $this->put('peepso/users/2/b.png', self::pngDeclaring(12000, 12000, true));
        $this->put('peepso/users/3/c.png', self::pngDeclaring(12000, 12000, false));

        $report = Cleaner::run($this->root, false);
        $text   = implode("\n", CleanStoredImagesCommand::lines($report, false));

        self::assertEqualsCanonicalizing([Cleaner::TOO_LARGE_WITH_METADATA => 2, Cleaner::TOO_LARGE => 1], $report['rows']['peepso/users/# | png']);
        self::assertSame(2, $report['rows']['peepso/users/# | png'][Cleaner::TOO_LARGE_WITH_METADATA]);
        self::assertStringContainsString('Too large to clean safely, left as they are: 3', $text);
        self::assertStringContainsString('carrying (or possibly carrying) embedded metadata: 2', $text);
        self::assertStringContainsString('carrying none: 1', $text);
    }

    public function testAFileOverTheByteCeilingIsLeftAsItIsAndCountedAsTooLarge(): void
    {
        $bytes = "\xFF\xD8\xFF" . str_repeat("\0", ImageNormaliser::MAX_BYTES);
        $path  = $this->put('peepso/users/1/big.jpg', $bytes);

        $done = Cleaner::process($path, true);

        self::assertSame(Cleaner::TOO_LARGE_WITH_METADATA, $done['outcome'], 'what cannot be told counts as carrying it');
        self::assertSame(strlen($bytes), filesize($path));
    }

    // ── a file a member replaces meanwhile is left alone ───────────────

    #[RequiresPhpExtension('gd')]
    public function testAFileTheMemberReplacedWhileItWasBeingCleanedIsKept(): void
    {
        $path   = $this->put('peepso/users/1/a.jpg', self::photo(1));
        $theirs = self::photo(1, false) . 'the new picture';

        $done = Cleaner::process($path, true, static function () use ($path, $theirs): bool {
            file_put_contents($path, $theirs); // the member uploads a new avatar right now

            return true;
        });

        self::assertSame(Cleaner::KEPT_ORIGINAL, $done['outcome']);
        self::assertSame($theirs, file_get_contents($path), 'the new picture is still there');
        self::assertSame([], glob($this->root . '/peepso/users/1/.bcc-clean-*') ?: [], 'and no temp file is left');
    }

    #[RequiresPhpExtension('gd')]
    public function testAFileWhoseTimeChangedWhileItWasBeingCleanedIsKept(): void
    {
        $original = self::photo(1);
        $path     = $this->put('peepso/users/1/a.jpg', $original);
        touch($path, 1_700_000_000);

        $done = Cleaner::process($path, true, static function () use ($path): bool {
            touch($path, 1_700_000_500); // the same bytes, written again

            return true;
        });

        self::assertSame(Cleaner::KEPT_ORIGINAL, $done['outcome']);
        self::assertSame($original, file_get_contents($path));
    }

    #[RequiresPhpExtension('gd')]
    public function testOnlyOneApplyRunAtATime(): void
    {
        $path = $this->put('peepso/users/1/a.jpg', self::photo(1));
        $before = file_get_contents($path);
        $lock   = $this->root . '/test.lock';
        $other  = fopen($lock, 'cb');
        self::assertNotFalse($other);
        self::assertTrue(flock($other, LOCK_EX | LOCK_NB), 'the other run holds the lock');

        try {
            $blocked = Cleaner::run($this->root, true, 0, null, $lock);
            $count   = Cleaner::run($this->root, false, 0, null, $lock);
        } finally {
            flock($other, LOCK_UN);
            fclose($other);
        }
        $untouched = file_get_contents($path);
        $after     = Cleaner::run($this->root, true, 0, null, $lock);

        self::assertSame(Cleaner::STOP_LOCKED, $blocked['stopped']);
        self::assertSame(0, $blocked['files']);
        self::assertSame($before, $untouched, 'a blocked run changes nothing');
        self::assertSame('', $count['stopped'], 'a count needs no lock');
        self::assertSame(1, $after['changed'], 'and the lock is free again once the other run ends');
    }

    // ── the command refuses an apply it cannot place ───────────────────

    public function testApplyIsRefusedWhenTheEnvironmentIsNotNamed(): void
    {
        $token = CleanStoredImagesCommand::token('unknown');

        self::assertNotNull(CleanStoredImagesCommand::applyRefusal('unknown', $token, $token), 'even with the right token');
        self::assertNotNull(CleanStoredImagesCommand::applyRefusal('staging', 'wrong', CleanStoredImagesCommand::token('staging')));
        self::assertNull(CleanStoredImagesCommand::applyRefusal('staging', CleanStoredImagesCommand::token('staging'), CleanStoredImagesCommand::token('staging')));
    }

    // ── leftovers, links and folders that cannot be written ────────────

    public function testLeftoverTempFilesAreCountedAndOnlyOldOnesAreRemoved(): void
    {
        $old   = $this->put('peepso/users/1/.bcc-clean-0123456789ab.tmp', 'x');
        $fresh = $this->put('peepso/users/1/.bcc-clean-ba9876543210.tmp', 'x');
        $other = $this->put('peepso/users/1/.bcc-clean-notmine.tmp', 'x');
        $elsewhere = $this->put('brand-new-dir/.bcc-clean-0123456789ab.tmp', 'x');
        touch($old, time() - 7200);
        touch($elsewhere, time() - 7200);

        $count = Cleaner::run($this->root, false);
        self::assertSame([Cleaner::LEFTOVER_TEMP => 2], $count['rows']['peepso/users/# | temp']);
        self::assertArrayNotHasKey('# | temp', $count['rows'], 'a temp file outside the folders this command writes to is not ours to count');
        self::assertSame(0, $count['files'], 'a temp file is not a picture');
        self::assertFileExists($old);

        $apply = Cleaner::run($this->root, true, 0, null, $this->root . '/t.lock');
        self::assertSame(1, $apply['rows']['peepso/users/# | temp'][Cleaner::LEFTOVER_REMOVED]);
        self::assertSame(1, $apply['rows']['peepso/users/# | temp'][Cleaner::LEFTOVER_TEMP]);
        self::assertCount(2, $apply['rows']['peepso/users/# | temp']);
        self::assertFileDoesNotExist($old, 'an old one is removed');
        self::assertFileExists($fresh, 'a fresh one may be another run\'s work in progress');
        self::assertFileExists($other, 'a name that is not ours is never touched');
        self::assertFileExists($elsewhere, 'nor one outside the folders this command writes to');
    }

    public function testASkippedLinkIsCounted(): void
    {
        $this->put('elsewhere/real.jpg', 'x');
        mkdir($this->root . '/peepso', 0777, true);
        if (!@symlink($this->root . '/elsewhere', $this->root . '/peepso/link')) {
            self::markTestSkipped('This host cannot create a symbolic link.');
        }

        $report = Cleaner::run($this->root . '/peepso', false);

        self::assertSame(1, $report['links']);
        self::assertStringContainsString('Links skipped, never followed: 1', implode("\n", CleanStoredImagesCommand::lines($report, false)));
    }

    public function testAFolderThatCannotBeWrittenIsCounted(): void
    {
        $this->put('peepso/users/1/a.jpg', 'x');
        $dir = $this->root . '/peepso/users/1';
        @chmod($dir, 0555);
        clearstatcache();
        if (is_writable($dir)) {
            @chmod($dir, 0777);
            self::markTestSkipped('This host lets the process write to a read-only folder.');
        }

        try {
            $report = Cleaner::run($this->root, false);
        } finally {
            chmod($dir, 0777);
        }

        self::assertSame(1, $report['unwritable']);
        self::assertStringContainsString('Folders that cannot be written', implode("\n", CleanStoredImagesCommand::lines($report, false)));
    }

    #[RequiresPhpExtension('gd')]
    public function testGdAloneNeverVouchesForAnAnimation(): void
    {
        if (class_exists('\Imagick')) {
            self::markTestSkipped('Imagick sees every frame; this case is for a host with GD only.');
        }
        $a = self::photo(1, false);

        self::assertTrue(Cleaner::pixelsEqual($a, $a . 'trailing'), 'a still picture is compared');
        self::assertNull(Cleaner::pixelsEqual($a, $a . 'trailing', true), 'the first frame is not the whole animation');
    }

    #[RequiresPhpExtension('gd')]
    public function testAnAnimatedPictureIsKeptWhenOnlyGdCouldLookAtIt(): void
    {
        if (class_exists('\Imagick')) {
            self::markTestSkipped('Imagick sees every frame; this case is for a host with GD only.');
        }
        $gif  = "GIF89a\x01\x00\x01\x00\x80\x00\x00\xFF\xFF\xFF\x00\x00\x00"
            . "\x21\xFE\x08FakeCam!\x00" . "\x2C\x00\x00\x00\x00\x01\x00\x01\x00\x00\x02\x02\x44\x01\x00" . "\x3B";
        $path = $this->put('peepso/users/1/a.gif', $gif);

        foreach ([false, true] as $apply) {
            $done = Cleaner::process($path, $apply);

            self::assertSame(Cleaner::KEPT_ORIGINAL, $done['outcome'], 'a picture whose every frame cannot be compared stays as it is');
            self::assertSame($gif, file_get_contents($path));
        }
    }

    /**
     * Two frames, one colour each, with a comment block (the kind a camera app or an editor
     * leaves) put in right after the header and the colour table.
     *
     * @param list<string> $colours one colour per frame
     */
    private static function animatedGifWithComment(array $colours = ['red', 'blue']): string
    {
        $im = new \Imagick();
        foreach ($colours as $colour) {
            $frame = new \Imagick();
            $frame->newImage(6, 6, new \ImagickPixel($colour), 'gif');
            $frame->setImageDelay(10);
            $im->addImage($frame);
        }
        $im->setImageFormat('gif');
        $im->setImageIterations(0);
        $gif = $im->getImagesBlob();
        $im->clear();

        // Header (6) + screen descriptor (7) + the global colour table, when the flag says there is one.
        $flags = ord($gif[10]);
        $table = ($flags & 0x80) !== 0 ? 3 * (1 << (($flags & 0x07) + 1)) : 0;
        $at    = 13 + $table;

        return substr($gif, 0, $at) . "\x21\xFE\x08FakeCam!\x00" . substr($gif, $at);
    }

    private static function frameCount(string $gif): int
    {
        $im = new \Imagick();
        $im->readImageBlob($gif);
        $n = $im->getNumberImages();
        $im->clear();

        return $n;
    }

    /**
     * ⭐ An animated GIF on a host where Imagick can see every frame: the cleaner removes the
     * comment, keeps both frames, and only then replaces the file. (GD alone keeps such a
     * picture as it is; that case is the two tests above.)
     */
    public function testAnAnimatedGifIsCleanedWhenImagickComparesEveryFrame(): void
    {
        if (!class_exists('\Imagick')) {
            self::markTestSkipped('Needs Imagick: only it compares every frame of an animation.');
        }
        $gif = self::animatedGifWithComment();
        self::assertStringContainsString('FakeCam', $gif, 'premise: the fixture carries the comment');
        self::assertSame(2, self::frameCount($gif), 'premise: the fixture has two frames');
        $path = $this->put('peepso/users/1/a.gif', $gif);

        self::assertSame(Cleaner::WOULD_CHANGE, Cleaner::process($path, false)['outcome']);
        self::assertSame($gif, file_get_contents($path), 'a dry run changes nothing');

        self::assertSame(Cleaner::CHANGED, Cleaner::process($path, true)['outcome']);
        $after = (string) file_get_contents($path);
        self::assertStringNotContainsString('FakeCam', $after);
        self::assertSame(2, self::frameCount($after), 'both frames are still there');
        self::assertTrue(Cleaner::pixelsEqual($gif, $after, true), 'every frame decodes to the same pixels');

        self::assertSame(Cleaner::CLEAN, Cleaner::process($path, true)['outcome'], 'a second run finds nothing to do');
    }

    /** The comparison is what lets the file be replaced, so it must see the SECOND frame (anti-vacuity). */
    public function testTheAnimationComparisonSeesAFrameAfterTheFirst(): void
    {
        if (!class_exists('\Imagick')) {
            self::markTestSkipped('Needs Imagick: only it compares every frame of an animation.');
        }
        $same      = self::animatedGifWithComment(['red', 'blue']);
        $otherLast = self::animatedGifWithComment(['red', 'green']);

        self::assertTrue(Cleaner::pixelsEqual($same, $same . 'trailing', true));
        self::assertFalse(Cleaner::pixelsEqual($same, $otherLast, true), 'the first frames agree; the second does not');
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
