<?php
/**
 * The SQL behind {@see \BCC\Core\PeepSo\PeepSoMemberEraser}: what PeepSo's tables hold about ONE
 * member whose account is gone.
 *
 * Works on table names, never on PeepSo's classes, so it also runs in WP-CLI, where PeepSo does not
 * boot. A table that does not exist (its add-on was never installed) holds nothing: that is success.
 *
 * Every write answers the affected rows, or false when it failed. Every read answers null when it
 * failed. A failure is never reported as "nothing there".
 *
 * ⚠ An id of 0 or less is refused everywhere, and an empty id list does nothing. Author 0 and
 * participant 0 MEAN "deleted member", pages can have author 0 on purpose, and `act_repost_id` = 0
 * is every post that is not a repost: a statement built with 0 would hit all of them.
 *
 * ⚠ `act_owner_id` is the member whose WALL a row is on, not who wrote it: PeepSo copies the post
 * owner's id onto every comment under the post. Rows are therefore found through the post's author.
 *
 * @package BCC\Core\Repositories
 */

declare(strict_types=1);

namespace BCC\Core\Repositories;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * @phpstan-type ThreadRow array{key: int, root: int, is_group: bool}
 * @phpstan-type ActivityRef array{act_id: int, post_id: int}
 */
final class PeepSoMemberErasureRepository
{
    use ProbesReads;

    public const TYPE_POST    = 'peepso-post';
    public const TYPE_COMMENT = 'peepso-comment';
    public const TYPE_MESSAGE = 'peepso-message';
    /** PeepSo's own spelling: the column is too short for the last letter. */
    public const TYPE_NOTICE  = 'peepso-message-notic';

    public const GROUPS = 'groups';
    public const PAGES  = 'pages';

    /** PeepSo's module numbers (PeepSoActivity, PeepSoSharePhotos, PeepSoMessagesPlugin). */
    private const MODULE_ACTIVITY = 1;
    private const MODULE_PHOTOS   = 4;
    private const MODULE_MESSAGES = 6;

    /**
     * Rows that go as a whole, by the column that names the member.
     *
     * Not here on purpose: `last_user_id` in the two queues. It is how far the queue got, so it can
     * name anyone, and deleting by it would drop what is still owed to other members.
     *
     * @var list<array{0: string, 1: string}>
     */
    public const OWN_ROWS = [
        ['peepso_likes', 'like_user_id'],
        ['peepso_reactions', 'reaction_user_id'],
        ['peepso_notifications', 'not_user_id'],
        ['peepso_notifications', 'not_from_user_id'],
        ['peepso_superq_notifications', 'from_id'],
        ['peepso_superq_notifications', 'actor_id'],
        ['peepso_notifications_queue_log', 'user_id'],
        ['peepso_superq_mail', 'from_id'],
        ['peepso_superq_mail', 'actor_id'],
        ['peepso_mail_queue', 'mail_user_id'],
        ['peepso_app_push', 'user'],
        ['peepso_blocks', 'blk_user_id'],
        ['peepso_blocks', 'blk_blocked_id'],
        ['peepso_user_followers', 'uf_active_user_id'],
        ['peepso_user_followers', 'uf_passive_user_id'],
        ['peepso_friends', 'fnd_user_id'],
        ['peepso_friends', 'fnd_friend_id'],
        ['peepso_friends_cache', 'user_id'],
        ['peepso_friends_cache', 'friend_id'],
        ['peepso_friend_requests', 'freq_user_id'],
        ['peepso_friend_requests', 'freq_friend_id'],
        ['peepso_user_autofriends', 'af_user_id'],
        ['peepso_group_followers', 'gf_user_id'],
        ['peepso_page_followers', 'pf_user_id'],
        ['peepso_activity_views', 'user_id'],
        ['peepso_activity_read', 'user_id'],
        ['peepso_activity_followers', 'user_id'],
        ['peepso_saved_posts', 'user_id'],
        ['peepso_revisions', 'user_id'],
        ['peepso_polls_user_answers', 'pu_user_id'],
        ['peepso_report', 'rep_user_id'],
        ['peepso_message_recipients', 'mrec_user_id'],
        ['peepso_gdpr_request_data', 'request_user_id'],
        ['peepso_users', 'usr_id'],
    ];

    /** Rows of any member that hang on an erased post, by its activity id. */
    private const BY_ACTIVITY = [
        ['peepso_activity_ranking', 'rank_act_id'],
        ['peepso_activity_views', 'act_id'],
        ['peepso_activity_read', 'act_id'],
        ['peepso_reactions', 'reaction_act_id'],
        ['peepso_notifications', 'not_act_id'],
    ];

    /** Rows of any member that hang on an erased post, by its post id. */
    private const BY_POST = [
        ['peepso_activity_followers', 'post_id'],
        ['peepso_saved_posts', 'post_id'],
        ['peepso_revisions', 'post_id'],
        ['peepso_polls_user_answers', 'pu_poll_id'],
    ];

    /** @var array<string, array{table: string, id: string, user: string, status: string, type: string, meta: string}> */
    private const MEMBERSHIPS = [
        self::GROUPS => [
            'table' => 'peepso_group_members', 'id' => 'gm_group_id', 'user' => 'gm_user_id',
            'status' => 'gm_user_status', 'type' => 'peepso-group', 'meta' => 'peepso_group_',
        ],
        self::PAGES => [
            'table' => 'peepso_page_members', 'id' => 'pm_page_id', 'user' => 'pm_user_id',
            'status' => 'pm_user_status', 'type' => 'peepso-page', 'meta' => 'peepso_page_',
        ],
    ];

    // ── Posts and comments ───────────────────────────────────────────────

    /**
     * What a member wrote, whatever its status (a draft and a trashed post hold text too).
     *
     * @param list<string> $types
     * @return list<int>|null
     */
    public static function postIdsBy(int $userId, array $types, int $limit): ?array
    {
        if ($userId <= 0 || $types === []) {
            return [];
        }
        global $wpdb;

        return self::ids($wpdb->prepare(
            "SELECT ID AS id FROM {$wpdb->posts}
              WHERE post_author = %d AND post_type IN (" . self::marks($types, '%s') . ')
              ORDER BY ID DESC LIMIT %d',
            $userId,
            ...[...$types, max(1, $limit)]
        ));
    }

    /**
     * Which of these posts still exist.
     *
     * @param list<int> $postIds
     * @return list<int>|null
     */
    public static function existingPosts(array $postIds): ?array
    {
        $postIds = self::positive($postIds);
        if ($postIds === []) {
            return [];
        }
        global $wpdb;

        return self::ids($wpdb->prepare(
            "SELECT ID AS id FROM {$wpdb->posts} WHERE ID IN (" . self::marks($postIds) . ') LIMIT %d',
            ...[...$postIds, count($postIds)]
        ));
    }

    /**
     * The activity rows behind a member's own posts and comments.
     *
     * ⚠ A photo's activity row carries the PHOTO's id in the same column. So a photo row counts only
     * when it is on this member's own wall: there it is theirs either way.
     *
     * @param list<int> $postIds
     * @return list<ActivityRef>|null
     */
    public static function activitiesOf(array $postIds, int $userId): ?array
    {
        $postIds = self::positive($postIds);
        if ($postIds === [] || $userId <= 0) {
            return [];
        }
        $table = self::table('peepso_activities');
        if ($table === null || $table === '') {
            return $table === null ? null : [];
        }
        global $wpdb;

        return self::activityRefs($wpdb->prepare(
            "SELECT act_id, act_external_id AS post_id FROM {$table}
              WHERE act_external_id IN (" . self::marks($postIds) . ')
                AND (act_module_id <> %d OR act_owner_id = %d)',
            ...[...$postIds, self::MODULE_PHOTOS, $userId]
        ));
    }

    /**
     * Reposts of these posts, by anyone, that have no words of their own. PeepSo stores empty
     * content only for those, so a quote is never in the answer.
     *
     * @param list<int> $actIds
     * @return list<ActivityRef>|null
     */
    public static function plainRepostsOf(array $actIds, int $limit): ?array
    {
        $actIds = self::positive($actIds);
        if ($actIds === []) {
            return [];
        }
        $table = self::table('peepso_activities');
        if ($table === null || $table === '') {
            return $table === null ? null : [];
        }
        global $wpdb;

        return self::activityRefs($wpdb->prepare(
            "SELECT a.act_id, p.ID AS post_id FROM {$table} a
              INNER JOIN {$wpdb->posts} p ON p.ID = a.act_external_id
              WHERE a.act_repost_id IN (" . self::marks($actIds) . ")
                AND a.act_module_id <> %d AND p.post_type = %s AND p.post_content = ''
              ORDER BY a.act_id LIMIT %d",
            ...[...$actIds, self::MODULE_PHOTOS, self::TYPE_POST, max(1, $limit)]
        ));
    }

    /**
     * Empty what an activity row says beyond its ids: the IP address, a link and its title, a photo
     * text. Done before the post goes, so an interrupted run can never leave them behind in a row
     * that nothing points to any more.
     *
     * @param list<int> $actIds
     */
    public static function blankActivities(array $actIds): int|false
    {
        return self::onActivities(
            $actIds,
            "UPDATE %s SET act_ip = '', act_link = NULL, act_link_title = NULL, act_description = NULL"
        );
    }

    /** @param list<int> $actIds */
    public static function deleteActivities(array $actIds): int|false
    {
        return self::onActivities($actIds, 'DELETE FROM %s');
    }

    /**
     * Everyone's rows that hang on erased posts: views, reactions, notifications, saved posts.
     *
     * @param list<int> $actIds
     * @param list<int> $postIds
     */
    public static function deleteAttachedRows(array $actIds, array $postIds): bool
    {
        $ok      = true;
        $postIds = self::positive($postIds);
        foreach (self::BY_ACTIVITY as [$suffix, $column]) {
            $ok = self::deleteWhereIn($suffix, $column, $actIds) !== false && $ok;
        }
        foreach (self::BY_POST as [$suffix, $column]) {
            $ok = self::deleteWhereIn($suffix, $column, $postIds) !== false && $ok;
        }
        // These three say which kind of id they hold. Only the kind that is a post or a comment: the
        // same number can also be a photo's.
        foreach (
            [
                ['peepso_likes', 'like_external_id', 'like_module_id'],
                ['peepso_report', 'rep_external_id', 'rep_module_id'],
                ['peepso_notifications', 'not_external_id', 'not_module_id'],
            ] as [$suffix, $column, $module]
        ) {
            $ok = self::deleteWhereIn($suffix, $column, $postIds, " AND {$module} = " . self::MODULE_ACTIVITY) !== false && $ok;
        }

        return $ok;
    }

    // ── Private messages ─────────────────────────────────────────────────

    /**
     * Erase the text of messages and who wrote them. The empty row stays, so the other member's
     * thread holds together. `post_name` goes too: WordPress makes it from the title, which holds
     * text. One statement, so a message is never left half done.
     *
     * @param list<int> $messageIds
     */
    public static function blankMessages(array $messageIds, int $userId): int|false
    {
        $messageIds = self::positive($messageIds);
        if ($messageIds === [] || $userId <= 0) {
            return 0;
        }
        global $wpdb;

        return self::write($wpdb->prepare(
            "UPDATE {$wpdb->posts}
                SET post_content = '', post_title = '', post_excerpt = '', post_name = '',
                    post_content_filtered = '', post_author = 0
              WHERE ID IN (" . self::marks($messageIds) . ') AND post_author = %d AND post_type = %s',
            ...[...$messageIds, $userId, self::TYPE_MESSAGE]
        ));
    }

    /** @param list<int> $postIds */
    public static function deletePostMeta(array $postIds): int|false
    {
        $postIds = self::positive($postIds);
        if ($postIds === []) {
            return 0;
        }
        global $wpdb;

        return self::write($wpdb->prepare(
            "DELETE FROM {$wpdb->postmeta} WHERE post_id IN (" . self::marks($postIds) . ')',
            ...$postIds
        ));
    }

    /**
     * The activity rows of messages. They hold the sender's IP address, and no message read uses them.
     *
     * @param list<int> $messageIds
     */
    public static function deleteMessageActivities(array $messageIds): int|false
    {
        return self::deleteWhereIn(
            'peepso_activities',
            'act_external_id',
            $messageIds,
            ' AND act_module_id = ' . self::MODULE_MESSAGES
        );
    }

    /** @param list<int> $messageIds */
    public static function deleteInboxRowsOf(array $messageIds): int|false
    {
        return self::deleteWhereIn('peepso_message_recipients', 'mrec_msg_id', $messageIds);
    }

    /** @return list<ThreadRow>|null */
    public static function threadsOf(int $userId, int $limit): ?array
    {
        if ($userId <= 0) {
            return [];
        }
        $table = self::table('peepso_message_participants');
        if ($table === null || $table === '') {
            return $table === null ? null : [];
        }
        global $wpdb;
        $rows = self::trustedRowsAssoc($wpdb->prepare(
            "SELECT mpart_key, mpart_msg_id, mpart_is_group FROM {$table}
              WHERE mpart_user_id = %d ORDER BY mpart_key LIMIT %d",
            $userId,
            max(1, $limit)
        ));
        if ($rows === null) {
            return null;
        }

        return array_map(static fn (array $row): array => [
            'key'      => self::int($row['mpart_key'] ?? 0),
            'root'     => self::int($row['mpart_msg_id'] ?? 0),
            'is_group' => self::int($row['mpart_is_group'] ?? 0) === 1,
        ], $rows);
    }

    /**
     * The threads in which someone ELSE still has an account. It counts accounts, not rows, so a
     * member deleted earlier does not keep a thread alive.
     *
     * @param list<int> $rootIds
     * @return list<int>|null
     */
    public static function threadsWithSomeoneElse(array $rootIds, int $userId): ?array
    {
        $rootIds = self::positive($rootIds);
        if ($rootIds === [] || $userId <= 0) {
            return [];
        }
        $table = self::table('peepso_message_participants');
        if ($table === null || $table === '') {
            return $table === null ? null : [];
        }
        global $wpdb;

        return self::ids($wpdb->prepare(
            "SELECT DISTINCT mp.mpart_msg_id AS id FROM {$table} mp
              INNER JOIN {$wpdb->users} u ON u.ID = mp.mpart_user_id
              WHERE mp.mpart_msg_id IN (" . self::marks($rootIds) . ') AND mp.mpart_user_id <> %d',
            ...[...$rootIds, $userId]
        ));
    }

    /**
     * Every message and notice of a thread, newest first, so its first message (the thread itself)
     * comes last.
     *
     * @return list<int>|null
     */
    public static function threadPostIds(int $rootId, int $limit): ?array
    {
        if ($rootId <= 0) {
            return [];
        }
        global $wpdb;

        return self::ids($wpdb->prepare(
            "SELECT ID AS id FROM {$wpdb->posts}
              WHERE (ID = %d OR post_parent = %d) AND post_type IN (%s, %s)
              ORDER BY ID DESC LIMIT %d",
            $rootId,
            $rootId,
            self::TYPE_MESSAGE,
            self::TYPE_NOTICE,
            max(1, $limit)
        ));
    }

    public static function deleteThreadParticipants(int $rootId): int|false
    {
        return self::deleteWhereIn('peepso_message_participants', 'mpart_msg_id', [$rootId]);
    }

    /**
     * Take the member out of threads: the row becomes participant 0 in a one-to-one thread, so the
     * other member still sees a conversation, and goes in a group.
     *
     * @param list<int> $keys
     */
    public static function leaveThreads(array $keys, bool $group): int|false
    {
        if ($group) {
            return self::deleteWhereIn('peepso_message_participants', 'mpart_key', $keys);
        }
        $keys = self::positive($keys);
        if ($keys === []) {
            return 0;
        }
        $table = self::table('peepso_message_participants');
        if ($table === null || $table === '') {
            return $table === null ? false : 0;
        }
        global $wpdb;

        return self::write($wpdb->prepare(
            "UPDATE {$table} SET mpart_user_id = 0 WHERE mpart_key IN (" . self::marks($keys) . ')',
            ...$keys
        ));
    }

    // ── Photos ───────────────────────────────────────────────────────────

    /** @return list<int>|null */
    public static function photoIdsOf(int $userId, int $limit): ?array
    {
        if ($userId <= 0) {
            return [];
        }
        $table = self::table('peepso_photos');
        if ($table === null || $table === '') {
            return $table === null ? null : [];
        }
        global $wpdb;

        return self::ids($wpdb->prepare(
            "SELECT pho_id AS id FROM {$table} WHERE pho_owner_id = %d ORDER BY pho_id LIMIT %d",
            $userId,
            max(1, $limit)
        ));
    }

    /**
     * The activity rows of a member's photos (the photo's own row, which can hold a text).
     *
     * @param list<int> $photoIds
     * @return list<int>|null
     */
    public static function photoActivityIds(array $photoIds, int $userId): ?array
    {
        $photoIds = self::positive($photoIds);
        if ($photoIds === [] || $userId <= 0) {
            return [];
        }
        $table = self::table('peepso_activities');
        if ($table === null || $table === '') {
            return $table === null ? null : [];
        }
        global $wpdb;

        return self::ids($wpdb->prepare(
            "SELECT act_id AS id FROM {$table}
              WHERE act_external_id IN (" . self::marks($photoIds) . ')
                AND act_module_id = %d AND act_owner_id = %d',
            ...[...$photoIds, self::MODULE_PHOTOS, $userId]
        ));
    }

    /** @param list<int> $photoIds */
    public static function deletePhotos(array $photoIds): int|false
    {
        return self::deleteWhereIn('peepso_photos', 'pho_id', $photoIds);
    }

    public static function deleteAlbumsOf(int $userId): int|false
    {
        return self::deleteWhereIn('peepso_photos_album', 'pho_owner_id', [$userId]);
    }

    // ── Communities and pages ────────────────────────────────────────────

    /**
     * What the member still owns by its owner field.
     *
     * @param self::GROUPS|self::PAGES $kind
     * @return list<int>|null
     */
    public static function ownedIds(string $kind, int $userId, int $limit): ?array
    {
        return self::postIdsBy($userId, [self::MEMBERSHIPS[$kind]['type']], $limit);
    }

    /**
     * Leave these communities or pages without an owner. They and their members stay.
     *
     * @param self::GROUPS|self::PAGES $kind
     * @param list<int> $ids
     */
    public static function clearOwner(string $kind, array $ids, int $userId): int|false
    {
        $ids = self::positive($ids);
        if ($ids === [] || $userId <= 0) {
            return 0;
        }
        global $wpdb;

        return self::write($wpdb->prepare(
            "UPDATE {$wpdb->posts} SET post_author = 0
              WHERE ID IN (" . self::marks($ids) . ') AND post_author = %d AND post_type = %s',
            ...[...$ids, $userId, self::MEMBERSHIPS[$kind]['type']]
        ));
    }

    /**
     * Where the member has a membership row of any status, with that status.
     *
     * @param self::GROUPS|self::PAGES $kind
     * @return list<array{id: int, status: string}>|null
     */
    public static function membershipsOf(string $kind, int $userId, int $limit): ?array
    {
        if ($userId <= 0) {
            return [];
        }
        $m     = self::MEMBERSHIPS[$kind];
        $table = self::table($m['table']);
        if ($table === null || $table === '') {
            return $table === null ? null : [];
        }
        global $wpdb;
        $rows = self::trustedRowsAssoc($wpdb->prepare(
            "SELECT DISTINCT {$m['id']} AS id, {$m['status']} AS status FROM {$table}
              WHERE {$m['user']} = %d ORDER BY {$m['id']} LIMIT %d",
            $userId,
            max(1, $limit)
        ));
        if ($rows === null) {
            return null;
        }

        return array_map(static fn (array $row): array => [
            'id'     => self::int($row['id'] ?? 0),
            'status' => is_scalar($row['status'] ?? null) ? (string) $row['status'] : '',
        ], $rows);
    }

    /**
     * How many members there are WITHOUT this one, counted the way PeepSo counts, and the post-meta
     * key PeepSo keeps that number in. `$status` '' counts the active members.
     *
     * @param self::GROUPS|self::PAGES $kind
     * @return array{key: string, count: int}|null
     */
    public static function countWithout(string $kind, int $id, int $userId, string $status): ?array
    {
        $m     = self::MEMBERSHIPS[$kind];
        $table = self::table($m['table']);
        $users = self::table('peepso_users');
        if ($id <= 0 || $userId <= 0 || !is_string($table) || $table === '' || !is_string($users) || $users === '') {
            return null;
        }
        global $wpdb;
        $match = $status === '' ? "LIKE 'member%%'" : '= %s';
        $args  = $status === '' ? [$id, $userId] : [$id, $userId, $status];
        $rows  = self::trustedRowsAssoc($wpdb->prepare(
            "SELECT COUNT(m.{$m['user']}) AS n FROM {$table} m
              INNER JOIN {$users} u ON u.usr_id = m.{$m['user']}
              WHERE m.{$m['id']} = %d AND m.{$m['user']} <> %d
                AND u.usr_role NOT IN ('register', 'ban', 'verified')
                AND m.{$m['status']} {$match}",
            ...$args
        ));
        if ($rows === null) {
            return null;
        }

        return [
            'key'   => $m['meta'] . ($status === '' ? '' : $status . '_') . 'members_count',
            'count' => self::int($rows[0]['n'] ?? 0),
        ];
    }

    /**
     * @param self::GROUPS|self::PAGES $kind
     * @param list<int> $ids
     */
    public static function deleteMemberships(string $kind, array $ids, int $userId): int|false
    {
        if ($userId <= 0) {
            return 0;
        }
        $m = self::MEMBERSHIPS[$kind];

        return self::deleteWhereIn($m['table'], $m['id'], $ids, " AND {$m['user']} = " . $userId);
    }

    // ── Everything that goes as a whole ──────────────────────────────────

    public static function deleteOwnRows(string $suffix, string $column, int $userId): int|false
    {
        return self::deleteWhereIn($suffix, $column, [$userId]);
    }

    /**
     * Failed sign-ins are kept by the name that was typed, not by a member id.
     *
     * @param list<string> $names
     */
    public static function deleteFailedSignIns(array $names): int|false
    {
        $names = array_values(array_filter(array_map('trim', $names), static fn (string $name): bool => $name !== ''));
        if ($names === []) {
            return 0;
        }
        $table = self::table('peepso_login_failed_attempts_logs');
        if ($table === null || $table === '') {
            return $table === null ? false : 0;
        }
        global $wpdb;

        return self::write($wpdb->prepare(
            "DELETE FROM {$table} WHERE attempts_username IN (" . self::marks($names, '%s') . ')',
            ...$names
        ));
    }

    // ── Shared parts ─────────────────────────────────────────────────────

    /** The full table name, '' when there is no such table, null when that could not be read. */
    private static function table(string $suffix): ?string
    {
        global $wpdb;
        $name = $wpdb->prefix . $suffix;
        $rows = self::trustedRows($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($name)));
        if ($rows === null) {
            return null;
        }

        return $rows === [] ? '' : $name;
    }

    /** @param list<int> $ids */
    private static function deleteWhereIn(string $suffix, string $column, array $ids, string $and = ''): int|false
    {
        $ids = self::positive($ids);
        if ($ids === []) {
            return 0;
        }
        $table = self::table($suffix);
        if ($table === null || $table === '') {
            return $table === null ? false : 0;
        }
        global $wpdb;

        // The column is quoted because one of them is called `user`.
        return self::write($wpdb->prepare(
            "DELETE FROM {$table} WHERE `{$column}` IN (" . self::marks($ids) . "){$and}",
            ...$ids
        ));
    }

    /**
     * @param list<int> $actIds
     * @param string    $statement with %s where the table name goes
     */
    private static function onActivities(array $actIds, string $statement): int|false
    {
        $actIds = self::positive($actIds);
        if ($actIds === []) {
            return 0;
        }
        $table = self::table('peepso_activities');
        if ($table === null || $table === '') {
            return $table === null ? false : 0;
        }
        global $wpdb;

        return self::write($wpdb->prepare(
            str_replace('%s', $table, $statement) . ' WHERE act_id IN (' . self::marks($actIds) . ')',
            ...$actIds
        ));
    }

    /** The affected rows, or false. wpdb can also fail without returning false. */
    private static function write(string $sql): int|false
    {
        global $wpdb;
        self::clearLastError();
        $done = $wpdb->query($sql);

        return is_int($done) && !self::lastReadFailed() ? $done : false;
    }

    /** @return list<int>|null */
    private static function ids(string $sql): ?array
    {
        $rows = self::trustedRowsAssoc($sql);
        if ($rows === null) {
            return null;
        }

        return self::positive(array_map(static fn (array $row): int => self::int($row['id'] ?? 0), $rows));
    }

    /** @return list<ActivityRef>|null */
    private static function activityRefs(string $sql): ?array
    {
        $rows = self::trustedRowsAssoc($sql);
        if ($rows === null) {
            return null;
        }

        return array_map(static fn (array $row): array => [
            'act_id'  => self::int($row['act_id'] ?? 0),
            'post_id' => self::int($row['post_id'] ?? 0),
        ], $rows);
    }

    /**
     * @param array<int> $ids
     * @return list<int>
     */
    private static function positive(array $ids): array
    {
        return array_values(array_unique(array_filter($ids, static fn (int $id): bool => $id > 0)));
    }

    /** @param non-empty-list<int|string> $values */
    private static function marks(array $values, string $mark = '%d'): string
    {
        return implode(',', array_fill(0, count($values), $mark));
    }

    private static function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }
}
