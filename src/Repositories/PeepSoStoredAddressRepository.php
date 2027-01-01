<?php
/**
 * The network address column of posts, comments and messages
 * (`peepso_activities.act_ip`): counting the rows where it is not empty, and
 * emptying it, in batches.
 *
 * Works on the table's name, never on PeepSo's classes, because PeepSo does not
 * boot in WP-CLI. Every read answers null and every write false when it failed; a
 * failure is never "nothing there".
 *
 * Only `act_ip` is ever written, so no post, comment or message changes.
 *
 * @package BCC\Core\Repositories
 */

declare(strict_types=1);

namespace BCC\Core\Repositories;

if (!defined('ABSPATH')) {
    exit;
}

final class PeepSoStoredAddressRepository
{
    use ProbesReads;

    /** How many rows hold an address. Reads the whole table once. */
    public static function count(): ?int
    {
        $rows = self::trustedRowsAssoc('SELECT COUNT(*) AS n FROM ' . self::table() . " WHERE act_ip <> ''");
        $n    = $rows[0]['n'] ?? null;

        return is_numeric($n) ? (int) $n : null;
    }

    /**
     * The act_id of the last of the next $size rows that hold an address, after $after.
     *
     * @return int|null 0 = there are no more; null = the read failed
     */
    public static function endOfBatch(int $after, int $size): ?int
    {
        global $wpdb;
        $rows = self::trustedRowsAssoc($wpdb->prepare(
            'SELECT act_id FROM ' . self::table() . " WHERE act_id > %d AND act_ip <> '' ORDER BY act_id ASC LIMIT %d",
            $after,
            max(1, $size)
        ));
        if ($rows === null) {
            return null;
        }
        $last = end($rows);
        $id   = $last === false ? 0 : ($last['act_id'] ?? null);

        return is_numeric($id) ? (int) $id : null;
    }

    /** Clear the address of the rows after $after, up to and including $upTo. */
    public static function clear(int $after, int $upTo): int|false
    {
        global $wpdb;
        $done = $wpdb->query($wpdb->prepare(
            'UPDATE ' . self::table() . " SET act_ip = '' WHERE act_id > %d AND act_id <= %d AND act_ip <> ''",
            $after,
            $upTo
        ));

        return is_int($done) ? $done : false;
    }

    private static function table(): string
    {
        global $wpdb;

        return $wpdb->prefix . 'peepso_activities';
    }
}
