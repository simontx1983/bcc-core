<?php
/**
 * MemberFileRemover — the one place a member's stored file is removed from disk.
 *
 * Every caller names a ROOT (the folder the file must belong to) and a PATH.
 * Nothing is removed unless all of this holds:
 *
 *  - The root exists and resolves to a real folder.
 *  - The path is written under the root, with no "..", no empty or "." part and no NUL byte.
 *  - Every part from the root down to the target is a plain file or folder:
 *    a link (symbolic link, junction) at ANY level refuses the whole request.
 *    A link is never followed and never removed.
 *  - The real path of the target is still under the real root.
 *  - A file is a regular file; a tree holds only regular files and folders.
 *
 * Fail closed: any doubt answers REFUSED and nothing is removed. A tree is
 * checked from top to bottom BEFORE the first file is removed, so a refused
 * tree is left whole.
 *
 * The caller decides WHAT belongs to the deleted item (a row, an id, an
 * attachment); this class only decides that the path is inside the root and
 * safe to remove. It reads and writes no database table.
 *
 * Known limit: a folder swapped for a link between the check and the removal
 * could not be told apart; the window is a few microseconds on a folder only
 * the web server user can write. An unlink never follows a link.
 *
 * @package BCC\Core\Media
 */

declare(strict_types=1);

namespace BCC\Core\Media;

if (!defined('ABSPATH')) {
    exit;
}

final class MemberFileRemover
{
    public const REMOVED = 'removed';   // the file or tree is gone
    public const MISSING = 'missing';   // nothing there: already gone, which is the wanted end state
    public const REFUSED = 'refused';   // outside the root, a link, or not a plain file: nothing was removed
    public const FAILED  = 'failed';    // allowed, but the operating system refused part of it

    /** The deepest folder level a tree may have under its top folder. */
    public const MAX_DEPTH = 6;

    /** The most entries a tree may hold. A larger one is refused, not trimmed. */
    public const MAX_ENTRIES = 20000;

    /**
     * Remove one regular file.
     *
     * @return self::REMOVED|self::MISSING|self::REFUSED|self::FAILED
     */
    public static function removeFile(string $root, string $path): string
    {
        $target = self::resolve($root, $path);
        if ($target === null) {
            return self::REFUSED;
        }
        if ($target === '') {
            return self::MISSING;
        }
        if (is_link($target) || !is_file($target)) {
            return self::REFUSED;
        }

        return @unlink($target) ? self::REMOVED : (is_file($target) ? self::FAILED : self::MISSING);
    }

    /**
     * Remove a folder and everything in it. The folder must be BELOW the root, never the root itself.
     *
     * @return array{status: self::REMOVED|self::MISSING|self::REFUSED|self::FAILED, files: int, bytes: int}
     */
    public static function removeTree(string $root, string $dir, int $maxEntries = self::MAX_ENTRIES): array
    {
        $none   = ['files' => 0, 'bytes' => 0];
        $target = self::resolve($root, $dir);
        if ($target === null) {
            return ['status' => self::REFUSED] + $none;
        }
        if ($target === '') {
            return ['status' => self::MISSING] + $none;
        }
        if (is_link($target) || !is_dir($target)) {
            return ['status' => self::REFUSED] + $none;
        }

        $plan = self::plan($target, $maxEntries);
        if ($plan === null) {
            return ['status' => self::REFUSED] + $none;
        }

        $failed = false;
        $files  = 0;
        $bytes  = 0;
        foreach ($plan['files'] as $file => $size) {
            if (@unlink($file)) {
                $files++;
                $bytes += $size;
            } elseif (is_file($file)) {
                $failed = true;
            }
        }
        // Deepest first; a folder that still holds a file (a failed unlink) stays.
        foreach (array_reverse($plan['dirs']) as $folder) {
            if (!@rmdir($folder) && is_dir($folder)) {
                $failed = true;
            }
        }

        return ['status' => $failed ? self::FAILED : self::REMOVED, 'files' => $files, 'bytes' => $bytes];
    }

    /**
     * What a tree holds, by count and size, without removing anything. Null when the tree
     * would be refused (a link, an odd entry, too deep, too many entries).
     *
     * @return array{files: int, bytes: int}|null
     */
    public static function measureTree(string $root, string $dir, int $maxEntries = self::MAX_ENTRIES): ?array
    {
        $target = self::resolve($root, $dir);
        if ($target === null || $target === '' || is_link($target) || !is_dir($target)) {
            return null;
        }
        $plan = self::plan($target, $maxEntries);
        if ($plan === null) {
            return null;
        }

        return ['files' => count($plan['files']), 'bytes' => array_sum($plan['files'])];
    }

    /**
     * The real path of an allowed target, '' when it does not exist, null when it must be refused.
     * Never touches the disk beyond reading.
     */
    private static function resolve(string $root, string $path): ?string
    {
        if ($root === '' || $path === '' || str_contains($root, "\0") || str_contains($path, "\0")) {
            return null;
        }
        $realRoot = realpath($root);
        if ($realRoot === false || $realRoot === '' || !is_dir($realRoot)) {
            return null;
        }
        $realRoot = self::unify($realRoot);

        $givenSlash = rtrim(self::unify($root), '/') . '/';
        $wanted     = self::unify($path);
        if (!self::startsWith($wanted, $givenSlash)) {
            return null;
        }
        $relative = substr($wanted, strlen($givenSlash));
        if ($relative === '') {
            return null;
        }
        $current = rtrim($realRoot, '/');
        foreach (explode('/', $relative) as $part) {
            if ($part === '' || $part === '.' || $part === '..') {
                return null;
            }
            $current .= '/' . $part;
            if (!self::isPlain($current)) {
                return null;
            }
            if (!file_exists($current)) {
                // Nothing here, and nothing below it either.
                return '';
            }
        }

        $real = realpath($current);
        if ($real === false || !self::startsWith(self::unify($real), rtrim($realRoot, '/') . '/')) {
            return null;
        }

        return $current;
    }

    /**
     * Walk a tree and say what would be removed. Null when anything makes it unsafe.
     *
     * @return array{files: array<string, int>, dirs: list<string>}|null
     */
    private static function plan(string $top, int $maxEntries): ?array
    {
        $files = [];
        $dirs  = [];
        $seen  = 0;
        $stack = [[$top, 0]];
        while ($stack !== []) {
            [$dir, $depth] = array_pop($stack);
            if ($depth > self::MAX_DEPTH) {
                return null;
            }
            $dirs[] = $dir;
            $names  = @scandir($dir);
            if ($names === false) {
                return null;
            }
            foreach ($names as $name) {
                if ($name === '.' || $name === '..') {
                    continue;
                }
                if (++$seen > $maxEntries) {
                    return null;
                }
                $full = $dir . '/' . $name;
                if (!self::isPlain($full)) {
                    return null;
                }
                if (is_dir($full)) {
                    $stack[] = [$full, $depth + 1];
                } elseif (is_file($full)) {
                    $size         = @filesize($full);
                    $files[$full] = is_int($size) ? $size : 0;
                } else {
                    return null;
                }
            }
        }

        return ['files' => $files, 'dirs' => $dirs];
    }

    /**
     * Not a link of any kind. PHP on Windows does not report a junction as a link, so the test
     * is two-sided: it is not a link AND its real path is the path it was reached by.
     * A part that does not exist yet is plain (there is nothing to redirect).
     */
    public static function isPlain(string $path): bool
    {
        if (is_link($path)) {
            return false;
        }
        if (!file_exists($path)) {
            return true;
        }
        $real = realpath($path);
        if ($real === false) {
            return false;
        }
        $real = self::unify($real);
        $path = self::unify($path);

        return DIRECTORY_SEPARATOR === '\\' ? strcasecmp($real, $path) === 0 : $real === $path;
    }

    private static function unify(string $path): string
    {
        $path = str_replace('\\', '/', $path);
        // One leading and no repeated separators, except a network share's two.
        $lead = str_starts_with($path, '//') ? '//' : '';

        return $lead . (preg_replace('#/+#', '/', substr($path, strlen($lead))) ?? $path);
    }

    private static function startsWith(string $text, string $prefix): bool
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            return strncasecmp($text, $prefix, strlen($prefix)) === 0;
        }

        return str_starts_with($text, $prefix);
    }
}
