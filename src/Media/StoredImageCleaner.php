<?php
/**
 * StoredImageCleaner — the one-time clean-up of pictures stored BEFORE uploads
 * were cleaned (ImageNormaliser).
 *
 * Old files keep whatever the uploader's camera wrote. This removes it in
 * place, and changes nothing a person can see:
 *
 *  - It NEVER turns or re-encodes. The rewrite is ImageNormaliser::clean()'s
 *    lossless one. A JPEG stored on its side keeps a one-tag Orientation block
 *    (so it displays exactly as before); a PNG or WebP carrying a non-upright
 *    tag is left as it is, because dropping the tag could turn it.
 *  - Per file: clean into a temp file with a recognisable name (".bcc-clean-*.tmp")
 *    in the SAME folder, decode OLD and NEW and compare the pixels, and only
 *    then rename the temp over the original (same mode, same modification
 *    time). If the pixels are not proven equal the original is kept.
 *  - Idempotent: a clean file is byte-identical after a pass, so a second run
 *    changes nothing (including a file that holds only the small Orientation
 *    block).
 *  - Two things disappear besides the metadata: the second picture some phones
 *    append for HDR, and a motion photo's video behind the picture. The first
 *    picture is unchanged.
 *  - It reads, and reports, by COUNT only: per directory pattern (numeric and
 *    hash path parts shown as "#") and kind. A file name or a member id is never
 *    returned.
 *
 * What it looks at: every directory under wp-content that holds pictures,
 * except plugin, theme and cache trees. Files are told apart by content, not
 * by name (the name only decides which files are looked at). Only MEMBER-MADE
 * files are cleaned (the PeepSo tree, and `cover-*` files under uploads); every
 * other picture is counted and never touched.
 *
 * Symbolic links are never followed.
 *
 * @package BCC\Core\Media
 */

namespace BCC\Core\Media;

if (!defined('ABSPATH')) {
    exit;
}

final class StoredImageCleaner
{
    public const CLEAN         = 'clean';          // nothing to remove
    public const WOULD_CHANGE  = 'would_change';   // dry run: has something to remove
    public const CHANGED       = 'changed';
    public const KEPT_ORIGINAL = 'kept_original';  // the pixels were not proven equal, or the output was not stable
    public const LEFT_ORIENTED = 'left_oriented';  // a PNG/WebP with a non-upright tag: not touched
    public const UNREADABLE    = 'unreadable';     // an image the rewrite cannot vouch for
    public const NOT_AN_IMAGE  = 'not_an_image';   // an image name with other content
    public const TOO_LARGE     = 'too_large';
    public const WRITE_FAILED  = 'write_failed';
    public const NOT_IN_SCOPE  = 'not_in_scope';   // a picture that is not member-made: counted only

    public const TEMP_PREFIX = '.bcc-clean-';

    /** @var list<string> */
    private const EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp'];

    /** Directory names that are never looked in, at any depth. */
    private const SKIPPED_DIRS = [
        'plugins', 'themes', 'mu-plugins', 'cache', 'upgrade', 'upgrade-temp-backup', 'languages',
        'litespeed', 'wflogs', 'ai1wm-backups', 'wp-staging', 'bcc-logs', 'node_modules', '.git',
    ];

    /** Where a member-made picture can be: the PeepSo tree, and a blog cover under uploads. */
    public static function isMemberMade(string $relativePath): bool
    {
        $relativePath = str_replace('\\', '/', $relativePath);
        if (str_starts_with($relativePath, 'peepso/')) {
            return true;
        }

        return str_starts_with($relativePath, 'uploads/') && str_starts_with(basename($relativePath), 'cover-');
    }

    /** "peepso/users/1234/photos" -> "peepso/users/#/photos": no id, no hash in a report. */
    public static function directoryPattern(string $relativePath): string
    {
        $parts = explode('/', trim(str_replace('\\', '/', dirname($relativePath)), '/'));
        foreach ($parts as $i => $part) {
            if (preg_match('/^\d+$/', $part) === 1 || preg_match('/^[0-9a-f]{12,}$/i', $part) === 1) {
                $parts[$i] = '#';
            }
        }

        return implode('/', $parts);
    }

    /** True when old and new pixels can be compared on this host (GD or Imagick). */
    public static function canComparePixels(): bool
    {
        return (function_exists('imagecreatefromstring') && function_exists('imagepng')) || class_exists('\Imagick');
    }

    /**
     * Every candidate picture under $contentDir, by name, outside the skipped trees.
     *
     * @return \Generator<int, array{path: string, relative: string}>
     */
    public static function files(string $contentDir): \Generator
    {
        $contentDir = rtrim(str_replace('\\', '/', $contentDir), '/');
        if (!is_dir($contentDir)) {
            return;
        }
        $directory = new \RecursiveDirectoryIterator($contentDir, \FilesystemIterator::SKIP_DOTS);
        $filter    = new \RecursiveCallbackFilterIterator(
            $directory,
            static function (\SplFileInfo $entry): bool {
                if ($entry->isLink()) {
                    return false; // never follow a link
                }
                if ($entry->isDir()) {
                    return !in_array(strtolower($entry->getFilename()), self::SKIPPED_DIRS, true);
                }

                return in_array(strtolower($entry->getExtension()), self::EXTENSIONS, true)
                    && !str_starts_with($entry->getFilename(), self::TEMP_PREFIX);
            }
        );
        foreach (new \RecursiveIteratorIterator($filter) as $entry) {
            if (!$entry instanceof \SplFileInfo) {
                continue;
            }
            $path = str_replace('\\', '/', $entry->getPathname());
            yield ['path' => $path, 'relative' => ltrim(substr($path, strlen($contentDir)), '/')];
        }
    }

    /**
     * Clean one file in place (or, with $apply false, say what would happen).
     *
     * @param (callable(string, string): ?bool)|null $compare how old and new pixels are compared (a seam for
     *                                                       tests; the default is pixelsEqual())
     * @return array{outcome: string, kind: string, bytes: int}
     */
    public static function process(string $path, bool $apply, ?callable $compare = null): array
    {
        $size = @filesize($path);
        if (!is_int($size)) {
            return ['outcome' => self::UNREADABLE, 'kind' => 'unknown', 'bytes' => 0];
        }
        if ($size > ImageNormaliser::MAX_BYTES) {
            return ['outcome' => self::TOO_LARGE, 'kind' => 'unknown', 'bytes' => $size];
        }
        $bytes = @file_get_contents($path);
        if (!is_string($bytes)) {
            return ['outcome' => self::UNREADABLE, 'kind' => 'unknown', 'bytes' => $size];
        }

        $kind = ImageNormaliser::kindOf($bytes);
        if ($kind === null) {
            return ['outcome' => self::NOT_AN_IMAGE, 'kind' => 'unknown', 'bytes' => $size];
        }
        $result = static fn (string $outcome): array => ['outcome' => $outcome, 'kind' => $kind, 'bytes' => $size];

        $clean = ImageNormaliser::clean($bytes, null, true);
        if ($clean === null) {
            return $result(self::UNREADABLE);
        }
        if ($kind !== 'jpeg' && $clean['orientation'] !== 1) {
            return $result(self::LEFT_ORIENTED); // dropping the tag could turn it: not touched
        }
        if ($clean['bytes'] === $bytes) {
            return $result(self::CLEAN);
        }
        if (!$apply) {
            return $result(self::WOULD_CHANGE);
        }

        // The output must be a fixed point (a second pass changes nothing) and show the same pixels.
        $again = ImageNormaliser::clean($clean['bytes'], null, true);
        if ($again === null || $again['bytes'] !== $clean['bytes']) {
            return $result(self::KEPT_ORIGINAL);
        }
        $equal = $compare === null ? self::pixelsEqual($bytes, $clean['bytes']) : $compare($bytes, $clean['bytes']);
        if ($equal !== true) {
            return $result(self::KEPT_ORIGINAL);
        }

        return $result(self::replace($path, $clean['bytes']) ? self::CHANGED : self::WRITE_FAILED);
    }

    /** Temp file in the same folder, mode and time of the original, then renamed over it. */
    private static function replace(string $path, string $bytes): bool
    {
        $mode  = @fileperms($path);
        $mtime = @filemtime($path);
        $temp  = dirname($path) . '/' . self::TEMP_PREFIX . bin2hex(random_bytes(6)) . '.tmp';

        if (@file_put_contents($temp, $bytes) !== strlen($bytes)) {
            @unlink($temp);

            return false;
        }
        if (is_int($mode)) {
            @chmod($temp, $mode & 0777);
        }
        if (is_int($mtime)) {
            @touch($temp, $mtime);
        }
        if (!@rename($temp, $path)) {
            @unlink($temp);

            return false;
        }

        return true;
    }

    /**
     * Do two encodings of a picture decode to the same pixels? null = it could not be told.
     */
    public static function pixelsEqual(string $old, string $new): ?bool
    {
        if (function_exists('wp_raise_memory_limit')) {
            wp_raise_memory_limit('image');
        }
        $a = self::fingerprint($old);
        $b = self::fingerprint($new);
        if ($a === null || $b === null) {
            return null;
        }

        return hash_equals($a, $b);
    }

    /** A hash of the decoded pixels of every frame (GD: the first frame only). */
    private static function fingerprint(string $bytes): ?string
    {
        if (class_exists('\Imagick')) {
            try {
                $im = new \Imagick();
                $im->readImageBlob($bytes);
                $parts = [];
                foreach ($im as $frame) {
                    $parts[] = $frame->getImageWidth() . 'x' . $frame->getImageHeight() . ':' . $frame->getImageSignature();
                }
                $im->clear();

                return $parts === [] ? null : hash('sha256', implode('|', $parts));
            } catch (\Throwable) {
                // fall through to GD
            }
        }
        if (function_exists('imagecreatefromstring') && function_exists('imagepng')) {
            $image = @imagecreatefromstring($bytes);
            if ($image === false) {
                return null;
            }
            // An uncompressed PNG of the decoded pixels (alpha kept): equal pixels give equal bytes.
            imagesavealpha($image, true);
            ob_start();
            $ok  = imagepng($image, null, 0);
            $raw = (string) ob_get_clean();
            unset($image);

            return $ok && $raw !== '' ? hash('sha256', $raw) : null;
        }

        return null;
    }

    /**
     * Run over $contentDir. Counts only.
     *
     * @param int $limit stop after this many files changed (0 = no limit)
     * @param (callable(string, bool): array{outcome: string, kind: string, bytes: int})|null $processor a seam for tests
     * @return array{rows: array<string, array<string, int>>, bytes: int, files: int, changed: int, stopped: string}
     *         rows: "<directory pattern> | <kind>" => outcome => count
     */
    public static function run(string $contentDir, bool $apply, int $limit = 0, ?callable $processor = null): array
    {
        $report = ['rows' => [], 'bytes' => 0, 'files' => 0, 'changed' => 0, 'stopped' => ''];

        foreach (self::files($contentDir) as $file) {
            $pattern = self::directoryPattern($file['relative']);

            if (!self::isMemberMade($file['relative'])) {
                $row = $pattern . ' | other';
                $report['rows'][$row][self::NOT_IN_SCOPE] = ($report['rows'][$row][self::NOT_IN_SCOPE] ?? 0) + 1;
                $report['files']++;
                continue;
            }

            $done = $processor === null ? self::process($file['path'], $apply) : $processor($file['path'], $apply);
            $row  = $pattern . ' | ' . $done['kind'];
            $report['rows'][$row][$done['outcome']] = ($report['rows'][$row][$done['outcome']] ?? 0) + 1;
            $report['bytes'] += $done['bytes'];
            $report['files']++;

            if ($done['outcome'] === self::WRITE_FAILED) {
                $report['stopped'] = 'a write failed';
                break;
            }
            if ($done['outcome'] === self::CHANGED) {
                $report['changed']++;
                if ($limit > 0 && $report['changed'] >= $limit) {
                    $report['stopped'] = 'the limit was reached';
                    break;
                }
            }
        }
        ksort($report['rows']);

        return $report;
    }
}
