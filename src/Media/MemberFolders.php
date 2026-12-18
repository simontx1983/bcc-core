<?php
/**
 * MemberFolders — a member's picture folder (`<peepso dir>/users/<id>/`: avatar,
 * cover, photos, thumbnails) and what happens to it when the member is gone.
 *
 *  - {@see removeFor()} is the account-delete step: it removes the folder of a
 *    member WHO NO LONGER EXISTS. A member that still exists is never touched.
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

    /** The most entries one sweep reads in the users folder. */
    private const MAX_ENTRIES = 200000;

    /** The users folder: PeepSo's own working folder when PeepSo answers, else the same place under wp-content. */
    public static function usersRoot(): string
    {
        $base = '';
        if (class_exists('PeepSo')) {
            $base = \PeepSo::get_peepso_dir();
        }
        if ($base === '' && defined('WP_CONTENT_DIR')) {
            $base = rtrim((string) constant('WP_CONTENT_DIR'), '/\\') . '/peepso';
        }

        return $base === '' ? '' : rtrim(str_replace('\\', '/', $base), '/') . '/users';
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
     * Count the folders of members who are gone, and with $apply remove them.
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
        if ($root === '' || !is_dir($root) || !function_exists('get_userdata')) {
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
