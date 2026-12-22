<?php
/**
 * MemberFolders — a member's picture folder (`<peepso dir>/users/<id>/`: avatar,
 * cover, photos, thumbnails) and what happens to it when the member is gone.
 *
 *  - {@see removeFor()} is the account-delete step: it removes the folder of a
 *    member WHO NO LONGER EXISTS. A member that still exists is never touched.
 *  - {@see removeExportsFor()} does the same for PeepSo's data-export files of that member.
 *  - {@see run()} is the one-time sweep behind `wp bcc-core clean-orphans`:
 *    the same removal, for every folder whose member is already gone.
 *
 * Only folders named by a plain whole number directly under the users folder are
 * ever looked at. Every other entry (a token workspace, a stray file, a link) is
 * counted and left alone. The removal itself is {@see MemberFileRemover}: inside the
 * users folder, no link at any level, a whole tree checked before its first file goes.
 *
 * A report holds counts only: never an id, a file name or a path.
 *
 * @package BCC\Core\Media
 */

declare(strict_types=1);

namespace BCC\Core\Media;

if (!defined('ABSPATH')) {
    exit;
}

final class MemberFolders
{
    public const STATUS_MEMBER_EXISTS = 'member_exists';
    public const STATUS_UNAVAILABLE   = 'unavailable';

    public const STOP_LIMIT  = 'the limit was reached';
    public const STOP_LOCKED = 'another run is in progress, or the run lock could not be taken';

    /** The run never looked inside the users folder; see {@see couldNotLook()}. */
    public const STOP_NO_ROOT    = 'no users folder could be worked out';
    public const STOP_NOT_FOUND  = 'the users folder was not found';
    public const STOP_UNREADABLE = 'the users folder could not be read';
    public const STOP_NO_LOOKUP  = 'the WordPress member lookup is not loaded';

    /** PeepSo's settings option, and the key in it that names PeepSo's working folder. */
    private const PEEPSO_CONFIG_OPTION = 'peepso_config';
    private const PEEPSO_DIR_KEY       = 'site_peepso_dir';

    /** Where PeepSo writes a member's data export, below its working folder (`get_personaldata_dir()`). */
    private const EXPORTS_DIR = 'personaldata';

    /** The most entries one sweep reads in the users folder. */
    private const MAX_ENTRIES = 200000;

    /**
     * The users folder, in this order:
     *  1. PeepSo's own working folder, when PeepSo answers with a real path;
     *  2. else the folder PeepSo's setting names (`peepso_config` → `site_peepso_dir`), read without
     *     PeepSo and used only when it is a non-empty string, as PeepSo does;
     *  3. else `<wp-content>/peepso`, PeepSo's own default.
     *
     * Step 2 exists for WP-CLI. There PeepSo does not boot (its constructor returns early), so it has
     * no settings to read and `get_peepso_dir()` answers a bare separator ("/"). That is not a folder:
     * taken as one, the users folder would be "/users", and every run would find nothing.
     *
     * Not done here: PeepSo adds "-<blog id>" to the folder on a multisite install (this site is not
     * one), and steps 2 and 3 do not run PeepSo's `peepso_working_directory` filter (nothing hooks it).
     */
    public static function usersRoot(): string
    {
        $base = self::peepsoRoot();

        return $base === '' ? '' : $base . '/users';
    }

    /** PeepSo's working folder, found as {@see usersRoot()} says. */
    private static function peepsoRoot(): string
    {
        $base = '';
        if (class_exists('PeepSo')) {
            $base = self::folder(\PeepSo::get_peepso_dir());
        }
        if ($base === '') {
            $base = self::configuredPeepSoDir();
        }
        if ($base === '' && defined('WP_CONTENT_DIR')) {
            $base = self::folder((string) constant('WP_CONTENT_DIR')) . '/peepso';
        }

        return $base;
    }

    /**
     * True when a run's `stopped` says it never looked inside the users folder, so its zero counts
     * mean "not looked", not "nothing found".
     */
    public static function couldNotLook(string $stopped): bool
    {
        return in_array($stopped, [self::STOP_NO_ROOT, self::STOP_NOT_FOUND, self::STOP_UNREADABLE, self::STOP_NO_LOOKUP], true);
    }

    /** PeepSo's working-folder setting, read the way PeepSo reads it, or '' when it names none. */
    private static function configuredPeepSoDir(): string
    {
        if (!function_exists('get_option')) {
            return '';
        }
        $config = get_option(self::PEEPSO_CONFIG_OPTION);
        if (!is_array($config) || !isset($config[self::PEEPSO_DIR_KEY])) {
            return '';
        }

        return self::folder($config[self::PEEPSO_DIR_KEY]);
    }

    /** A folder path with forward slashes and no trailing separator; '' when it is not a string or nothing but separators. */
    private static function folder(mixed $path): string
    {
        if (!is_string($path)) {
            return '';
        }

        return rtrim(str_replace('\\', '/', $path), '/');
    }

    /**
     * True only when the lookup answered "no such member" WITHOUT a database error: a failed read
     * also comes back as "no such member", and that must never lead to a removal.
     */
    public static function isGone(int $userId): bool
    {
        global $wpdb;
        if ($userId <= 0 || !function_exists('get_userdata') || !($wpdb instanceof \wpdb)) {
            return false;
        }
        $wpdb->last_error = '';
        if (get_userdata($userId) !== false) {
            return false;
        }

        return self::lastError($wpdb) === '';
    }

    /** Read apart from the write above, so the answer is what the lookup left behind. */
    private static function lastError(\wpdb $db): string
    {
        return $db->last_error;
    }

    /**
     * Remove the folder of a member who no longer exists.
     *
     * @return array{status: string, files: int, bytes: int}
     */
    public static function removeFor(int $userId, ?string $usersRoot = null): array
    {
        $none = ['files' => 0, 'bytes' => 0];
        $root = $usersRoot ?? self::usersRoot();
        if ($userId <= 0 || $root === '' || !function_exists('get_userdata')) {
            return ['status' => self::STATUS_UNAVAILABLE] + $none;
        }
        // Fail closed: the member must be PROVEN gone. A read that cannot tell is a refusal.
        if (!self::isGone($userId)) {
            return ['status' => self::STATUS_MEMBER_EXISTS] + $none;
        }
        if (!is_dir($root)) {
            return ['status' => MemberFileRemover::MISSING] + $none;
        }

        return MemberFileRemover::removeTree($root, $root . '/' . $userId);
    }

    /**
     * Remove PeepSo's data-export files (`<peepso dir>/personaldata/<id>/`) of a member who no longer
     * exists. The root is PeepSo's folder, so `personaldata` itself being a link is refused as well.
     * A PeepSo folder that is not there is "unavailable", not "nothing there": nobody looked.
     *
     * @return array{status: string, files: int, bytes: int}
     */
    public static function removeExportsFor(int $userId, ?string $peepsoRoot = null): array
    {
        $none = ['files' => 0, 'bytes' => 0];
        $root = $peepsoRoot ?? self::peepsoRoot();
        if ($userId <= 0 || $root === '' || !is_dir($root)) {
            return ['status' => self::STATUS_UNAVAILABLE] + $none;
        }
        if (!self::isGone($userId)) {
            return ['status' => self::STATUS_MEMBER_EXISTS] + $none;
        }

        return MemberFileRemover::removeTree($root, $root . '/' . self::EXPORTS_DIR . '/' . $userId);
    }

    /**
     * Count the folders of members who are gone, and with $apply remove them.
     *
     * `stopped` is '' for a full run, else a plain reason (one of the STOP_* constants, or the
     * entry ceiling). {@see couldNotLook()} says whether the users folder was looked at at all.
     *
     * @param int         $limit    stop after this many folders were removed (0 = no limit)
     * @param string|null $lockFile where the one-run-at-a-time lock lives (a seam for tests)
     * @return array{
     *   folders: int, kept: int, other: int, links: int, orphans: int, files: int, bytes: int,
     *   refused: int, removed: int, failed: int, stopped: string
     * }
     */
    public static function run(bool $apply, int $limit = 0, ?string $usersRoot = null, ?string $lockFile = null): array
    {
        $report = [
            'folders' => 0, 'kept' => 0, 'other' => 0, 'links' => 0, 'orphans' => 0,
            'files' => 0, 'bytes' => 0, 'refused' => 0, 'removed' => 0, 'failed' => 0, 'stopped' => '',
        ];
        $root = $usersRoot ?? self::usersRoot();
        // Each of these leaves every count at zero, so `stopped` is what tells it apart from "nothing found".
        if ($root === '') {
            $report['stopped'] = self::STOP_NO_ROOT;
        } elseif (!is_dir($root)) {
            $report['stopped'] = self::STOP_NOT_FOUND;
        } elseif (!function_exists('get_userdata')) {
            $report['stopped'] = self::STOP_NO_LOOKUP;
        }
        if ($report['stopped'] !== '') {
            return $report;
        }

        $lock = null;
        if ($apply) {
            $lockFile ??= sys_get_temp_dir() . '/bcc-clean-orphans-' . substr(hash('sha256', $root), 0, 12) . '.lock';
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
            $names = @scandir($root);
            if ($names === false) {
                $report['stopped'] = self::STOP_UNREADABLE;

                return $report;
            }
            $seen = 0;
            foreach ($names as $name) {
                if ($name === '.' || $name === '..') {
                    continue;
                }
                if (++$seen > self::MAX_ENTRIES) {
                    $report['stopped'] = 'the users folder holds more entries than one run reads';
                    break;
                }
                $full = $root . '/' . $name;
                if (!MemberFileRemover::isPlain($full)) {
                    $report['links']++;
                    continue;
                }
                if (preg_match('/^[1-9][0-9]{0,9}$/', $name) !== 1 || !is_dir($full)) {
                    $report['other']++;
                    continue;
                }
                $report['folders']++;
                $id = (int) $name;
                if (!self::isGone($id)) {
                    $report['kept']++;
                    continue;
                }

                $report['orphans']++;
                $held = MemberFileRemover::measureTree($root, $full);
                if ($held === null) {
                    $report['refused']++;
                    continue;
                }
                $report['files'] += $held['files'];
                $report['bytes'] += $held['bytes'];

                if (!$apply) {
                    continue;
                }
                $result = self::removeFor($id, $root);
                if ($result['status'] === MemberFileRemover::REMOVED || $result['status'] === MemberFileRemover::MISSING) {
                    $report['removed']++;
                } elseif ($result['status'] === MemberFileRemover::REFUSED) {
                    $report['refused']++;
                } else {
                    $report['failed']++;
                }
                if ($limit > 0 && $report['removed'] >= $limit) {
                    $report['stopped'] = self::STOP_LIMIT;
                    break;
                }
            }
        } finally {
            if (is_resource($lock)) {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }

        return $report;
    }
}
