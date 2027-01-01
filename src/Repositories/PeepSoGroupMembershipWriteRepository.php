<?php
/**
 * Conditional writes to PeepSo's group membership rows: the F-272 requests
 * and invitations, the appointment of an owner where there is none, and the
 * staff doors (change a role, ban, lift a ban). And two writes to the community
 * itself: its name and description ({@see updateGroupText()}), and an empty
 * owner field ({@see clearOwnerField()}).
 *
 * ⚠ A deliberate, narrow exception to §C2 ("PeepSo owns the write path").
 * PeepSo's own API cannot express the F-272 transitions safely:
 *   - member_join() always INSERTs a FULL member, so "insert, then
 *     member_modify('pending_*')" leaves a full member behind whenever the
 *     second call fails — an approval bypass;
 *   - member_modify() / member_leave() write by (user, group) whatever the
 *     row's current status, so a read-then-write can overwrite a ban that
 *     landed in between (the F-266 class of bug).
 * Every statement here therefore names the status it expects in its WHERE
 * clause: the row changes only if it is still in that state, and the
 * affected-row count tells the caller whether it did. Callers (only
 * PeepSoGroupWriter) refresh PeepSo's member-count meta and fire PeepSo's
 * hooks afterwards, exactly as the AJAX layer would.
 *
 * ⚠ peepso_group_members has NO unique index on (gm_user_id, gm_group_id)
 * (PeepSo's install/activate.php: single-column indexes only), so the
 * NOT EXISTS insert below is atomic only against writers that serialize on
 * the same pair. PeepSoGroupWriter does: join(), leave(), every F-272 door
 * and the staff doors run under one per-(user, group) advisory lock
 * (PeepSoGroupWriter::memberLockKey). PeepSo's own UI doors do not take it;
 * BCC's headless frontend does not use them. Call these methods only from
 * inside that lock; the two writes to the community from inside the owner lock.
 *
 * Every method returns the affected-row count (0 or 1) or false when the
 * statement failed — a failure is never reported as "nothing to change".
 *
 * @package BCC\Core\Repositories
 */

declare(strict_types=1);

namespace BCC\Core\Repositories;

if (!defined('ABSPATH')) {
    exit;
}

final class PeepSoGroupMembershipWriteRepository
{
    private const TABLE_MEMBERS_SUFFIX = 'peepso_group_members';
    private const POST_TYPE            = 'peepso-group';

    /** The only statuses this repository may write or match, with PROMOTABLE. */
    private const PENDING  = ['pending_admin', 'pending_user'];
    private const MEMBER   = 'member';
    private const OWNER    = 'member_owner';
    /** What an owner becomes who hands the community over, as in PeepSo. */
    private const EX_OWNER = 'member_manager';

    /** Who can be made the owner: every active member who isn't. */
    private const PROMOTABLE = ['member_readonly', self::MEMBER, 'member_moderator', 'member_manager'];

    /** The roles staff can change, and the two they can give. */
    private const ROLES      = [self::MEMBER, 'member_moderator', 'member_manager'];
    private const GIVEN      = [self::MEMBER, 'member_manager'];

    private const BANNED     = 'banned';
    /** Who can be banned: everybody with a membership or a pending row, never the owner. */
    private const BANNABLE   = [...self::PROMOTABLE, ...self::PENDING];

    private static function table(): string
    {
        global $wpdb;
        return $wpdb->prefix . self::TABLE_MEMBERS_SUFFIX;
    }

    /**
     * Create a pending row only when the pair has NO row at all (any status,
     * banned included). 1 = created, 0 = a row already exists.
     */
    public static function insertPendingIfAbsent(int $userId, int $groupId, string $status, ?int $invitedBy): int|false
    {
        if ($userId <= 0 || $groupId <= 0 || !in_array($status, self::PENDING, true)) {
            return false;
        }
        global $wpdb;
        $table = self::table();

        // gm_invited_by_id stays NULL for a request (no inviter).
        $result = $wpdb->query($wpdb->prepare(
            "INSERT INTO {$table} (gm_user_id, gm_group_id, gm_user_status, gm_invited_by_id)
             SELECT %d, %d, %s, NULLIF(%d, 0)
               FROM DUAL
              WHERE NOT EXISTS (
                    SELECT 1 FROM {$table}
                     WHERE gm_user_id = %d AND gm_group_id = %d
              )",
            $userId,
            $groupId,
            $status,
            $invitedBy ?? 0,
            $userId,
            $groupId
        ));

        return self::affected($result);
    }

    /**
     * Pending → member, only while the row is still in $fromStatus.
     * gm_joined is reset to now: the member joined at approval/acceptance,
     * not when they asked (the column held the request time until here).
     */
    public static function promotePending(int $userId, int $groupId, string $fromStatus, ?int $acceptedBy): int|false
    {
        if ($userId <= 0 || $groupId <= 0 || !in_array($fromStatus, self::PENDING, true)) {
            return false;
        }
        global $wpdb;
        $table = self::table();

        $result = $wpdb->query($wpdb->prepare(
            "UPDATE {$table}
                SET gm_user_status    = %s,
                    gm_joined         = CURRENT_TIMESTAMP,
                    gm_accepted_by_id = NULLIF(%d, 0)
              WHERE gm_user_id = %d AND gm_group_id = %d AND gm_user_status = %s
              LIMIT 1",
            self::MEMBER,
            $acceptedBy ?? 0,
            $userId,
            $groupId,
            $fromStatus
        ));

        return self::affected($result);
    }

    /** Delete the pair's row only while it is still in $status (pending only). */
    public static function deletePending(int $userId, int $groupId, string $status): int|false
    {
        if ($userId <= 0 || $groupId <= 0 || !in_array($status, self::PENDING, true)) {
            return false;
        }
        global $wpdb;
        $table = self::table();

        $result = $wpdb->query($wpdb->prepare(
            "DELETE FROM {$table}
              WHERE gm_user_id = %d AND gm_group_id = %d AND gm_user_status = %s
              LIMIT 1",
            $userId,
            $groupId,
            $status
        ));

        return self::affected($result);
    }

    /**
     * Active member → owner, only while the row is still in $fromStatus and
     * the account exists. PeepSo's member_modify() writes whatever the status.
     */
    public static function promoteToOwner(int $userId, int $groupId, string $fromStatus): int|false
    {
        if ($userId <= 0 || $groupId <= 0 || !in_array($fromStatus, self::PROMOTABLE, true)) {
            return false;
        }
        global $wpdb;
        $table = self::table();

        return self::affected($wpdb->query($wpdb->prepare(
            "UPDATE {$table}
                SET gm_user_status = %s
              WHERE gm_user_id = %d AND gm_group_id = %d AND gm_user_status = %s
                AND EXISTS (SELECT 1 FROM {$wpdb->users} u WHERE u.ID = %d)",
            self::OWNER,
            $userId,
            $groupId,
            $fromStatus,
            $userId
        )));
    }

    /** Owner → helper, after somebody else became the owner. Only an owner row changes. */
    public static function demoteOwner(int $userId, int $groupId): int|false
    {
        return self::changeStatus($userId, $groupId, [self::OWNER], self::EX_OWNER);
    }

    /**
     * Owner → ordinary member, when the group is to have no owner for now.
     * PeepSo has no unique index, so a helper's row beside it goes the same
     * way. A ban, a read-only row and a request stay. Nothing changes once
     * the group's owner field names another account that exists.
     */
    public static function releaseOwner(int $userId, int $groupId): int|false
    {
        if ($userId <= 0 || $groupId <= 0) {
            return false;
        }
        global $wpdb;
        $table = self::table();

        return self::affected($wpdb->query($wpdb->prepare(
            "UPDATE {$table}
                SET gm_user_status = %s
              WHERE gm_user_id = %d AND gm_group_id = %d AND gm_user_status IN (%s, %s, %s)
                AND NOT EXISTS (
                    SELECT 1 FROM {$wpdb->posts} p
                      JOIN {$wpdb->users} u ON u.ID = p.post_author
                     WHERE p.ID = %d AND p.post_author <> %d
                )",
            self::MEMBER,
            $userId,
            $groupId,
            self::OWNER,
            'member_manager',
            'member_moderator',
            $groupId,
            $userId
        )));
    }

    /**
     * The other half of releaseOwner(): empty the group's owner field
     * (post_author), only while it still names this member. No save hook
     * runs. The caller cleans the post cache.
     */
    public static function clearOwnerField(int $userId, int $groupId): int|false
    {
        if ($userId <= 0 || $groupId <= 0) {
            return false;
        }
        global $wpdb;

        return self::affected($wpdb->query($wpdb->prepare(
            "UPDATE {$wpdb->posts}
                SET post_author = 0
              WHERE ID = %d AND post_author = %d AND post_type = %s",
            $groupId,
            $userId,
            self::POST_TYPE
        )));
    }

    /**
     * Delete an owner row whose account does not exist, checked by the
     * statement itself. Number 0 is such a row too: it never is an account.
     */
    public static function deleteOwnerRowOfGoneAccount(int $userId, int $groupId): int|false
    {
        if ($userId < 0 || $groupId <= 0) {
            return false;
        }
        global $wpdb;
        $table = self::table();

        return self::affected($wpdb->query($wpdb->prepare(
            "DELETE FROM {$table}
              WHERE gm_user_id = %d AND gm_group_id = %d AND gm_user_status = %s
                AND NOT EXISTS (SELECT 1 FROM {$wpdb->users} u WHERE u.ID = %d)",
            $userId,
            $groupId,
            self::OWNER,
            $userId
        )));
    }

    /**
     * Give a member or helper the role $role. Only a row that holds another of
     * ROLES changes, so an owner, a banned, a muted and a pending row never do.
     *
     * Every such row of the pair changes, not one: a pair can have two rows,
     * and a helper's row that stayed behind would keep its powers.
     */
    public static function changeRole(int $userId, int $groupId, string $role): int|false
    {
        if (!in_array($role, self::GIVEN, true)) {
            return false;
        }

        return self::changeStatus($userId, $groupId, array_values(array_diff(self::ROLES, [$role])), $role);
    }

    /** Ban: every row of the pair in BANNABLE becomes `banned`. An owner row never does. */
    public static function ban(int $userId, int $groupId): int|false
    {
        return self::changeStatus($userId, $groupId, self::BANNABLE, self::BANNED);
    }

    /** Delete the pair's `banned` rows, and no other. */
    public static function deleteBan(int $userId, int $groupId): int|false
    {
        if ($userId <= 0 || $groupId <= 0) {
            return false;
        }
        global $wpdb;
        $table = self::table();

        return self::affected($wpdb->query($wpdb->prepare(
            "DELETE FROM {$table}
              WHERE gm_user_id = %d AND gm_group_id = %d AND gm_user_status = %s",
            $userId,
            $groupId,
            self::BANNED
        )));
    }

    /** @param list<string> $from the states a row must be in to change */
    private static function changeStatus(int $userId, int $groupId, array $from, string $to): int|false
    {
        if ($userId <= 0 || $groupId <= 0) {
            return false;
        }
        global $wpdb;
        $table = self::table();
        $marks = implode(', ', array_fill(0, count($from), '%s'));

        return self::affected($wpdb->query($wpdb->prepare(
            "UPDATE {$table}
                SET gm_user_status = %s
              WHERE gm_user_id = %d AND gm_group_id = %d AND gm_user_status IN ({$marks})",
            $to,
            $userId,
            $groupId,
            ...$from
        )));
    }

    /**
     * Store a community's name and/or description (null = leave it) and the
     * "modified" time. No other field of the post is named, so the owner and
     * the status stay what they are at that moment. Plain text, after
     * WordPress's save filters. The caller cleans the post cache.
     */
    public static function updateGroupText(int $groupId, ?string $name, ?string $description): int|false
    {
        $set = array_filter(['post_title' => $name, 'post_content' => $description], static fn (?string $text): bool => $text !== null);
        if ($groupId <= 0 || $set === []) {
            return false;
        }
        $set += ['post_modified' => current_time('mysql'), 'post_modified_gmt' => current_time('mysql', true)];
        $columns = implode(', ', array_map(static fn (string $column): string => $column . ' = %s', array_keys($set)));
        global $wpdb;

        return self::affected($wpdb->query($wpdb->prepare(
            "UPDATE {$wpdb->posts}
                SET {$columns}
              WHERE ID = %d AND post_type = %s AND post_status <> 'trash'",
            ...[...array_values($set), $groupId, self::POST_TYPE]
        )));
    }

    /** query() result → 0/1, or false on a failed statement. */
    private static function affected(mixed $result): int|false
    {
        global $wpdb;
        if ($result === false || (string) $wpdb->last_error !== '') {
            return false;
        }
        return (int) $result > 0 ? 1 : 0;
    }
}
