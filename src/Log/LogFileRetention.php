<?php

declare(strict_types=1);

namespace BCC\Core\Log;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Our own log files are kept for DAYS days.
 *
 * ⚠ OFF until somebody switches it on with `wp bcc-core log-files`
 * ({@see \BCC\Core\CLI\LogFilesCommand}), after the count was read. A deploy
 * deletes nothing. What it deletes is gone: no copy is kept.
 *
 * {@see Logger} puts the file it writes to aside when it is larger than 5 MB,
 * with the time of that in the name. On a quiet site this can take months, so
 * while this is on, the file is also put aside once its first line is
 * PUT_ASIDE_AFTER old. A put-aside file then holds about a day, and is deleted
 * a day before its newest line is DAYS old: no line is older than that.
 *
 * One exception: the file in use when this is switched on may hold older
 * lines. It is put aside at the next run and goes DAYS - 1 days later.
 *
 * Only files with the exact name Logger gives them are deleted, never a link
 * and nothing in another folder. Everything else in the folder is counted.
 */
final class LogFileRetention
{
    public const DAYS = 30;

    /** Option: '1' = on. Everything else is off. */
    public const SWITCH_OPTION = 'bcc_log_files_end_date';

    /** With the half hour between two runs this stays under a day. */
    private const PUT_ASIDE_AFTER = 23 * 3600;

    private const PUT_ASIDE_NAME = '/^bcc-[0-9a-f]{32,}\.log\.(\d{8}_\d{6})\.old$/D';

    public static function isOn(): bool
    {
        return get_option(self::SWITCH_OPTION) === '1';
    }

    /**
     * What is in the log folder. Reads only.
     *
     * @return array{put_aside: int, bytes: int, oldest: int|null, old: list<string>, other: int}|null
     *         `old` = the names that would be deleted now, `other` = files that are not ours to judge.
     *         Null when the folder can't be read.
     */
    public static function look(?int $now = null): ?array
    {
        $active = Logger::activeFile();
        $dir    = $active === null ? '' : dirname($active);
        $names  = $dir === '' ? false : @scandir($dir);
        if ($active === null || $names === false) {
            return null;
        }

        $limit = ($now ?? time()) - (self::DAYS - 1) * 86400;
        $known = [basename($active), basename($active) . '.lock', '.htaccess', 'index.php'];
        $found = ['put_aside' => 0, 'bytes' => 0, 'oldest' => null, 'old' => [], 'other' => 0];
        foreach ($names as $name) {
            $path = $dir . '/' . $name;
            if (in_array($name, $known, true) || (is_dir($path) && !is_link($path))) {
                continue;
            }
            $putAsideAt = is_link($path) ? null : self::putAsideAt($name);
            if ($putAsideAt === null) {
                $found['other']++;
                continue;
            }
            $found['put_aside']++;
            $found['bytes'] += (int) @filesize($path);
            $found['oldest'] = min($found['oldest'] ?? $putAsideAt, $putAsideAt);
            if ($putAsideAt <= $limit) {
                $found['old'][] = $name;
            }
        }

        return $found;
    }

    /** Runs with the clean-up every 30 minutes. Does nothing while it is off. */
    public static function run(?int $now = null): void
    {
        if (!self::isOn()) {
            return;
        }
        $now ??= time();

        $active = Logger::activeFile();
        $found  = self::look($now);
        if ($active === null || $found === null) {
            Logger::error('[bcc-core] log files: the folder could not be read, nothing was deleted');

            return;
        }

        $deleted = 0;
        foreach ($found['old'] as $name) {
            $deleted += @unlink(dirname($active) . '/' . $name) ? 1 : 0;
        }
        if (self::startedBefore($active, $now - self::PUT_ASIDE_AFTER)) {
            Logger::putAside();
        }

        // After putAside(), so these lines are in the new file.
        if ($deleted > 0) {
            Logger::info('[bcc-core] log files past their end date deleted', ['files' => $deleted]);
        }
        if ($deleted < count($found['old'])) {
            Logger::error('[bcc-core] log files past their end date could not be deleted', ['files' => count($found['old']) - $deleted]);
        }
    }

    /** When the file was put aside, from the name Logger gave it. Null: not one of ours. */
    private static function putAsideAt(string $name): ?int
    {
        if (preg_match(self::PUT_ASIDE_NAME, $name, $match) !== 1) {
            return null;
        }
        $at = \DateTimeImmutable::createFromFormat('!Ymd_His', $match[1], new \DateTimeZone('UTC'));

        // A date that doesn't exist would be moved to the next one that does.
        return $at !== false && $at->format('Ymd_His') === $match[1] ? $at->getTimestamp() : null;
    }

    /** Is the first line this old? A first line without a time counts as old; an empty file doesn't. */
    private static function startedBefore(string $file, int $time): bool
    {
        $handle = @fopen($file, 'r');
        if ($handle === false) {
            return false; // no file yet
        }
        $line = fgets($handle, 64);
        fclose($handle);
        if ($line === false) {
            return false;
        }

        return preg_match('/^\[(\d{4}-\d\d-\d\d \d\d:\d\d:\d\d UTC)\]/', $line, $match) !== 1
            || (int) strtotime($match[1]) <= $time;
    }
}
