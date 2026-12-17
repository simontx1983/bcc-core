<?php

declare(strict_types=1);

namespace BCC\Core\Tests;

use BCC\Core\Media\ImageNormaliser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

/**
 * An uploaded photo is turned upright and stored without embedded metadata.
 *
 * ── HOW THE EVIDENCE IS GATHERED ───────────────────────────────────────
 * The rewrite is byte-level, so most cases need NO image extension and run on
 * every host (CI has none): the fixtures are real files built in this class
 * (a JPEG from an inert 8x8 container, a PNG, a WebP, a GIF), each with
 * made-up location, device, comment and trailing data added. Absence is
 * asserted on the BYTES, and the strongest case is exact equality: the
 * rewritten file is byte-for-byte the original picture without the metadata,
 * which also proves no pixel was touched.
 *
 * ⚠ Turning a photo needs GD or Imagick, so those cases carry
 * #[RequiresPhpExtension] and SKIP where it is missing: read the skip count
 * before treating the turn as proven on a given run.
 *
 * ── THE UPLOAD-TEMP-FILE CASE ──────────────────────────────────────────
 * testAnUploadTempFileRewrittenInPlaceIsStillAnUpload starts PHP's own web
 * server and posts a real multipart upload, because is_uploaded_file() is
 * only true for a file PHP itself received.
 */
final class ImageNormaliserTest extends TestCase
{
    /** An 8x8 JPEG with only a JFIF header and no thumbnail, produced by GD and stripped. */
    private const BASE_JPEG_B64 =
        '/9j/4AAQSkZJRgABAQEAYABgAAD/2wBDAAYEBAUEBAYFBQUGBgYHCQ4JCQgICRINDQoOFR'
        . 'IWFhUSFBQXGiEcFxgfGRQUHScdHyIjJSUlFhwpLCgkKyEkJST/2wBDAQYGBgkICREJCREk'
        . 'GBQYJCQkJCQkJCQkJCQkJCQkJCQkJCQkJCQkJCQkJCQkJCQkJCQkJCQkJCQkJCQkJCQkJC'
        . 'T/wAARCAAIAAgDASIAAhEBAxEB/8QAFQABAQAAAAAAAAAAAAAAAAAAAAb/xAAUEAEAAAAA'
        . 'AAAAAAAAAAAAAAAA/8QAFAEBAAAAAAAAAAAAAAAAAAAAB//EABQRAQAAAAAAAAAAAAAAAA'
        . 'AAAAD/2gAMAwEAAhEDEQA/AJQAnix//9k=';

    /** A 1x1 lossless WebP. */
    private const BASE_WEBP_B64 = 'UklGRhoAAABXRUJQVlA4TA4AAAAvAAAAEAcQERGIiP4HAA==';

    private const MAKE = "FakeCam\0";

    /** @var list<string> */
    private array $temps = [];

    protected function tearDown(): void
    {
        foreach ($this->temps as $p) {
            if (is_file($p)) {
                @unlink($p);
            }
        }
        $this->temps = [];
    }

    // ── fixtures ───────────────────────────────────────────────────────

    private static function baseJpeg(): string
    {
        $b = base64_decode(self::BASE_JPEG_B64, true);
        self::assertIsString($b);

        return $b;
    }

    /** The bytes after the JFIF header segment (everything the metadata is inserted in front of). */
    private static function afterJfif(string $jpeg): string
    {
        $len = (ord($jpeg[4]) << 8) | ord($jpeg[5]);

        return substr($jpeg, 4 + $len);
    }

    /**
     * An Exif TIFF block: Make, Orientation and a GPS IFD with invented coordinates.
     * Little-endian; offsets are counted from the start of this block.
     */
    private static function exifTiff(int $orientation): string
    {
        $entry = static fn (int $tag, int $type, int $count, string $v4): string => pack('vvV', $tag, $type, $count) . $v4;
        $make  = self::MAKE;
        $ifd0Size = 2 + 3 * 12 + 4;
        $gpsSize  = 2 + 3 * 12 + 4;
        $offMake = 8 + $ifd0Size;
        $offGps  = $offMake + strlen($make);
        $offLat  = $offGps + $gpsSize;

        $ifd0 = pack('v', 3)
            . $entry(0x010F, 2, strlen($make), pack('V', $offMake))
            . $entry(0x0112, 3, 1, pack('vv', $orientation, 0))
            . $entry(0x8825, 4, 1, pack('V', $offGps))
            . pack('V', 0);
        $gps = pack('v', 3)
            . $entry(0x0000, 1, 4, "\x02\x03\x00\x00")
            . $entry(0x0001, 2, 2, "N\0\0\0")
            . $entry(0x0002, 5, 3, pack('V', $offLat))
            . pack('V', 0);

        return "II*\0" . pack('V', 8) . $ifd0 . $make . $gps
            . pack('VVVVVV', 12, 1, 34, 1, 5678, 100);
    }

    private static function segment(int $marker, string $payload): string
    {
        return "\xFF" . chr($marker) . pack('n', strlen($payload) + 2) . $payload;
    }

    /** The base photo with every kind of metadata added: EXIF+GPS, XMP, IPTC, a comment, a JFIF thumbnail, a trailer. */
    private static function jpegWithMetadata(int $orientation = 1, string $icc = ''): string
    {
        $base = self::baseJpeg();
        $jfif = substr($base, 2, 4 + 14);                       // FFE0 + length + 14 payload bytes
        self::assertSame("\xFF\xE0", substr($jfif, 0, 2));

        $jfifWithThumb = self::segment(0xE0, substr($jfif, 4, 12) . "\x01\x01" . "\xAA\xBB\xCC");
        $meta = self::segment(0xE1, "Exif\0\0" . self::exifTiff($orientation))
            . self::segment(0xE1, "http://ns.adobe.com/xap/1.0/\0<x:xmpmeta>FakeCam 12.58 -98.76</x:xmpmeta>")
            . self::segment(0xED, "Photoshop 3.0\0" . '8BIM FakeCam caption')
            . self::segment(0xFE, 'FakeCam comment 12.58 -98.76')
            . self::segment(0xE5, 'vendor note FakeCam');
        $iccSegment = $icc === '' ? '' : self::segment(0xE2, "ICC_PROFILE\0\x01\x01" . $icc);

        return "\xFF\xD8" . $jfifWithThumb . $meta . $iccSegment . self::afterJfif($base)
            . "TRAILER FakeCam motion video 12.58 -98.76";       // anything after the end-of-image marker
    }

    private function tempFile(string $bytes, string $name = ''): string
    {
        $path = sys_get_temp_dir() . '/' . ($name !== '' ? $name : 'php' . bin2hex(random_bytes(3)) . '.tmp');
        file_put_contents($path, $bytes);
        $this->temps[] = $path;

        return $path;
    }

    private static function png(bool $withMetadata, int $orientation = 1): string
    {
        $chunk = static fn (string $type, string $data): string => pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
        $ihdr  = $chunk('IHDR', pack('NNCCCCC', 1, 1, 8, 2, 0, 0, 0));
        $idat  = $chunk('IDAT', (string) gzcompress("\0\xFF\x00\x00"));
        $png   = "\x89PNG\r\n\x1A\n" . $ihdr . $chunk('gAMA', pack('N', 45455));
        if ($withMetadata) {
            $png .= $chunk('eXIf', self::exifTiff($orientation))
                . $chunk('tEXt', "Comment\0FakeCam 12.58 -98.76")
                . $chunk('iTXt', "XML:com.adobe.xmp\0\0\0\0\0FakeCam")
                . $chunk('tIME', "\x07\xEA\x0C\x11\x0A\x0B\x0C")
                . $chunk('zZZz', 'an unknown ancillary chunk FakeCam');
        }

        return $png . $idat . $chunk('IEND', '') . ($withMetadata ? 'TRAILER FakeCam' : '');
    }

    private static function webp(bool $withMetadata, int $orientation = 1): string
    {
        $base = base64_decode(self::BASE_WEBP_B64, true);
        self::assertIsString($base);
        $vp8l = substr($base, 12);                                // the picture chunk, header and padding included
        $flags = $withMetadata ? 0x08 | 0x04 : 0x00;
        $vp8x = 'VP8X' . pack('V', 10) . chr($flags) . "\0\0\0" . "\0\0\0" . "\0\0\0";   // 1x1 canvas
        $body = 'WEBP' . $vp8x . $vp8l;
        if ($withMetadata) {
            $exif = "Exif\0\0" . self::exifTiff($orientation);
            $xmp  = '<x:xmpmeta>FakeCam</x:xmpmeta>';
            $body .= 'EXIF' . pack('V', strlen($exif)) . $exif . (strlen($exif) & 1 ? "\0" : '')
                . 'XMP ' . pack('V', strlen($xmp)) . $xmp . (strlen($xmp) & 1 ? "\0" : '');
        }

        return 'RIFF' . pack('V', strlen($body)) . $body;
    }

    private static function gif(bool $withMetadata): string
    {
        $head   = "GIF89a\x01\x00\x01\x00\x80\x00\x00\xFF\xFF\xFF\x00\x00\x00";
        $loop   = "\x21\xFF\x0BNETSCAPE2.0\x03\x01\x00\x00\x00";
        $gce    = "\x21\xF9\x04\x00\x0A\x00\x00\x00";
        $image  = "\x2C\x00\x00\x00\x00\x01\x00\x01\x00\x00\x02\x02\x44\x01\x00";
        $extras = '';
        if ($withMetadata) {
            $extras = "\x21\xFE\x1CFakeCam comment 12.58 -98.76\x00"
                . "\x21\xFF\x0BXMP DataXMP\x08FakeCam!\x00"
                . "\x21\x01\x0C\x00\x00\x00\x00\x01\x00\x01\x00\x00\x00\x00\x00\x03abc\x00";
        }

        return $head . $loop . $extras . $gce . $image . "\x3B";
    }

    // ── JPEG ───────────────────────────────────────────────────────────

    public function testTheJpegFixtureCarriesTheMetadataThisRewriteMustRemove(): void
    {
        $jpeg = self::jpegWithMetadata(6);
        foreach (['Exif', 'xmpmeta', 'Photoshop', 'FakeCam comment', 'vendor note', 'TRAILER', "\xAA\xBB\xCC"] as $needle) {
            self::assertStringContainsString($needle, $jpeg, 'the fixture must carry ' . $needle);
        }
    }

    public function testEveryKindOfJpegMetadataIsRemovedAndNotAByteOfThePictureIs(): void
    {
        $clean = ImageNormaliser::clean(self::jpegWithMetadata(1));

        self::assertNotNull($clean);
        // Exact equality: the original picture with nothing but the metadata gone.
        self::assertSame(self::baseJpeg(), $clean['bytes']);
        self::assertSame('jpeg', $clean['kind']);
        self::assertSame(1, $clean['orientation']);
    }

    public function testTheOrientationIsReadFromTheExifBlock(): void
    {
        foreach ([1, 2, 3, 4, 5, 6, 7, 8] as $o) {
            $clean = ImageNormaliser::clean(self::jpegWithMetadata($o));
            self::assertNotNull($clean);
            self::assertSame($o, $clean['orientation'], "orientation $o");
        }
    }

    public function testTheColourProfileIsKept(): void
    {
        $clean = ImageNormaliser::clean(self::jpegWithMetadata(1, 'FAKE-PROFILE-BYTES'));

        self::assertNotNull($clean);
        self::assertStringContainsString("ICC_PROFILE\0", $clean['bytes']);
        self::assertStringContainsString('FAKE-PROFILE-BYTES', $clean['bytes']);
        self::assertStringNotContainsString('FakeCam', $clean['bytes']);
        self::assertCount(1, $clean['icc']);
    }

    public function testAFileWithNothingToRemoveIsLeftAsItIs(): void
    {
        $path = $this->tempFile(self::baseJpeg());

        self::assertTrue(ImageNormaliser::normalise($path));
        self::assertSame(self::baseJpeg(), file_get_contents($path));
    }

    public function testAnUploadTempFileWithNoExtensionIsRewrittenAtTheSamePath(): void
    {
        $path = $this->tempFile(self::jpegWithMetadata(1), 'php' . bin2hex(random_bytes(3)) . '.tmp');
        self::assertDoesNotMatchRegularExpression('/\.(jpe?g|png|webp|gif)$/i', $path);

        self::assertTrue(ImageNormaliser::normalise($path));
        self::assertSame(self::baseJpeg(), file_get_contents($path), 'the same file, rewritten');
        self::assertFileExists($path);
    }

    /** A scan's data may hold FF 00 (stuffing) and restart markers; neither ends the scan. */
    public function testStuffedBytesAndRestartMarkersInsideTheScanAreKept(): void
    {
        $base = self::baseJpeg();
        $sos  = strpos($base, "\xFF\xDA");
        self::assertNotFalse($sos);
        $len  = (ord($base[$sos + 2]) << 8) | ord($base[$sos + 3]);
        $dataAt = $sos + 2 + $len;
        $scan   = "\x12\xFF\x00\x34\xFF\xD0\x56\xFF\xFF\x00\x78";   // stuffing, RST0, a fill byte, then more data
        $jpeg   = substr($base, 0, $dataAt) . $scan . "\xFF\xD9";

        $clean = ImageNormaliser::clean(self::segmentInsert($jpeg));
        self::assertNotNull($clean);
        self::assertStringContainsString($scan, $clean['bytes']);
        self::assertStringEndsWith("\xFF\xD9", $clean['bytes']);
    }

    private static function segmentInsert(string $jpeg): string
    {
        return "\xFF\xD8" . self::segment(0xE1, "Exif\0\0" . self::exifTiff(1)) . substr($jpeg, 2);
    }

    /** @return array<string, array{string}> */
    public static function unreadableProvider(): array
    {
        $base = self::baseJpeg();

        return [
            'empty'                    => [''],
            'text'                     => ['not a picture at all'],
            'truncated in the scan'    => [substr($base, 0, (int) strrpos($base, "\xFF\xDA") + 8)],
            'no end-of-image marker'   => [substr($base, 0, -2)],
            'a segment longer than the file' => [substr($base, 0, 4) . "\xFF\xFF" . substr($base, 6, 30)],
            'a gif with a bad block'   => ["GIF89a\x01\x00\x01\x00\x80\x00\x00\xFF\xFF\xFF\x00\x00\x00\x99"],
            'a png with no IEND'       => [substr(self::png(false), 0, -12)],
        ];
    }

    #[DataProvider('unreadableProvider')]
    public function testAnUnreadableFileIsRefusedAndLeftAlone(string $bytes): void
    {
        $path = $this->tempFile($bytes);

        self::assertFalse(ImageNormaliser::normalise($path));
        self::assertSame($bytes, file_get_contents($path), 'a refused file is not rewritten');
        self::assertNull(ImageNormaliser::clean($bytes));
    }

    public function testAMissingFileIsRefused(): void
    {
        self::assertFalse(ImageNormaliser::normalise(sys_get_temp_dir() . '/definitely-not-here-' . bin2hex(random_bytes(4))));
    }

    /** The limits are read from the header, before anything is decoded. */
    public function testTooManyPixelsAreRefusedBeforeAnyDecode(): void
    {
        $base = self::baseJpeg();
        $sof  = strpos($base, "\xFF\xC0");
        self::assertNotFalse($sof);

        // SOF0 payload: precision(1) height(2) width(2)
        $with = static function (int $h, int $w) use ($base, $sof): string {
            return substr($base, 0, $sof + 5) . pack('nn', $h, $w) . substr($base, $sof + 9);
        };

        self::assertFalse(ImageNormaliser::normalise($this->tempFile($with(10_001, 10))), 'height over 10,000');
        self::assertFalse(ImageNormaliser::normalise($this->tempFile($with(10, 10_001))), 'width over 10,000');
        self::assertTrue(ImageNormaliser::normalise($this->tempFile($with(10, 10_000))), '10,000 on a side is allowed');
        self::assertFalse(ImageNormaliser::normalise($this->tempFile($with(5_000, 5_000))), '25,000,000 pixels is over 24,000,000');
        self::assertTrue(ImageNormaliser::normalise($this->tempFile($with(4_000, 6_000))), '24,000,000 pixels is allowed');
        self::assertSame(24_000_000, ImageNormaliser::MAX_PIXELS);
        self::assertSame(10_000, ImageNormaliser::MAX_SIDE);
    }

    // ── PNG ────────────────────────────────────────────────────────────

    public function testEveryKindOfPngMetadataIsRemovedAndThePictureChunksAreKept(): void
    {
        $clean = ImageNormaliser::clean(self::png(true));

        self::assertNotNull($clean);
        self::assertSame(self::png(false), $clean['bytes']);
        self::assertSame('png', $clean['kind']);
    }

    public function testAPngsOrientationIsReadFromItsExifChunk(): void
    {
        $clean = ImageNormaliser::clean(self::png(true, 8));

        self::assertNotNull($clean);
        self::assertSame(8, $clean['orientation']);
    }

    // ── WebP ───────────────────────────────────────────────────────────

    public function testEveryKindOfWebpMetadataIsRemovedAndTheSizeAndFlagsAreRewritten(): void
    {
        $clean = ImageNormaliser::clean(self::webp(true));

        self::assertNotNull($clean);
        self::assertSame(self::webp(false), $clean['bytes']);
        self::assertSame(strlen($clean['bytes']) - 8, (int) unpack('V', substr($clean['bytes'], 4, 4))[1], 'the RIFF size matches');
        self::assertSame(0, ord($clean['bytes'][20]) & 0x0C, 'the EXIF and XMP flags are cleared');
    }

    public function testAWebpsOrientationIsReadFromItsExifChunk(): void
    {
        $clean = ImageNormaliser::clean(self::webp(true, 3));

        self::assertNotNull($clean);
        self::assertSame(3, $clean['orientation']);
    }

    // ── GIF ────────────────────────────────────────────────────────────

    public function testAGifLosesItsCommentsAndOtherExtensionsAndKeepsItsAnimation(): void
    {
        $clean = ImageNormaliser::clean(self::gif(true));

        self::assertNotNull($clean);
        self::assertSame(self::gif(false), $clean['bytes']);
        self::assertStringContainsString('NETSCAPE2.0', $clean['bytes'], 'the loop count stays');
        self::assertStringNotContainsString('FakeCam', $clean['bytes']);
        self::assertStringNotContainsString('XMP Data', $clean['bytes']);
    }


    // ── GIF: every frame is held to the limits ─────────────────────────

    /**
     * A GIF of $screenW x $screenH whose frames are [left, top, width, height].
     * The picture data is a stub: the frame's own header is what the limits read.
     *
     * @param list<array{int, int, int, int}> $frames
     */
    private static function gifFrames(int $screenW, int $screenH, array $frames): string
    {
        $out = "GIF89a" . pack('vv', $screenW, $screenH) . "\x80\x00\x00\xFF\xFF\xFF\x00\x00\x00"
            . "\x21\xFF\x0BNETSCAPE2.0\x03\x01\x00\x00\x00";
        foreach ($frames as [$left, $top, $w, $h]) {
            $out .= "\x21\xF9\x04\x00\x0A\x00\x00\x00"
                . "\x2C" . pack('vvvv', $left, $top, $w, $h) . "\x00\x02\x02\x44\x01\x00";
        }

        return $out . "\x3B";
    }

    public function testAFrameLargerThanItsSmallScreenIsRefused(): void
    {
        // The screen says 10x10 (what getimagesize() reports); the frame says 9,000 x 9,000.
        self::assertNull(ImageNormaliser::clean(self::gifFrames(10, 10, [[0, 0, 9000, 9000]])));
    }

    /** @return array<string, array{int, int, list<array{int, int, int, int}>}> */
    public static function framesOverTheLimitsProvider(): array
    {
        return [
            'a frame longer than a side may be'     => [12000, 100, [[0, 0, 11000, 1]]],
            'a frame over the pixel limit'          => [9000, 9000, [[0, 0, 9000, 9000]]],
            'a frame hanging out to the right'      => [10, 10, [[5, 0, 10, 10]]],
            'a frame hanging out below'             => [10, 10, [[0, 5, 10, 10]]],
            'a later frame bigger than the screen'  => [100, 100, [[0, 0, 100, 100], [0, 0, 100, 100], [0, 0, 5000, 5000]]],
        ];
    }

    /** @param list<array{int, int, int, int}> $frames */
    #[DataProvider('framesOverTheLimitsProvider')]
    public function testAFrameOverTheLimitsIsRefused(int $screenW, int $screenH, array $frames): void
    {
        self::assertNull(ImageNormaliser::clean(self::gifFrames($screenW, $screenH, $frames)));
    }

    public function testManyFramesAreHeldToOneTotalBudget(): void
    {
        $each = ImageNormaliser::MAX_GIF_TOTAL_PIXELS / 25; // 4,000,000: a 2000x2000 frame
        self::assertSame(4_000_000, $each);
        $frame = [0, 0, 2000, 2000];

        // Exactly the budget passes (25 frames); one frame more is refused.
        self::assertNotNull(ImageNormaliser::clean(self::gifFrames(2000, 2000, array_fill(0, 25, $frame))));
        self::assertNull(ImageNormaliser::clean(self::gifFrames(2000, 2000, array_fill(0, 26, $frame))));
    }

    public function testTheFileRoutePathRefusesAnOverBudgetGifAndStoresNothingDifferent(): void
    {
        $bytes = self::gifFrames(10, 10, [[0, 0, 9000, 9000]]);
        $path  = $this->tempFile($bytes);

        self::assertFalse(ImageNormaliser::normalise($path));
        self::assertSame($bytes, file_get_contents($path), 'a refused file is left as it came');
    }

    /** @return array<string, array{int, int, int}> screen width, height, frames */
    public static function ordinaryAnimationsProvider(): array
    {
        return [
            'a reaction clip, 480x270, 200 frames' => [480, 270, 200],
            'a sticker, 512x512, 90 frames'        => [512, 512, 90],
            'a meme, 500x500, 60 frames'           => [500, 500, 60],
            'a small loop, 320x180, 300 frames'    => [320, 180, 300],
            'a long clip, 498x280, 400 frames'     => [498, 280, 400],
        ];
    }

    #[DataProvider('ordinaryAnimationsProvider')]
    public function testOrdinaryAnimationsFromAGifPickerStillPass(int $w, int $h, int $count): void
    {
        $bytes = self::gifFrames($w, $h, array_fill(0, $count, [0, 0, $w, $h]));
        $path  = $this->tempFile($bytes);

        self::assertTrue(ImageNormaliser::normalise($path));
        self::assertSame($bytes, file_get_contents($path), 'an already-clean animation is not changed by a byte');
    }

    #[RequiresPhpExtension('imagick')]
    public function testARealAnimatedGifSurvivesFrameForFrame(): void
    {
        $gif = new \Imagick();
        $gif->setFormat('gif');
        foreach ([[255, 0, 0], [0, 255, 0], [0, 0, 255], [255, 255, 0]] as $i => [$r, $g, $b]) {
            $frame = new \Imagick();
            $frame->newImage(240, 135, new \ImagickPixel(sprintf('rgb(%d,%d,%d)', $r, $g, $b)));
            $frame->setImageFormat('gif');
            $frame->setImageDelay(8);
            $gif->addImage($frame);
        }
        $gif->setImageIterations(0);
        $bytes = $gif->getImagesBlob();
        self::assertNotSame('', $bytes);
        $path = $this->tempFile($bytes);

        self::assertTrue(ImageNormaliser::normalise($path));

        $after = new \Imagick();
        $after->readImageBlob((string) file_get_contents($path));
        self::assertSame(4, $after->getNumberImages(), 'every frame is still there');
        $after = $after->coalesceImages();
        $after->setIteratorIndex(2);
        $px = $after->getImagePixelColor(10, 10)->getColor();
        self::assertSame([0, 0, 255], [$px['r'], $px['g'], $px['b']], 'and the third frame is still blue');
    }

    public function testATurnAsksWordPressForTheImageMemoryLimitFirstAndAnUprightPhotoDoesNot(): void
    {
        if (!extension_loaded('gd') && !extension_loaded('imagick')) {
            self::markTestSkipped('needs an image library to turn a photo');
        }
        $GLOBALS['__bcc_raised'] = [];
        if (!function_exists('wp_raise_memory_limit')) {
            eval('function wp_raise_memory_limit($context = "admin") { $GLOBALS["__bcc_raised"][] = $context; return false; }');
        }

        self::assertTrue(ImageNormaliser::normalise($this->tempFile(self::jpegWithMetadata(1))));
        self::assertSame([], $GLOBALS['__bcc_raised'], 'an upright photo is never decoded, so no memory is asked for');

        self::assertTrue(ImageNormaliser::normalise($this->tempFile(self::quadJpeg(6))));
        self::assertSame(['image'], $GLOBALS['__bcc_raised']);
    }

    // ── fixed sizes: an extension or marker keeps no more than its own bytes ──

    public function testAGifGraphicControlAndLoopBlockAreHeldToTheirFixedSizes(): void
    {
        $head = "GIF89a\x01\x00\x01\x00\x80\x00\x00\xFF\xFF\xFF\x00\x00\x00";
        $image = "\x2C\x00\x00\x00\x00\x01\x00\x01\x00\x00\x02\x02\x44\x01\x00";
        // GCE with 3 extra bytes and a loop block with an extra second sub-block and a long first one.
        $gce  = "\x21\xF9\x0A\x00\x0A\x00\x00" . "SECRET" . "\x00";
        $loop = "\x21\xFF\x0BNETSCAPE2.0\x07\x01\x00\x00" . "LEAK" . "\x04PAD!\x00";
        $in   = $head . $loop . $gce . $image . "\x3B";

        $clean = ImageNormaliser::clean($in);

        self::assertNotNull($clean);
        self::assertSame(self::gif(false), $clean['bytes']);
        self::assertStringNotContainsString('SECRET', $clean['bytes']);
        self::assertStringNotContainsString('LEAK', $clean['bytes']);
        self::assertStringNotContainsString('PAD!', $clean['bytes']);
    }

    public function testAnExtensionOfManyTinyBlocksIsWalkedWithoutBeingCollected(): void
    {
        $head  = "GIF89a\x01\x00\x01\x00\x80\x00\x00\xFF\xFF\xFF\x00\x00\x00";
        $image = "\x2C\x00\x00\x00\x00\x01\x00\x01\x00\x00\x02\x02\x44\x01\x00";
        // A comment of 300,000 one-byte sub-blocks.
        $comment = "\x21\xFE" . str_repeat("\x01A", 300_000) . "\x00";
        $in      = $head . $comment . $image . "\x3B";

        gc_collect_cycles();
        memory_reset_peak_usage();
        $base  = memory_get_peak_usage();
        $clean = ImageNormaliser::clean($in);
        $extra = memory_get_peak_usage() - $base;

        self::assertNotNull($clean);
        self::assertSame($head . $image . "\x3B", $clean['bytes']);
        self::assertLessThan(3 * 1024 * 1024, $extra, 'the sub-blocks are not held in a list');
    }

    public function testAGifBlockTooShortToBeEitherIsDropped(): void
    {
        $head  = "GIF89a\x01\x00\x01\x00\x80\x00\x00\xFF\xFF\xFF\x00\x00\x00";
        $image = "\x2C\x00\x00\x00\x00\x01\x00\x01\x00\x00\x02\x02\x44\x01\x00";
        $in    = $head . "\x21\xF9\x02\x00\x0A\x00" . "\x21\xFF\x0BNETSCAPE2.0\x00" . $image . "\x3B";

        $clean = ImageNormaliser::clean($in);

        self::assertNotNull($clean);
        self::assertSame($head . $image . "\x3B", $clean['bytes']);
    }

    public function testAJpegAdobeMarkerIsKeptAtItsFixedTwelveBytes(): void
    {
        $base  = self::baseJpeg();
        $adobe = 'Adobe' . "\x00\x64\x00\x00\x00\x00" . "\x01";
        $with  = "\xFF\xD8" . self::segment(0xEE, $adobe . 'TRAILING-LEAK') . substr($base, 2);

        $clean = ImageNormaliser::clean($with);

        self::assertNotNull($clean);
        self::assertStringContainsString("\xFF\xEE\x00\x0E" . $adobe, $clean['bytes'], 'the transform marker stays, at 12 bytes');
        self::assertStringNotContainsString('TRAILING-LEAK', $clean['bytes']);
    }

    public function testAnAdobeMarkerTooShortToCarryATransformIsDropped(): void
    {
        $base = self::baseJpeg();
        $with = "\xFF\xD8" . self::segment(0xEE, 'Adobe') . substr($base, 2);

        $clean = ImageNormaliser::clean($with);

        self::assertNotNull($clean);
        self::assertStringNotContainsString('Adobe', $clean['bytes']);
    }


    // ── every structure on the keep list is pinned: drop one and a test fails ──

    private static function pngChunk(string $type, string $data): string
    {
        return pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
    }

    /** A 1x1 palette PNG holding ONLY kept chunks, one of each kind the keep list names. */
    private static function pngOfKeptChunksOnly(): string
    {
        $c = static fn (string $t, string $d): string => self::pngChunk($t, $d);

        return "\x89PNG\r\n\x1A\n"
            . $c('IHDR', pack('NNCCCCC', 1, 1, 8, 3, 0, 0, 0))
            . $c('gAMA', pack('N', 45455))
            . $c('iCCP', "profile\0\0" . gzcompress('a colour profile'))
            . $c('pHYs', pack('NNC', 2835, 2835, 1))
            . $c('cICP', "\x09\x10\x00\x01")
            . $c('mDCV', str_repeat("\x01", 24))
            . $c('cLLI', pack('NN', 10000, 400))
            . $c('PLTE', "\xFF\x00\x00")
            . $c('tRNS', "\x00")
            . $c('IDAT', (string) gzcompress("\0\0"))
            . $c('IEND', '');
    }

    /** @return array<string, array{string}> */
    public static function keptPngChunks(): array
    {
        return array_combine(
            ['IHDR', 'gAMA', 'iCCP', 'pHYs', 'cICP', 'mDCV', 'cLLI', 'PLTE', 'tRNS', 'IDAT', 'IEND'],
            array_map(static fn (string $t): array => [$t], ['IHDR', 'gAMA', 'iCCP', 'pHYs', 'cICP', 'mDCV', 'cLLI', 'PLTE', 'tRNS', 'IDAT', 'IEND'])
        );
    }

    #[DataProvider('keptPngChunks')]
    public function testEveryKeptPngChunkSurvives(string $type): void
    {
        $in    = self::pngOfKeptChunksOnly();
        $clean = ImageNormaliser::clean($in);

        self::assertNotNull($clean);
        self::assertStringContainsString($type, $clean['bytes'], $type . ' is on the keep list');
        self::assertSame($in, $clean['bytes'], 'a PNG of kept chunks comes out byte for byte');
    }

    #[RequiresPhpExtension('gd')]
    public function testAPalettePngKeepsItsTransparency(): void
    {
        $c  = static fn (string $t, string $d): string => self::pngChunk($t, $d);
        $in = "\x89PNG\r\n\x1A\n" . $c('IHDR', pack('NNCCCCC', 1, 1, 8, 3, 0, 0, 0)) . $c('PLTE', "\xFF\x00\x00")
            . $c('tRNS', "\x00") . $c('IDAT', (string) gzcompress("\0\0")) . $c('IEND', '');

        $clean = ImageNormaliser::clean($in);
        self::assertNotNull($clean);

        $image = imagecreatefromstring($clean['bytes']);
        self::assertNotFalse($image);
        $pixel = imagecolorsforindex($image, imagecolorat($image, 0, 0));
        self::assertSame(127, $pixel['alpha'], 'the one palette entry is fully transparent (tRNS)');
    }

    public function testAJpegRestartIntervalSegmentIsKept(): void
    {
        $base = self::baseJpeg();
        $dri  = self::segment(0xDD, "\x00\x01");
        // After the quantisation tables, before the frame header: where an encoder writes it.
        $at   = (int) strpos($base, "\xFF\xC0");
        self::assertGreaterThan(0, $at);
        $with = substr($base, 0, $at) . $dri . substr($base, $at);

        $clean = ImageNormaliser::clean($with);

        self::assertNotNull($clean);
        self::assertStringContainsString($dri, $clean['bytes'], 'DRI declares the restart markers; without it the scan cannot be decoded');
        self::assertSame($with, $clean['bytes']);
    }

    /** A 2-frame animated WebP with a colour profile, an animation header and EXIF/XMP to drop. */
    private static function animatedWebp(): string
    {
        $base = base64_decode(self::BASE_WEBP_B64, true);
        self::assertIsString($base);
        $vp8l  = substr($base, 12);
        $chunk = static fn (string $t, string $d): string => $t . pack('V', strlen($d)) . $d . (strlen($d) & 1 ? "\0" : '');
        $frame = static fn (): string => $chunk('ANMF', "\0\0\0\0\0\0\0\0\0\0\0\0" . "\x64\0\0\x00" . $vp8l);
        $vp8x  = $chunk('VP8X', chr(0x20 | 0x08 | 0x04 | 0x02) . "\0\0\0" . "\0\0\0" . "\0\0\0");
        $body  = 'WEBP' . $vp8x . $chunk('ICCP', 'a colour profile') . $chunk('ANIM', "\xFF\xFF\xFF\xFF\0\0")
            . $frame() . $frame()
            . $chunk('EXIF', "Exif\0\0" . self::exifTiff(1)) . $chunk('XMP ', '<x:xmpmeta>FakeCam</x:xmpmeta>');

        return 'RIFF' . pack('V', strlen($body)) . $body;
    }

    public function testAnAnimatedWebpKeepsItsFramesAnimationHeaderAndProfile(): void
    {
        $clean = ImageNormaliser::clean(self::animatedWebp());

        self::assertNotNull($clean);
        self::assertTrue($clean['animated']);
        self::assertSame(2, substr_count($clean['bytes'], 'ANMF'), 'both frames');
        self::assertStringContainsString('ANIM', $clean['bytes']);
        self::assertStringContainsString('ICCP' . pack('V', 16) . 'a colour profile', $clean['bytes']);
        self::assertStringNotContainsString('FakeCam', $clean['bytes']);
        self::assertStringNotContainsString('EXIF', $clean['bytes']);
        // The extended header keeps the animation and profile flags and loses the EXIF and XMP ones.
        self::assertSame(0x20 | 0x02, ord($clean['bytes'][20]));
    }

    public function testAGifAnimExtsLoopBlockIsKept(): void
    {
        $head  = "GIF89a\x01\x00\x01\x00\x80\x00\x00\xFF\xFF\xFF\x00\x00\x00";
        $image = "\x2C\x00\x00\x00\x00\x01\x00\x01\x00\x00\x02\x02\x44\x01\x00";
        $loop  = "\x21\xFF\x0BANIMEXTS1.0\x03\x01\x02\x00\x00";

        $clean = ImageNormaliser::clean($head . $loop . $image . "\x3B");

        self::assertNotNull($clean);
        self::assertSame($head . $loop . $image . "\x3B", $clean['bytes'], 'the loop count stays, repeat count 2 included');
    }

    // ── what a turn needs, and the largest file ────────────────────────

    #[RequiresPhpExtension('gd')]
    public function testATurnThatTheFreeMemoryCannotHoldIsRefusedNotFatal(): void
    {
        $im = imagecreatetruecolor(2000, 1500);
        ob_start();
        imagejpeg($im, null, 70);
        $jpeg = (string) ob_get_clean();
        $with = "\xFF\xD8" . self::segment(0xE1, "Exif\0\0" . self::exifTiff(6)) . substr($jpeg, 2);
        $path = $this->tempFile($with);

        $before = (string) ini_get('memory_limit');
        try {
            // 3 MP * 8 bytes = 24 MB needed; leave only 8 MB free.
            ini_set('memory_limit', (string) (memory_get_usage() + 8 * 1024 * 1024));
            self::assertFalse(ImageNormaliser::normalise($path), 'refused cleanly');
            self::assertSame($with, file_get_contents($path), 'and the file is as it came');

            // The file's size and a fixed margin count too: 24 MB of pixels fit in 28 MB free, 24 MB + the margin do not.
            ini_set('memory_limit', (string) (memory_get_usage() + 28 * 1024 * 1024));
            self::assertFalse(ImageNormaliser::normalise($path), 'the margin is part of the need');

            // Control: with room, the same file turns.
            ini_set('memory_limit', (string) (memory_get_usage() + 400 * 1024 * 1024));
            self::assertTrue(ImageNormaliser::normalise($path));
            self::assertSame([1500, 2000], array_slice((array) getimagesize($path), 0, 2), 'turned upright');
        } finally {
            ini_set('memory_limit', $before);
        }
    }

    public function testAFileOverTheByteCeilingIsRefusedBeforeItIsRead(): void
    {
        $bytes = self::baseJpeg() . str_repeat("\0", ImageNormaliser::MAX_BYTES);
        $path  = $this->tempFile($bytes);

        self::assertFalse(ImageNormaliser::normalise($path));
        self::assertSame(strlen($bytes), filesize($path), 'left as it came');
    }

    // ── every route's allowed type goes through the same rewrite ───────

    /** @return array<string, array{callable(): string}> */
    public static function everyTypeProvider(): array
    {
        return [
            'jpeg' => [static fn (): string => self::jpegWithMetadata(1)],
            'png'  => [static fn (): string => self::png(true)],
            'webp' => [static fn (): string => self::webp(true)],
            'gif'  => [static fn (): string => self::gif(true)],
        ];
    }

    /** @param callable(): string $make */
    #[DataProvider('everyTypeProvider')]
    public function testNothingOfTheMadeUpMetadataSurvivesInAnyType(callable $make): void
    {
        $path = $this->tempFile($make());

        self::assertTrue(ImageNormaliser::normalise($path));
        $after = (string) file_get_contents($path);
        foreach (['FakeCam', 'Exif', 'xmpmeta', 'TRAILER', 'Photoshop'] as $needle) {
            self::assertStringNotContainsString($needle, $after, $needle);
        }
    }

    // ── turning a photo stored on its side (needs an image library) ────

    /** A 16x8 JPEG: white block top-left, black block bottom-right, with EXIF orientation $o. */
    private static function wideJpeg(int $orientation): string
    {
        $im = imagecreatetruecolor(16, 8);
        imagefilledrectangle($im, 0, 0, 15, 7, imagecolorallocate($im, 128, 128, 128));
        imagefilledrectangle($im, 0, 0, 3, 3, imagecolorallocate($im, 255, 255, 255));
        imagefilledrectangle($im, 12, 4, 15, 7, imagecolorallocate($im, 0, 0, 0));
        ob_start();
        imagejpeg($im, null, 100);
        $jpeg = (string) ob_get_clean();

        return "\xFF\xD8" . self::segment(0xE1, "Exif\0\0" . self::exifTiff($orientation)) . substr($jpeg, 2);
    }

    /** @return array{int, int, string, string} width, height, top-left, bottom-right of the picture ("W" white, "B" black, "." other) */
    private static function describe(string $bytes): array
    {
        $im = imagecreatefromstring($bytes);
        self::assertNotFalse($im);
        $w = imagesx($im);
        $h = imagesy($im);
        $at = static function (int $x, int $y) use ($im): string {
            $c = imagecolorat($im, $x, $y);
            $r = ($c >> 16) & 255;

            return $r > 200 ? 'W' : ($r < 60 ? 'B' : '.');
        };

        return [$w, $h, $at(1, 1), $at($w - 2, $h - 2)];
    }

    /** @return array<string, array{int, int, int}> orientation => width, height of the picture once upright */
    public static function turnProvider(): array
    {
        return [
            '1 upright'      => [1, 16, 8],
            '2 mirrored'     => [2, 16, 8],
            '3 half turn'    => [3, 16, 8],
            '4 flipped'      => [4, 16, 8],
            '5 transposed'   => [5, 8, 16],
            '6 turned right' => [6, 8, 16],
            '7 transverse'   => [7, 8, 16],
            '8 turned left'  => [8, 8, 16],
        ];
    }

    #[RequiresPhpExtension('gd')]
    #[DataProvider('turnProvider')]
    public function testAPhotoStoredOnItsSideIsTurnedUprightWithGd(int $orientation, int $w, int $h): void
    {
        $path = $this->tempFile(self::wideJpeg($orientation));

        self::assertTrue(ImageNormaliser::normalise($path));
        $after = (string) file_get_contents($path);
        [$gotW, $gotH] = self::describe($after);
        self::assertSame([$w, $h], [$gotW, $gotH], "orientation $orientation");
        self::assertStringNotContainsString('Exif', $after);
        self::assertStringNotContainsString('FakeCam', $after);
        $clean = ImageNormaliser::clean($after);
        self::assertNotNull($clean);
        self::assertSame(1, $clean['orientation'], 'the tag is gone, so the pixels carry the turn');
    }

    /** A 16x8 JPEG in four flat colours (top-left red, top-right green, bottom-left blue, bottom-right yellow), tagged $orientation. */
    private static function quadJpeg(int $orientation): string
    {
        $im = imagecreatetruecolor(16, 8);
        foreach ([[0, 0, 7, 3, [255, 0, 0]], [8, 0, 15, 3, [0, 255, 0]], [0, 4, 7, 7, [0, 0, 255]], [8, 4, 15, 7, [255, 255, 0]]] as [$x1, $y1, $x2, $y2, $rgb]) {
            $c = imagecolorallocate($im, $rgb[0], $rgb[1], $rgb[2]);
            self::assertNotFalse($c);
            imagefilledrectangle($im, $x1, $y1, $x2, $y2, $c);
        }
        ob_start();
        imagejpeg($im, null, 100);
        $jpeg = (string) ob_get_clean();

        return "\xFF\xD8" . self::segment(0xE1, "Exif\0\0" . self::exifTiff($orientation)) . substr($jpeg, 2);
    }

    /** The colour of the stored 16x8 picture at (x, y). @return array{int, int, int} */
    private static function quadColour(int $x, int $y): array
    {
        return [[[255, 0, 0], [0, 255, 0]], [[0, 0, 255], [255, 255, 0]]][$y >= 4 ? 1 : 0][$x >= 8 ? 1 : 0];
    }

    /**
     * Where the eye wants each pixel: the upright picture U(x, y) is the stored picture S read at the point the
     * EXIF orientation table gives. Checks the middle of each quarter of the upright picture.
     */
    private static function assertUpright(string $bytes, int $orientation): void
    {
        $im = imagecreatefromstring($bytes);
        self::assertNotFalse($im);
        $uw = imagesx($im);
        $uh = imagesy($im);
        $w  = 16;
        $h  = 8;
        self::assertSame($orientation >= 5 ? [8, 16] : [16, 8], [$uw, $uh], "orientation $orientation size");

        foreach ([[1, 1], [3, 1], [1, 3], [3, 3]] as [$qx, $qy]) {
            $x = intdiv($uw * $qx, 4);
            $y = intdiv($uh * $qy, 4);
            [$sx, $sy] = match ($orientation) {
                1       => [$x, $y],
                2       => [$w - 1 - $x, $y],
                3       => [$w - 1 - $x, $h - 1 - $y],
                4       => [$x, $h - 1 - $y],
                5       => [$y, $x],
                6       => [$y, $h - 1 - $x],
                7       => [$w - 1 - $y, $h - 1 - $x],
                default => [$w - 1 - $y, $x],
            };
            $want = self::quadColour($sx, $sy);
            $c    = imagecolorat($im, $x, $y);
            $got  = [($c >> 16) & 255, ($c >> 8) & 255, $c & 255];
            foreach ([0, 1, 2] as $i) {
                self::assertEqualsWithDelta($want[$i], $got[$i], 60, "orientation $orientation at ($x,$y) channel $i");
            }
        }
    }

    #[RequiresPhpExtension('gd')]
    #[DataProvider('turnProvider')]
    public function testEveryOrientationPutsEachPartOfThePictureWhereTheEyeExpectsItWithGd(int $orientation, int $w = 0, int $h = 0): void
    {
        $path = $this->tempFile(self::quadJpeg($orientation));

        self::assertTrue(ImageNormaliser::normalise($path));
        self::assertUpright((string) file_get_contents($path), $orientation);
    }

    #[RequiresPhpExtension('gd')]
    #[RequiresPhpExtension('imagick')]
    #[DataProvider('turnProvider')]
    public function testEveryOrientationPutsEachPartOfThePictureWhereTheEyeExpectsItWithImagick(int $orientation, int $w = 0, int $h = 0): void
    {
        $clean = ImageNormaliser::clean(self::quadJpeg($orientation));
        self::assertNotNull($clean);
        $m   = new \ReflectionMethod(ImageNormaliser::class, 'turnWithImagick');
        $out = $m->invoke(null, $clean['bytes'], 'jpeg', $orientation);
        self::assertIsString($out);
        self::assertUpright($out, $orientation);
    }

    public function testTheLimitsAndTheTurnQualityAreTheOnesTheDesignStates(): void
    {
        self::assertSame(24_000_000, ImageNormaliser::MAX_PIXELS);
        self::assertSame(10_000, ImageNormaliser::MAX_SIDE);
        self::assertSame(92, ImageNormaliser::ROTATED_JPEG_QUALITY);
    }

    #[RequiresPhpExtension('gd')]
    public function testATurnedPhotoIsReEncodedAtTheStatedQuality(): void
    {
        $path = $this->tempFile(self::quadJpeg(3));
        self::assertTrue(ImageNormaliser::normalise($path));

        // Same picture turned and encoded by GD directly at 92 and at 50: the stored file must match the 92 one.
        $src = imagecreatefromstring((string) ImageNormaliser::clean(self::quadJpeg(3))['bytes']);
        self::assertNotFalse($src);
        $turned = imagerotate($src, 180.0, 0);
        self::assertNotFalse($turned);
        ob_start();
        imagejpeg($turned, null, 92);
        $at92 = (string) ob_get_clean();
        $stored = ImageNormaliser::clean($at92);
        self::assertNotNull($stored);
        self::assertSame($stored['bytes'], (string) file_get_contents($path));
    }

    #[RequiresPhpExtension('gd')]
    public function testTheColourProfileOfATurnedPhotoIsPutBack(): void
    {
        $jpeg = self::wideJpeg(6);
        $jpeg = "\xFF\xD8" . self::segment(0xE2, "ICC_PROFILE\0\x01\x01FAKE-PROFILE-BYTES") . substr($jpeg, 2);
        $path = $this->tempFile($jpeg);

        self::assertTrue(ImageNormaliser::normalise($path));
        $after = (string) file_get_contents($path);
        self::assertStringContainsString('FAKE-PROFILE-BYTES', $after);
        // The re-encode starts with its JFIF header; the profile goes straight after it, ahead of the tables.
        self::assertSame("\xFF\xD8\xFF\xE0", substr($after, 0, 4));
        $jfifEnd = 4 + ((ord($after[4]) << 8) | ord($after[5]));
        self::assertSame("\xFF\xE2", substr($after, $jfifEnd, 2), 'the profile follows the JFIF header');
    }

    public function testAReturnedProfileGoesFirstWhenTheFileDoesNotStartWithJfif(): void
    {
        $base  = self::baseJpeg();                                    // starts with a JFIF header
        $adobe = self::segment(0xEE, 'Adobe' . "\x00\x64\x00\x00\x00\x00\x01");
        $in    = "\xFF\xD8" . $adobe . substr($base, 2);            // the Adobe marker first, JFIF second
        $icc   = self::segment(0xE2, "ICC_PROFILE\0\x01\x01PROFILE");

        $clean = ImageNormaliser::clean($in, [$icc]);

        self::assertNotNull($clean);
        self::assertStringStartsWith("\xFF\xD8" . $icc . $adobe, $clean['bytes']);
    }

    public function testATurnedPhotoIsRefusedWhenNoImageLibraryCanTurnIt(): void
    {
        if (extension_loaded('gd') || extension_loaded('imagick')) {
            self::markTestSkipped('This host can turn photos; the refusal is only reachable without a library.');
        }
        $path = $this->tempFile(self::jpegWithMetadata(6));

        self::assertFalse(ImageNormaliser::normalise($path));
    }

    // ── the upload temp file, for real ─────────────────────────────────

    /**
     * is_uploaded_file() is true only for a file PHP itself received over HTTP, so this posts a real multipart
     * upload to PHP's built-in web server. The handler rewrites the temp file in place, then asks whether it is
     * STILL an upload and moves it; both must hold, and the moved file must be the clean picture.
     */
    public function testAnUploadTempFileRewrittenInPlaceIsStillAnUpload(): void
    {
        $dir = sys_get_temp_dir() . '/bcc-normaliser-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $autoload = dirname(__DIR__) . '/vendor/autoload.php';
        $router   = $dir . '/router.php';
        file_put_contents($router, '<?php
define("ABSPATH", __DIR__ . "/");
require ' . var_export($autoload, true) . ';
$tmp = $_FILES["photo"]["tmp_name"] ?? "";
$before = is_uploaded_file($tmp);
$ok     = \BCC\Core\Media\ImageNormaliser::normalise($tmp);
$still  = is_uploaded_file($tmp);
$dest   = __DIR__ . "/moved.bin";
$moved  = $still && move_uploaded_file($tmp, $dest);
header("Content-Type: application/json");
echo json_encode(["before" => $before, "normalised" => $ok, "stillUpload" => $still, "moved" => $moved]);
');

        $port = null;
        $proc = null;
        $pipes = [];
        for ($try = 0; $try < 5 && $proc === null; $try++) {
            $candidate = random_int(20000, 60000);
            $p = @proc_open(
                [PHP_BINARY, '-S', '127.0.0.1:' . $candidate, '-t', $dir, $router],
                [0 => ['pipe', 'r'], 1 => ['file', $dir . '/out.log', 'w'], 2 => ['file', $dir . '/err.log', 'w']],
                $pipes
            );
            if (!is_resource($p)) {
                continue;
            }
            for ($i = 0; $i < 50; $i++) {
                $s = @fsockopen('127.0.0.1', $candidate, $errno, $errstr, 0.2);
                if ($s !== false) {
                    fclose($s);
                    $proc = $p;
                    $port = $candidate;
                    break;
                }
                usleep(100_000);
            }
            if ($proc === null) {
                proc_terminate($p);
                proc_close($p);
            }
        }
        if ($proc === null || $port === null) {
            $this->cleanDir($dir);
            self::markTestSkipped('PHP\'s built-in web server could not be started on this host.');
        }

        try {
            $boundary = 'b' . bin2hex(random_bytes(6));
            $body = "--$boundary\r\nContent-Disposition: form-data; name=\"photo\"; filename=\"holiday.jpg\"\r\nContent-Type: image/jpeg\r\n\r\n"
                . self::jpegWithMetadata(1) . "\r\n--$boundary--\r\n";
            $response = @file_get_contents('http://127.0.0.1:' . $port . '/', false, stream_context_create(['http' => [
                'method'  => 'POST',
                'header'  => "Content-Type: multipart/form-data; boundary=$boundary\r\n",
                'content' => $body,
                'timeout' => 20,
            ]]));
            self::assertIsString($response, 'the upload request must be answered');
            $answer = json_decode($response, true);
            self::assertIsArray($answer, $response);
            self::assertTrue($answer['before'], 'PHP received it as an upload');
            self::assertTrue($answer['normalised']);
            self::assertTrue($answer['stillUpload'], 'rewritten in place, it is still the registered upload');
            self::assertTrue($answer['moved'], 'and move_uploaded_file() still accepts it');
            self::assertSame(self::baseJpeg(), file_get_contents($dir . '/moved.bin'), 'the moved file is the clean picture');
        } finally {
            proc_terminate($proc);
            proc_close($proc);
            $this->cleanDir($dir);
        }
    }

    private function cleanDir(string $dir): void
    {
        foreach (glob($dir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($dir);
    }
}
