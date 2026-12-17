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
 *  - It reads, and reports, by COUNT only: per directory pattern (only a fixed
 *    list of folder names is shown; every other part is "#") and kind. A file
 *    name or a member id is never returned.
 *  - A picture whose header declares a size the pixel comparison could not hold
 *    (side, area, or memory for two decoded copies) is never decoded: it is
 *    counted as too large, split into "carries embedded metadata" and "does
 *    not", and left as it is.
 *  - A file a member replaces while it is being cleaned is left alone: its size,
 *    time and identity are checked again right before the rename. Only one
 *    --apply run at a time (a lock), so two runs never do each other's work.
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
    public const TOO_LARGE     = 'too_large';     // over the size gate; carries no embedded metadata
    public const TOO_LARGE_WITH_METADATA = 'too_large_with_metadata'; // over the size gate; carries (or may carry) it
    public const LEFTOVER_TEMP = 'leftover_temp';  // a temp file an earlier run left behind
    public const LEFTOVER_REMOVED = 'leftover_removed';
    public const WRITE_FAILED  = 'write_failed';
    public const NOT_IN_SCOPE  = 'not_in_scope';   // a picture that is not member-made: counted only

    public const TEMP_PREFIX = '.bcc-clean-';

    public const STOP_WRITE_FAILED = 'a write failed';
    public const STOP_LIMIT        = 'the limit was reached';
    public const STOP_LOCKED       = 'another run is in progress, or the run lock could not be taken';

    /** Bytes a pixel needs while two decoded copies of a picture are compared (2 x 8). */
    private const COMPARE_BYTES_PER_PIXEL = 16;

    /** Room kept free on top of that (the same margin a turned upload asks for). */
    private const COMPARE_MARGIN = 8_388_608;

    /** The largest file read only to tell whether an oversize picture carries metadata. */
    private const SPLIT_READ_LIMIT = 67_108_864;

    /** A leftover temp file is removed by --apply only when it is older than this (seconds). */
    private const LEFTOVER_AGE = 3600;

    /** The only folder names a report shows; every other path part is printed as "#". */
    private const SHOWN_PARTS = [
        'peepso', 'users', 'groups', 'pages', 'photos', 'thumbs', 'tmp', 'backgrounds', 'avatars',
        'avatars-svg', 'covers', 'albums', 'videos', 'files', 'uploads',
    ];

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

    /**
     * "peepso/users/1234/photos" -> "peepso/users/#/photos": a report shows only the
     * folder names on a fixed list, so no id, hash or name can reach it.
     */
    public static function directoryPattern(string $relativePath): string
    {
        $parts = explode('/', trim(str_replace('\\', '/', dirname($relativePath)), '/'));
        foreach ($parts as $i => $part) {
            if (!in_array($part, self::SHOWN_PARTS, true)) {
                $parts[$i] = '#';
            }
        }

        return implode('/', $parts);
    }

    /** The name an earlier run's temp file has: nothing else is ever counted or removed as one. */
    private static function isLeftoverName(string $name): bool
    {
        return preg_match('/^' . preg_quote(self::TEMP_PREFIX, '/') . '[0-9a-f]{12}\\.tmp$/', $name) === 1;
    }

    /** True when old and new pixels can be compared on this host (GD or Imagick). */
    public static function canComparePixels(): bool
    {
        return (function_exists('imagecreatefromstring') && function_exists('imagepng')) || class_exists('\Imagick');
    }

    /**
     * Every candidate picture under $contentDir, by name, outside the skipped trees,
     * and every leftover temp file of an earlier run.
     *
     * @param array<string, int>|null $skipped filled while walking: the links that were skipped
     * @param-out array{links: int} $skipped
     * @return \Generator<int, array{path: string, relative: string, temp: bool}>
     */
    public static function files(string $contentDir, ?array &$skipped = null): \Generator
    {
        $skipped    = ['links' => 0];
        $contentDir = rtrim(str_replace('\\', '/', $contentDir), '/');
        if (!is_dir($contentDir)) {
            return;
        }
        $directory = new \RecursiveDirectoryIterator($contentDir, \FilesystemIterator::SKIP_DOTS);
        $filter    = new \RecursiveCallbackFilterIterator(
            $directory,
            static function (\SplFileInfo $entry) use (&$skipped): bool {
                $isPicture = in_array(strtolower($entry->getExtension()), self::EXTENSIONS, true);
                if ($entry->isLink()) {
                    if ($isPicture || $entry->isDir()) {
                        $skipped['links']++; // never followed, but never silent
                    }

                    return false;
                }
                if ($entry->isDir()) {
                    return !in_array(strtolower($entry->getFilename()), self::SKIPPED_DIRS, true);
                }
                if (self::isLeftoverName($entry->getFilename())) {
                    return true;
                }

                return $isPicture && !str_starts_with($entry->getFilename(), self::TEMP_PREFIX);
            }
        );
        foreach (new \RecursiveIteratorIterator($filter) as $entry) {
            if (!$entry instanceof \SplFileInfo) {
                continue;
            }
            $path = str_replace('\\', '/', $entry->getPathname());
            yield [
                'path'     => $path,
                'relative' => ltrim(substr($path, strlen($contentDir)), '/'),
                'temp'     => self::isLeftoverName($entry->getFilename()),
            ];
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
        $before = @stat($path);
        if (!is_array($before)) {
            return ['outcome' => self::UNREADABLE, 'kind' => 'unknown', 'bytes' => 0];
        }
        $size = (int) $before['size'];
        if ($size > ImageNormaliser::MAX_BYTES) {
            return self::tooLarge($path, $size, null);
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

        // The size, from the header alone: nothing is decoded until it is known to fit.
        $dimensions = @getimagesizefromstring($bytes);
        if (!is_array($dimensions)) {
            return $result(self::UNREADABLE);
        }
        if (!self::fitsComparison((int) $dimensions[0], (int) $dimensions[1], $size)) {
            return self::tooLarge($path, $size, $bytes);
        }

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
        // Every frame of an animation is compared only by Imagick; GD sees the first frame.
        if ($clean['animated'] && !class_exists('\Imagick')) {
            return $result(self::KEPT_ORIGINAL);
        }
        if (!$apply) {
            return $result(self::WOULD_CHANGE);
        }

        // The output must be a fixed point (a second pass changes nothing) and show the same pixels.
        $again = ImageNormaliser::clean($clean['bytes'], null, true);
        if ($again === null || $again['bytes'] !== $clean['bytes']) {
            return $result(self::KEPT_ORIGINAL);
        }
        $equal = $compare === null
            ? self::pixelsEqual($bytes, $clean['bytes'], $clean['animated'])
            : $compare($bytes, $clean['bytes']);
        if ($equal !== true) {
            return $result(self::KEPT_ORIGINAL);
        }

        return $result(self::replace($path, $clean['bytes'], $before));
    }

    /**
     * Can a picture of this declared size be decoded twice for the comparison?
     * Side, area and the memory left (after asking WordPress for the room it gives an image).
     */
    private static function fitsComparison(int $width, int $height, int $fileSize): bool
    {
        if ($width < 1 || $height < 1
            || $width > ImageNormaliser::MAX_SIDE
            || $height > ImageNormaliser::MAX_SIDE
            || $width * $height > ImageNormaliser::MAX_PIXELS
        ) {
            return false;
        }
        if (function_exists('wp_raise_memory_limit')) {
            wp_raise_memory_limit('image');
        }

        return ImageNormaliser::memoryFits($width * $height * self::COMPARE_BYTES_PER_PIXEL + 2 * $fileSize + self::COMPARE_MARGIN);
    }

    /**
     * A picture the comparison cannot hold: left as it is, and sorted by whether it carries
     * embedded metadata. That is told from the bytes alone (the rewrite never decodes); when it
     * cannot be told the picture counts as carrying it.
     *
     * @return array{outcome: string, kind: string, bytes: int}
     */
    private static function tooLarge(string $path, int $size, ?string $bytes): array
    {
        $kind    = 'unknown';
        $carries = true;
        if ($size <= self::SPLIT_READ_LIMIT && ImageNormaliser::memoryFits($size * 4 + self::COMPARE_MARGIN)) {
            $bytes ??= @file_get_contents($path);
            $found   = is_string($bytes) ? ImageNormaliser::kindOf($bytes) : null;
            if (is_string($bytes) && $found !== null) {
                $kind  = $found;
                $clean = ImageNormaliser::clean($bytes, null, true);
                if ($clean !== null) {
                    $carries = $clean['bytes'] !== $bytes;
                }
            }
        }

        return [
            'outcome' => $carries ? self::TOO_LARGE_WITH_METADATA : self::TOO_LARGE,
            'kind'    => $kind,
            'bytes'   => $size,
        ];
    }

    /**
     * Temp file in the same folder (created exclusively, with the original's mode before the first
     * write), the original's modification time and owner, then renamed over it. If the file is no
     * longer the one that was read, or its owner cannot be kept, it is left as it is.
     *
     * @param array<int|string, int> $before stat() of the file when it was read
     * @return string CHANGED, KEPT_ORIGINAL or WRITE_FAILED
     */
    private static function replace(string $path, string $bytes, array $before): string
    {
        $temp   = dirname($path) . '/' . self::TEMP_PREFIX . bin2hex(random_bytes(6)) . '.tmp';
        $handle = @fopen($temp, 'xb');
        if ($handle === false) {
            return self::WRITE_FAILED;
        }
        @chmod($temp, $before['mode'] & 0777);
        $written = @fwrite($handle, $bytes);
        $closed  = @fclose($handle);
        if ($written !== strlen($bytes) || !$closed) {
            @unlink($temp);

            return self::WRITE_FAILED;
        }
        @touch($temp, $before['mtime']);

        if (!self::keepOwner($temp, $before)) {
            @unlink($temp);

            return self::KEPT_ORIGINAL;
        }

        // The member may have replaced the file while it was being cleaned.
        clearstatcache(true, $path);
        $now = @stat($path);
        if (!is_array($now)
            || $now['size'] !== $before['size']
            || $now['mtime'] !== $before['mtime']
            || $now['ino'] !== $before['ino']
        ) {
            @unlink($temp);

            return self::KEPT_ORIGINAL;
        }

        if (!@rename($temp, $path)) {
            @unlink($temp);

            return self::WRITE_FAILED;
        }

        return self::CHANGED;
    }

    /**
     * Give the temp file the original's owner and group, or say it cannot be done.
     *
     * @param array<int|string, int> $before
     */
    private static function keepOwner(string $temp, array $before): bool
    {
        clearstatcache(true, $temp);
        $now = @stat($temp);
        if (!is_array($now)) {
            return false;
        }
        if ($now['uid'] === $before['uid'] && $now['gid'] === $before['gid']) {
            return true;
        }
        @chown($temp, $before['uid']);
        @chgrp($temp, $before['gid']);
        clearstatcache(true, $temp);
        $now = @stat($temp);

        return is_array($now) && $now['uid'] === $before['uid'] && $now['gid'] === $before['gid'];
    }

    /**
     * Do two encodings of a picture decode to the same pixels? null = it could not be told.
     * The caller has already checked the size (fitsComparison).
     *
     * @param bool $animated every frame must be seen: only Imagick does that
     */
    public static function pixelsEqual(string $old, string $new, bool $animated = false): ?bool
    {
        if (function_exists('wp_raise_memory_limit')) {
            wp_raise_memory_limit('image');
        }
        $a = self::fingerprint($old, $animated);
        $b = self::fingerprint($new, $animated);
        if ($a === null || $b === null) {
            return null;
        }

        return hash_equals($a, $b);
    }

    /** A hash of the decoded pixels of every frame (GD: the first frame only, so never for an animation). */
    private static function fingerprint(string $bytes, bool $animated): ?string
    {
        if (class_exists('\Imagick')) {
            try {
                // Keep ImageMagick's own memory bounded as well; past it, it works from disk.
                \Imagick::setResourceLimit(\Imagick::RESOURCETYPE_MEMORY, 268_435_456);
                \Imagick::setResourceLimit(\Imagick::RESOURCETYPE_MAP, 268_435_456);
                $im = new \Imagick();
                $im->readImageBlob($bytes);
                $parts = [];
                foreach ($im as $frame) {
                    $parts[] = $frame->getImageWidth() . 'x' . $frame->getImageHeight() . ':' . $frame->getImageSignature();
                }
                $im->clear();

                return $parts === [] ? null : hash('sha256', implode('|', $parts));
            } catch (\Throwable) {
                if ($animated) {
                    return null; // GD would see the first frame only
                }
                // A still picture whose size was checked: GD can hold it.
            }
        }
        if ($animated) {
            return null;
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
     * @param string|null $lockFile where the one-run-at-a-time lock lives (a seam for tests; default: the temp folder)
     * @return array{rows: array<string, array<string, int>>, bytes: int, files: int, changed: int, stopped: string, links: int, unwritable: int}
     *         rows: "<directory pattern> | <kind>" => outcome => count
     */
    public static function run(string $contentDir, bool $apply, int $limit = 0, ?callable $processor = null, ?string $lockFile = null): array
    {
        $report = ['rows' => [], 'bytes' => 0, 'files' => 0, 'changed' => 0, 'stopped' => '', 'links' => 0, 'unwritable' => 0];

        $lock = null;
        if ($apply) {
            $lockFile ??= sys_get_temp_dir() . '/bcc-clean-images-' . substr(hash('sha256', rtrim(str_replace('\\', '/', $contentDir), '/')), 0, 12) . '.lock';
            $lock = @fopen($lockFile, 'cb');
            if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
                if (is_resource($lock)) {
                    fclose($lock);
                }
                $report['stopped'] = self::STOP_LOCKED;

                return $report;
            }
        }

        try {
            $skipped     = ['links' => 0];
            $unwritable  = [];
            $lastChecked = '';
            foreach (self::files($contentDir, $skipped) as $file) {
                $pattern = self::directoryPattern($file['relative']);

                if ($file['temp']) {
                    // Only a temp file of ours, in the folders this command writes to.
                    if (str_starts_with($file['relative'], 'peepso/') || str_starts_with($file['relative'], 'uploads/')) {
                        $removed = $apply && self::removeLeftover($file['path']);
                        $row     = $pattern . ' | temp';
                        $outcome = $removed ? self::LEFTOVER_REMOVED : self::LEFTOVER_TEMP;
                        $report['rows'][$row][$outcome] = ($report['rows'][$row][$outcome] ?? 0) + 1;
                    }
                    continue;
                }

                if (!self::isMemberMade($file['relative'])) {
                    $row = $pattern . ' | other';
                    $report['rows'][$row][self::NOT_IN_SCOPE] = ($report['rows'][$row][self::NOT_IN_SCOPE] ?? 0) + 1;
                    $report['files']++;
                    continue;
                }

                $dir = dirname($file['path']);
                if ($dir !== $lastChecked) {
                    $lastChecked = $dir;
                    if (!is_writable($dir)) {
                        $unwritable[$dir] = true;
                    }
                }

                $done = $processor === null ? self::process($file['path'], $apply) : $processor($file['path'], $apply);
                $row  = $pattern . ' | ' . $done['kind'];
                $report['rows'][$row][$done['outcome']] = ($report['rows'][$row][$done['outcome']] ?? 0) + 1;
                $report['bytes'] += $done['bytes'];
                $report['files']++;

                if ($done['outcome'] === self::WRITE_FAILED) {
                    $report['stopped'] = self::STOP_WRITE_FAILED;
                    break;
                }
                if ($done['outcome'] === self::CHANGED) {
                    $report['changed']++;
                    if ($limit > 0 && $report['changed'] >= $limit) {
                        $report['stopped'] = self::STOP_LIMIT;
                        break;
                    }
                }
            }
            $report['links']      = $skipped['links'];
            $report['unwritable'] = count($unwritable);
        } finally {
            if (is_resource($lock)) {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }
        ksort($report['rows']);

        return $report;
    }

    /** Remove one leftover temp file of an earlier run, when it is old enough to be nobody's work in progress. */
    private static function removeLeftover(string $path): bool
    {
        if (is_link($path) || !is_file($path)) {
            return false;
        }
        $mtime = @filemtime($path);

        return is_int($mtime) && $mtime < time() - self::LEFTOVER_AGE && @unlink($path);
    }
}
