<?php
/**
 * ImageNormaliser — the one server-side step an uploaded photo passes through.
 *
 * An uploaded photo is turned the right way up and stored without embedded
 * metadata (EXIF, GPS, device and capture details, XMP, IPTC, comments, and
 * anything appended after the picture).
 *
 * ── HOW IT WORKS ───────────────────────────────────────────────────────
 * The strip is a LOSSLESS REWRITE OF THE FILE'S OWN SEGMENTS (JPEG segments,
 * PNG chunks, WebP RIFF chunks, GIF blocks). Nothing is decoded and nothing is
 * re-compressed, so an upright photo keeps every pixel exactly, needs no image
 * extension, and costs one pass over the bytes. What is kept is an ALLOWLIST:
 * the structure the picture needs (frames, tables, palette, transparency,
 * animation, colour profile). Anything not on it is dropped, so a new kind of
 * metadata is removed by default rather than kept by default.
 *
 * Only a photo that is stored TURNED (an orientation tag other than "upright")
 * needs its pixels touched. Dropping the tag alone would leave it on its side,
 * so those are decoded, turned, re-encoded once, and then pass through the same
 * rewrite. That needs GD or Imagick; with neither, the photo is refused.
 *
 * ── LIMITS (stated, not implied) ───────────────────────────────────────
 *  - Pixels are checked from the header BEFORE any decode: at most
 *    MAX_PIXELS (24,000,000) and MAX_SIDE (10,000) on a side, the same figures
 *    every upload route already enforces.
 *  - A GIF's frames are checked as the file is read: each frame within MAX_SIDE
 *    and MAX_PIXELS, placed inside the screen, and all frames together within
 *    MAX_GIF_TOTAL_PIXELS.
 *  - The only lossy step is the re-encode of a turned photo: JPEG quality
 *    ROTATED_JPEG_QUALITY (92), WebP the same; PNG is lossless.
 *  - The colour profile (ICC) is KEPT: it describes colours, not the person or
 *    the place, and dropping it shifts the colours of a wide-gamut phone photo.
 *    A profile is put back after a turn for a JPEG only. A PNG or WebP that has
 *    to be turned (it carries an orientation tag, which no camera writes into
 *    one) comes out without its profile.
 *  - A file over MAX_BYTES is refused before it is read. A turn that the free
 *    memory cannot hold (TURN_BYTES_PER_PIXEL a pixel) is refused before the
 *    decode, as the other limits are, rather than dying with a fatal error.
 *
 * ── FAIL CLOSED ────────────────────────────────────────────────────────
 * normalise() returns false when it cannot guarantee a clean, upright file: an
 * unreadable or truncated picture, a type it does not know, too many pixels, a
 * turned photo with no image library, a failed write. The caller refuses the
 * upload. It never leaves a half-cleaned file reported as clean.
 *
 * ── IN PLACE ───────────────────────────────────────────────────────────
 * The bytes are written back to the SAME path, so a PHP upload temp file (no
 * extension) stays the registered upload: is_uploaded_file() and
 * move_uploaded_file() still accept it.
 *
 * @package BCC\Core\Media
 */

namespace BCC\Core\Media;

if (!defined('ABSPATH')) {
    exit;
}

final class ImageNormaliser
{
    /** Pixel ceiling, checked from the header before any decode. */
    public const MAX_PIXELS = 24_000_000;

    /** Longest side allowed, in pixels. */
    public const MAX_SIDE = 10_000;

    /**
     * The most pixels an animated GIF may hold across ALL its frames. A GIF's
     * header gives only the screen; each frame carries its own size, so the sum
     * is what a later decode could be asked to hold. An ordinary animation from
     * a GIF picker (a few hundred frames of a few hundred pixels a side) is far
     * under it.
     */
    public const MAX_GIF_TOTAL_PIXELS = 100_000_000;

    /**
     * The largest file read into memory: twice the biggest upload any caller
     * allows (8 MiB), so a caller with a higher cap fails closed here instead
     * of loading a file its own limit never anticipated.
     */
    public const MAX_BYTES = 16_777_216;

    /**
     * Bytes of memory a turn needs per pixel. GD holds the decoded picture, the
     * turned copy and the encoder's output at once: about 8 bytes a pixel measured.
     */
    private const TURN_BYTES_PER_PIXEL = 8;

    /** On top of the pixels and the file's own size: the encoder, the strings it builds, and what the request already holds. */
    private const TURN_MARGIN = 8_388_608;

    /** JPEG and WebP quality of the one re-encode a turned photo gets. */
    public const ROTATED_JPEG_QUALITY = 92;

    /** The kinds this class understands. */
    private const KIND_JPEG = 'jpeg';
    private const KIND_PNG  = 'png';
    private const KIND_WEBP = 'webp';
    private const KIND_GIF  = 'gif';

    /**
     * Turn the file at $path upright and strip its metadata, in place.
     *
     * @return bool true = the file now holds no embedded metadata and is the
     *              right way up; false = refuse the upload.
     */
    public static function normalise(string $path): bool
    {
        if (!is_file($path) || !is_readable($path)) {
            return false;
        }

        $dimensions = @getimagesize($path);
        if (!is_array($dimensions)) {
            return false;
        }
        $width  = (int) $dimensions[0];
        $height = (int) $dimensions[1];
        if ($width < 1 || $height < 1
            || $width > self::MAX_SIDE
            || $height > self::MAX_SIDE
            || $width * $height > self::MAX_PIXELS
        ) {
            return false;
        }

        $size = @filesize($path);
        if (!is_int($size) || $size > self::MAX_BYTES) {
            return false;
        }

        $bytes = @file_get_contents($path);
        if (!is_string($bytes)) {
            return false;
        }

        $clean = self::clean($bytes);
        if ($clean === null) {
            return false;
        }

        // A turned photo: the pixels have to move, then the result is rewritten again.
        if ($clean['orientation'] !== 1) {
            $turned = self::turn($clean['bytes'], $clean['kind'], $clean['orientation'], $clean['animated'], $width * $height, strlen($bytes));
            if ($turned === null) {
                return false;
            }
            $clean = self::clean($turned, $clean['icc']);
            if ($clean === null || $clean['orientation'] !== 1) {
                return false;
            }
        }

        if ($clean['bytes'] === $bytes) {
            return true; // nothing to remove, nothing to write
        }

        return @file_put_contents($path, $clean['bytes']) === strlen($clean['bytes']);
    }

    /**
     * The lossless rewrite, on bytes.
     *
     * @param list<string>|null $injectIcc ICC segments to put back when the input lost its own (a re-encoded JPEG).
     * @param bool $keepOrientation JPEG only: a file stored on its side keeps a one-tag Orientation block, so a
     *                              stored file is cleaned without ever being turned (StoredImageCleaner). New
     *                              uploads never use it: they are turned upright and carry no tag.
     * @return array{bytes: string, kind: string, orientation: int, icc: list<string>, animated: bool}|null null = unreadable or unknown
     */
    public static function clean(string $bytes, ?array $injectIcc = null, bool $keepOrientation = false): ?array
    {
        $kind = self::kindOf($bytes);

        $result = match ($kind) {
            self::KIND_JPEG => self::cleanJpeg($bytes, $injectIcc, $keepOrientation),
            self::KIND_PNG  => self::cleanPng($bytes),
            self::KIND_WEBP => self::cleanWebp($bytes),
            self::KIND_GIF  => self::cleanGif($bytes),
            default         => null,
        };
        if ($result === null) {
            return null;
        }

        return [
            'bytes'       => $result['bytes'],
            'kind'        => $kind ?? '',
            'orientation' => $result['orientation'],
            'icc'         => $result['icc'],
            'animated'    => $result['animated'],
        ];
    }

    /** 'jpeg', 'png', 'webp' or 'gif' by the file's first bytes (never by its name); null for anything else. */
    public static function kindOf(string $b): ?string
    {
        if (strncmp($b, "\xFF\xD8\xFF", 3) === 0) {
            return self::KIND_JPEG;
        }
        if (strncmp($b, "\x89PNG\r\n\x1A\n", 8) === 0) {
            return self::KIND_PNG;
        }
        if (strlen($b) >= 12 && strncmp($b, 'RIFF', 4) === 0 && substr($b, 8, 4) === 'WEBP') {
            return self::KIND_WEBP;
        }
        if (strncmp($b, 'GIF87a', 6) === 0 || strncmp($b, 'GIF89a', 6) === 0) {
            return self::KIND_GIF;
        }

        return null;
    }

    // ── JPEG ───────────────────────────────────────────────────────────

    /**
     * Segments KEPT: the frame, the tables, the scan and its data, JFIF (without
     * its thumbnail), the colour profile, and Adobe's colour-transform marker.
     * Every other marker (EXIF/XMP/IPTC APP1/APP13, other APPn, comments, MPF)
     * is dropped, and so is everything after the end-of-image marker.
     *
     * @param list<string>|null $injectIcc
     * @return array{bytes: string, orientation: int, icc: list<string>, animated: bool}|null
     */
    private static function cleanJpeg(string $b, ?array $injectIcc, bool $keepOrientation): ?array
    {
        $n = strlen($b);
        if ($n < 4) {
            return null;
        }

        $kept        = '';   // the kept segments and scan data, in file order, as ONE string
        $jfifEnd     = 0;    // where a leading JFIF segment ends (the colour profile goes after it)
        $haveFirst   = false;
        $orientation = 1;
        $icc         = [];
        $sawScan     = false;
        $sawEnd      = false;
        $pos         = 2;

        while ($pos < $n) {
            if ($b[$pos] !== "\xFF") {
                return null;
            }
            while ($pos < $n && $b[$pos] === "\xFF") {
                $pos++; // fill bytes
            }
            if ($pos >= $n) {
                return null;
            }
            $marker = ord($b[$pos]);
            $pos++;

            if ($marker === 0xD9) {
                $sawEnd = true;
                break;
            }
            // Standalone markers and a stray SOI have no place between segments.
            if ($marker === 0x00 || $marker === 0x01 || $marker === 0xD8 || ($marker >= 0xD0 && $marker <= 0xD7)) {
                return null;
            }
            if ($pos + 2 > $n) {
                return null;
            }
            $len = (ord($b[$pos]) << 8) | ord($b[$pos + 1]);
            if ($len < 2 || $pos + $len > $n) {
                return null;
            }
            $payload = substr($b, $pos + 2, $len - 2);
            $pos    += $len;

            if ($marker === 0xE1 && strncmp($payload, "Exif\0\0", 6) === 0) {
                $o = self::tiffOrientation(substr($payload, 6));
                if ($o !== 1) {
                    $orientation = $o;
                }
            }

            $keep = null;
            if (($marker >= 0xC0 && $marker <= 0xCF) || $marker === 0xDA || $marker === 0xDB || $marker === 0xDC || $marker === 0xDD) {
                $keep = "\xFF" . chr($marker) . pack('n', $len) . $payload;
            } elseif ($marker === 0xE0 && strncmp($payload, "JFIF\0", 5) === 0 && strlen($payload) >= 12) {
                // JFIF header only: the embedded thumbnail (the last bytes) is dropped.
                $head = substr($payload, 0, 12) . "\0\0";
                $keep = "\xFF\xE0" . pack('n', strlen($head) + 2) . $head;
            } elseif ($marker === 0xE2 && strncmp($payload, "ICC_PROFILE\0", 12) === 0 && strlen($payload) > 14) {
                $keep  = "\xFF\xE2" . pack('n', $len) . $payload;
                $icc[] = $keep;
            } elseif ($marker === 0xEE && strncmp($payload, 'Adobe', 5) === 0 && strlen($payload) >= 12) {
                // Adobe's colour-transform marker at its fixed 12 bytes; anything after them is dropped.
                $keep = "\xFF\xEE" . pack('n', 14) . substr($payload, 0, 12);
            }

            if ($marker === 0xDA) {
                // The scan header is kept, then its entropy-coded data up to the next real marker.
                $start = $pos;
                while ($pos + 1 < $n) {
                    if ($b[$pos] === "\xFF") {
                        $next = ord($b[$pos + 1]);
                        if ($next === 0xFF) {
                            $pos++;
                            continue;
                        }
                        if ($next !== 0x00 && !($next >= 0xD0 && $next <= 0xD7)) {
                            break;
                        }
                    }
                    $pos++;
                }
                if ($pos + 1 >= $n) {
                    return null; // the data ran off the end: truncated
                }
                $kept     .= (string) $keep . substr($b, $start, $pos - $start);
                $haveFirst = true;
                $sawScan   = true;
                continue;
            }

            if ($keep !== null) {
                if (!$haveFirst && strncmp($keep, "\xFF\xE0", 2) === 0) {
                    $jfifEnd = strlen($keep);
                }
                $haveFirst = true;
                $kept     .= $keep;
            }
        }

        if (!$sawScan || !$sawEnd) {
            return null;
        }

        // Straight after the JFIF header: a stored file's one-tag Orientation block, then (for a
        // re-encoded photo that lost it) the original's colour profile.
        $extra = $keepOrientation && $orientation !== 1 ? self::orientationSegment($orientation) : '';
        if ($icc === [] && $injectIcc !== null && $injectIcc !== []) {
            $extra .= implode('', $injectIcc);
            $icc    = $injectIcc;
        }
        if ($extra !== '') {
            $kept = substr($kept, 0, $jfifEnd) . $extra . substr($kept, $jfifEnd);
        }

        return [
            'bytes'       => "\xFF\xD8" . $kept . "\xFF\xD9",
            'orientation' => $orientation,
            'icc'         => $icc,
            'animated'    => false,
        ];
    }

    /** An APP1 segment holding exactly one EXIF tag: Orientation (little-endian TIFF, one entry, no next directory). */
    private static function orientationSegment(int $orientation): string
    {
        $tiff = 'II*' . "\0" . pack('V', 8)
            . pack('v', 1) . pack('vvV', 0x0112, 3, 1) . pack('v', $orientation) . "\0\0"
            . pack('V', 0);
        $payload = "Exif\0\0" . $tiff;

        return "\xFF\xE1" . pack('n', strlen($payload) + 2) . $payload;
    }

    /** The orientation tag (0x0112) of a TIFF block, 1 when absent or unreadable. */
    private static function tiffOrientation(string $t): int
    {
        $n = strlen($t);
        if ($n < 8) {
            return 1;
        }
        $little = substr($t, 0, 2) === 'II';
        if (!$little && substr($t, 0, 2) !== 'MM') {
            return 1;
        }
        $u16 = static fn (int $o): int => $o + 2 <= $n ? self::uint($little ? 'v' : 'n', substr($t, $o, 2)) : -1;
        $u32 = static fn (int $o): int => $o + 4 <= $n ? self::uint($little ? 'V' : 'N', substr($t, $o, 4)) : -1;

        if ($u16(2) !== 42) {
            return 1;
        }
        $ifd = $u32(4);
        if ($ifd < 8 || $ifd >= $n) {
            return 1;
        }
        $count = $u16($ifd);
        if ($count < 1 || $count > 512) {
            return 1;
        }
        for ($i = 0; $i < $count; $i++) {
            $e = $ifd + 2 + $i * 12;
            if ($e + 12 > $n) {
                return 1;
            }
            if ($u16($e) === 0x0112) {
                $value = $u16($e + 8);

                return $value >= 1 && $value <= 8 ? $value : 1;
            }
        }

        return 1;
    }

    // ── PNG ────────────────────────────────────────────────────────────

    /**
     * Chunks KEPT: header, palette, transparency, pixel data, end, colour
     * (gamma, chromaticity, sRGB, ICC, significant bits, background, density)
     * and animation (APNG). The eXIf, text (tEXt, zTXt, iTXt = XMP), time and
     * every unknown chunk are dropped.
     *
     * @return array{bytes: string, orientation: int, icc: list<string>, animated: bool}|null
     */
    private static function cleanPng(string $b): ?array
    {
        static $keepTypes = ['IHDR', 'PLTE', 'tRNS', 'IDAT', 'IEND', 'gAMA', 'cHRM', 'sRGB', 'iCCP', 'sBIT', 'bKGD', 'pHYs', 'cICP', 'mDCV', 'cLLI', 'acTL', 'fcTL', 'fdAT'];

        $n           = strlen($b);
        $pos         = 8;
        $out         = substr($b, 0, 8);
        $orientation = 1;
        $first       = true;
        $sawEnd      = false;
        $animated    = false;

        while ($pos + 12 <= $n) {
            $len  = self::uint('N', substr($b, $pos, 4));
            $type = substr($b, $pos + 4, 4);
            if ($len < 0 || $pos + 12 + $len > $n) {
                return null;
            }
            if ($first && $type !== 'IHDR') {
                return null;
            }
            $first = false;

            if ($type === 'eXIf') {
                $o = self::tiffOrientation(substr($b, $pos + 8, $len));
                if ($o !== 1) {
                    $orientation = $o;
                }
            }
            if ($type === 'acTL') {
                $animated = true;
            }
            if (in_array($type, $keepTypes, true)) {
                $out .= substr($b, $pos, 12 + $len);
            }
            $pos += 12 + $len;
            if ($type === 'IEND') {
                $sawEnd = true;
                break; // anything after IEND is dropped
            }
        }

        return $sawEnd ? ['bytes' => $out, 'orientation' => $orientation, 'icc' => [], 'animated' => $animated] : null;
    }

    // ── WebP ───────────────────────────────────────────────────────────

    /**
     * Chunks KEPT: the picture (VP8, VP8L), the extended header (with its EXIF
     * and XMP flags cleared), alpha, animation and the colour profile. EXIF,
     * XMP and unknown chunks are dropped; the RIFF size is rewritten.
     *
     * @return array{bytes: string, orientation: int, icc: list<string>, animated: bool}|null
     */
    private static function cleanWebp(string $b): ?array
    {
        static $keepTypes = ['VP8 ', 'VP8L', 'VP8X', 'ALPH', 'ANIM', 'ANMF', 'ICCP'];

        $n = strlen($b);
        $riffSize = self::uint('V', substr($b, 4, 4));
        if ($riffSize + 8 > $n || $riffSize < 4) {
            return null;
        }
        $end         = $riffSize + 8;
        $pos         = 12;
        $body        = '';
        $orientation = 1;
        $sawPicture  = false;
        $animated    = false;

        while ($pos + 8 <= $end) {
            $type = substr($b, $pos, 4);
            $len  = self::uint('V', substr($b, $pos + 4, 4));
            $pad  = $len & 1;
            if ($pos + 8 + $len > $end) {
                return null;
            }
            $payload = substr($b, $pos + 8, $len);

            if ($type === 'EXIF') {
                $tiff = strncmp($payload, "Exif\0\0", 6) === 0 ? substr($payload, 6) : $payload;
                $o    = self::tiffOrientation($tiff);
                if ($o !== 1) {
                    $orientation = $o;
                }
            }
            if (in_array($type, $keepTypes, true)) {
                if ($type === 'VP8X' && $len >= 10) {
                    $animated   = (ord($payload[0]) & 0x02) !== 0;
                    $payload[0] = chr(ord($payload[0]) & ~0x0C & 0xFF); // no EXIF (0x08), no XMP (0x04)
                }
                if ($type === 'VP8 ' || $type === 'VP8L' || $type === 'ANMF') {
                    $sawPicture = true;
                }
                $body .= $type . pack('V', $len) . $payload . ($pad === 1 ? "\0" : '');
            }
            $pos += 8 + $len + $pad;
        }

        if (!$sawPicture) {
            return null;
        }

        return [
            'bytes'       => 'RIFF' . pack('V', strlen($body) + 4) . 'WEBP' . $body,
            'orientation' => $orientation,
            'icc'         => [],
            'animated'    => $animated,
        ];
    }

    // ── GIF ────────────────────────────────────────────────────────────

    /**
     * Blocks KEPT: the screen and colour tables, every image, the graphic
     * control (timing, transparency) and the two application extensions that
     * carry the loop count (NETSCAPE2.0, ANIMEXTS1.0). Comments, plain text and
     * every other application extension (XMP among them) are dropped. A GIF
     * has no orientation, and an animation keeps every frame.
     *
     * @return array{bytes: string, orientation: int, icc: list<string>, animated: bool}|null
     */
    private static function cleanGif(string $b): ?array
    {
        $n = strlen($b);
        if ($n < 13) {
            return null;
        }
        $screenW = self::uint('v', substr($b, 6, 2));
        $screenH = self::uint('v', substr($b, 8, 2));
        $budget  = 0;
        $flags   = ord($b[10]);
        $pos     = 13;
        if (($flags & 0x80) !== 0) {
            $pos += 3 * (1 << (($flags & 0x07) + 1));
        }
        if ($pos > $n) {
            return null;
        }
        $out     = substr($b, 0, $pos);
        $sawEnd  = false;
        $sawImage = false;

        while ($pos < $n) {
            $intro = ord($b[$pos]);

            if ($intro === 0x3B) { // trailer
                $out .= "\x3B";
                $sawEnd = true;
                break;
            }

            if ($intro === 0x21) { // extension
                if ($pos + 2 > $n) {
                    return null;
                }
                $label  = ord($b[$pos + 1]);
                $pos   += 2;
                $blocks = [];
                while (true) { // sub-blocks up to a zero-length terminator
                    if ($pos >= $n) {
                        return null;
                    }
                    $size = ord($b[$pos]);
                    if ($pos + 1 + $size > $n) {
                        return null;
                    }
                    if ($size === 0) {
                        $pos++;
                        break;
                    }
                    if (count($blocks) < 2) {
                        $blocks[] = substr($b, $pos + 1, $size); // only the first two are ever read
                    }
                    $pos += 1 + $size;
                }
                $out .= self::gifExtension($label, $blocks);
                continue;
            }

            if ($intro === 0x2C) { // image descriptor
                if ($pos + 10 > $n) {
                    return null;
                }
                $left   = self::uint('v', substr($b, $pos + 1, 2));
                $top    = self::uint('v', substr($b, $pos + 3, 2));
                $fw     = self::uint('v', substr($b, $pos + 5, 2));
                $fh     = self::uint('v', substr($b, $pos + 7, 2));
                $budget += $fw * $fh;
                if (
                    $fw > self::MAX_SIDE
                    || $fh > self::MAX_SIDE
                    || $fw * $fh > self::MAX_PIXELS
                    || $left + $fw > $screenW
                    || $top + $fh > $screenH
                    || $budget > self::MAX_GIF_TOTAL_PIXELS
                ) {
                    return null; // a frame the screen does not account for, or more than the limits allow
                }
                $local = ord($b[$pos + 9]);
                $start = $pos;
                $pos  += 10;
                if (($local & 0x80) !== 0) {
                    $pos += 3 * (1 << (($local & 0x07) + 1));
                }
                $pos++; // LZW minimum code size
                while (true) {
                    if ($pos >= $n) {
                        return null;
                    }
                    $size = ord($b[$pos]);
                    $pos += 1 + $size;
                    if ($pos > $n) {
                        return null;
                    }
                    if ($size === 0) {
                        break;
                    }
                }
                $out .= substr($b, $start, $pos - $start);
                $sawImage = true;
                continue;
            }

            return null; // an unknown block: not a GIF this class can vouch for
        }

        return $sawEnd && $sawImage ? ['bytes' => $out, 'orientation' => 1, 'icc' => [], 'animated' => true] : null;
    }

    /**
     * The one extension block a GIF keeps, rebuilt at its fixed size: the
     * graphic control (4 bytes: flags, delay, transparent index) and the loop
     * count (the application id and the 3-byte "1, count" block). Bytes past
     * those sizes are dropped, and a block that is too short to be either is
     * dropped whole. Every other extension (comment, plain text, XMP, any other
     * application) yields ''.
     *
     * @param list<string> $blocks the extension's data sub-blocks, terminator excluded
     */
    private static function gifExtension(int $label, array $blocks): string
    {
        $first = $blocks[0] ?? '';

        if ($label === 0xF9 && strlen($first) >= 4) {
            return "\x21\xF9\x04" . substr($first, 0, 4) . "\0";
        }

        if (
            $label === 0xFF
            && ($first === 'NETSCAPE2.0' || $first === 'ANIMEXTS1.0')
            && isset($blocks[1])
            && strlen($blocks[1]) >= 3
            && $blocks[1][0] === "\x01"
        ) {
            return "\x21\xFF\x0B" . $first . "\x03" . substr($blocks[1], 0, 3) . "\0";
        }

        return '';
    }

    // ── Turning a photo stored on its side ─────────────────────────────

    /**
     * Decode, turn upright, re-encode once.
     *
     */
    private static function turn(string $bytes, string $kind, int $orientation, bool $animated, int $pixels, int $fileSize): ?string
    {
        // An animation would flatten to one frame, and a GIF has no orientation to turn by.
        if ($animated || $kind === self::KIND_GIF) {
            return null;
        }

        // A decode of a large photo holds the picture and its turned copy; ask for
        // the room WordPress itself asks for before editing an image.
        if (function_exists('wp_raise_memory_limit')) {
            wp_raise_memory_limit('image');
        }
        if (!self::memoryFits($pixels * self::TURN_BYTES_PER_PIXEL + $fileSize + self::TURN_MARGIN)) {
            return null;
        }

        if (function_exists('imagecreatefromstring') && function_exists('imagerotate')) {
            return self::turnWithGd($bytes, $kind, $orientation);
        }
        if (class_exists('\Imagick')) {
            return self::turnWithImagick($bytes, $kind, $orientation);
        }

        return null;
    }

    /**
     * Whether $needed more bytes fit under the memory limit as it stands now.
     * An unlimited or unreadable limit counts as fitting.
     */
    public static function memoryFits(int $needed): bool
    {
        $raw = ini_get('memory_limit');
        if ($raw === false || $raw === '' || $raw === '-1') {
            return true;
        }
        $limit = function_exists('wp_convert_hr_to_bytes') ? (int) wp_convert_hr_to_bytes($raw) : self::bytesOf($raw);
        if ($limit <= 0) {
            return true;
        }

        return $needed <= $limit - memory_get_usage();
    }

    /** "128M" -> bytes, for a host where WordPress's own converter is not loaded. */
    private static function bytesOf(string $shorthand): int
    {
        $value = (int) $shorthand;
        $unit  = strtolower(substr(trim($shorthand), -1));

        return match ($unit) {
            'g'     => $value * 1024 * 1024 * 1024,
            'm'     => $value * 1024 * 1024,
            'k'     => $value * 1024,
            default => $value,
        };
    }

    private static function turnWithGd(string $bytes, string $kind, int $orientation): ?string
    {
        $image = @imagecreatefromstring($bytes);
        if ($image === false) {
            return null;
        }

        // EXIF orientation -> the operation that makes it upright.
        // 2 mirror, 3 half-turn, 4 flip, 5 transpose, 6 quarter-turn clockwise,
        // 7 transverse, 8 quarter-turn anticlockwise.
        $turn = match ($orientation) {
            3       => 180.0,
            5, 6    => -90.0,
            7, 8    => 90.0,
            default => 0.0,
        };
        if ($turn !== 0.0) {
            $rotated = imagerotate($image, $turn, 0);
            if ($rotated === false) {
                return null;
            }
            $image = $rotated;
        }
        if (in_array($orientation, [2, 5, 7], true) && !imageflip($image, IMG_FLIP_HORIZONTAL)) {
            return null;
        }
        if ($orientation === 4 && !imageflip($image, IMG_FLIP_VERTICAL)) {
            return null;
        }

        ob_start();
        $ok = match ($kind) {
            self::KIND_JPEG => imagejpeg($image, null, self::ROTATED_JPEG_QUALITY),
            self::KIND_WEBP => function_exists('imagewebp') && imagewebp($image, null, self::ROTATED_JPEG_QUALITY),
            self::KIND_PNG  => self::pngWithAlpha($image),
            default         => false,
        };
        $out = (string) ob_get_clean();

        return $ok && $out !== '' ? $out : null;
    }

    private static function pngWithAlpha(\GdImage $image): bool
    {
        imagealphablending($image, false);
        imagesavealpha($image, true);

        return imagepng($image);
    }

    private static function turnWithImagick(string $bytes, string $kind, int $orientation): ?string
    {
        try {
            $im = new \Imagick();
            $im->readImageBlob($bytes);

            switch ($orientation) {
                case 2:
                    $im->flopImage();
                    break;
                case 3:
                    $im->rotateImage(new \ImagickPixel('none'), 180);
                    break;
                case 4:
                    $im->flipImage();
                    break;
                case 5:
                    $im->rotateImage(new \ImagickPixel('none'), 90);
                    $im->flopImage();
                    break;
                case 6:
                    $im->rotateImage(new \ImagickPixel('none'), 90);
                    break;
                case 7:
                    $im->rotateImage(new \ImagickPixel('none'), 270);
                    $im->flopImage();
                    break;
                case 8:
                    $im->rotateImage(new \ImagickPixel('none'), 270);
                    break;
                default:
                    break;
            }

            $im->stripImage();
            $im->setImageOrientation(\Imagick::ORIENTATION_TOPLEFT);
            if ($kind === self::KIND_JPEG || $kind === self::KIND_WEBP) {
                $im->setImageCompressionQuality(self::ROTATED_JPEG_QUALITY);
            }
            $blob = $im->getImageBlob();
            $im->clear();

            return $blob !== '' ? $blob : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /** Unsigned integer from a fixed-width binary field; 0 when the field is short. */
    private static function uint(string $format, string $bytes): int
    {
        $v = unpack($format, $bytes);

        return is_array($v) ? (int) ($v[1] ?? 0) : 0;
    }
}
