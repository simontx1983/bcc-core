<?php
/**
 * ClosedFolder — takes a stored file out of the web folder, and puts it back.
 *
 * The folder is named by the setting `BCC_CLOSED_FOLDER` in wp-config.php. It must
 * exist, be writable and lie outside the web folder: nothing in it has an address.
 * It must be on the same disk as the files, or none of them moves.
 * Without such a folder {@see fromSettings()} answers null and no file is moved.
 *
 * A file is moved, never copied and never changed. It keeps its content and its
 * modification time. Nothing is ever written over: a place that is taken refuses.
 *
 * Which paths are allowed is decided by {@see MemberFileRemover::resolve()}, the
 * same check that guards a removal. The caller keeps the list of what went where.
 *
 * @package BCC\Core\Media
 */

declare(strict_types=1);

namespace BCC\Core\Media;

if (!defined('ABSPATH')) {
    exit;
}

final class ClosedFolder
{
    public const SETTING = 'BCC_CLOSED_FOLDER';

    public const MOVED   = 'moved';
    public const MISSING = 'missing';   // no such file, or (on the way back) its folder is gone
    public const REFUSED = 'refused';   // outside the root, a link, not a plain file, or the place is taken
    public const FAILED  = 'failed';    // allowed, but the operating system refused; the file is where it was

    /** One folder per case, one number per file. No part of the real name. */
    private const NAME = '#\A[0-9a-f]{32}/[0-9]{1,4}\z#';

    private function __construct(private readonly string $folder)
    {
    }

    public static function fromSettings(): ?self
    {
        $folder = defined(self::SETTING) ? constant(self::SETTING) : null;

        return is_string($folder) ? self::at($folder, (string) ABSPATH) : null;
    }

    /** The folder, when it can be used; null when it can't. */
    public static function at(string $folder, string $webRoot): ?self
    {
        $folder  = $folder === '' ? false : realpath($folder);
        $webRoot = $webRoot === '' ? false : realpath($webRoot);
        if ($folder === false || $webRoot === false || !is_dir($folder) || !is_writable($folder)) {
            return null;
        }
        $folder  = rtrim(str_replace('\\', '/', $folder), '/');
        $webRoot = rtrim(str_replace('\\', '/', $webRoot), '/');
        // Neither inside the web folder nor around it.
        if (str_starts_with($folder . '/', $webRoot . '/') || str_starts_with($webRoot . '/', $folder . '/')) {
            return null;
        }

        return new self($folder);
    }

    /**
     * Move a file from its place under $root into this folder.
     *
     * @return self::MOVED|self::MISSING|self::REFUSED|self::FAILED
     */
    public function takeIn(string $root, string $path, string $name): string
    {
        $closed = $this->pathOf($name);
        $source = MemberFileRemover::resolve($root, $path);
        if ($closed === null || $source === null) {
            return self::REFUSED;
        }
        if ($source === '') {
            return self::MISSING;
        }
        if (!is_file($source) || file_exists($closed)) {
            return self::REFUSED;
        }
        $case = dirname($closed);
        if (!is_dir($case) && !@mkdir($case, 0700) && !is_dir($case)) {
            return self::FAILED;
        }

        return self::move($source, $closed);
    }

    /**
     * Move a file from this folder back to its place under $root.
     *
     * @return self::MOVED|self::MISSING|self::REFUSED|self::FAILED
     */
    public function putBack(string $name, string $root, string $path): string
    {
        $closed = $this->pathOf($name);
        $place  = MemberFileRemover::resolve($root, $path);
        if ($closed === null || $place === null || $place !== '') {
            return self::REFUSED;
        }
        $parent = MemberFileRemover::resolve($root, dirname($path));
        if ($parent === null || $parent === '' || !is_dir($parent) || !is_file($closed)) {
            return self::MISSING;
        }
        $result = self::move($closed, $parent . '/' . basename($path));
        if ($result === self::MOVED) {
            // Only an empty one goes.
            @rmdir(dirname($closed));
        }

        return $result;
    }

    public function holds(string $name): bool
    {
        $closed = $this->pathOf($name);

        return $closed !== null && is_file($closed);
    }

    private function pathOf(string $name): ?string
    {
        if (preg_match(self::NAME, $name) !== 1) {
            return null;
        }
        $closed = $this->folder . '/' . $name;

        return MemberFileRemover::isPlain(dirname($closed)) && MemberFileRemover::isPlain($closed) ? $closed : null;
    }

    /** @return self::MOVED|self::FAILED */
    private static function move(string $from, string $to): string
    {
        // On one disk a move is one step. Between two it is a copy and a removal:
        // the copy gets a new time, and the original can stay behind.
        $here  = @stat(dirname($from));
        $there = @stat(dirname($to));
        if ($here === false || $there === false || $here['dev'] !== $there['dev']) {
            return self::FAILED;
        }

        $moved = @rename($from, $to);
        // The system can still have made a copy. Then the copy goes.
        if (is_file($from)) {
            if (is_file($to)) {
                @unlink($to);
            }

            return self::FAILED;
        }

        return $moved ? self::MOVED : self::FAILED;
    }
}
