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
 * ⚠ One column can hold numbers of different things: a photo and a post have their own numbering, and
 * a member, a community and a post can all be number 41. A statement on such a column also asks what
 * the number means, and when a row cannot tell, the row stays.
 *
 * ⚠ `act_owner_id` is the member whose WALL a row is on, not who wrote it: PeepSo copies the post
 * owner's id onto every comment under the post. Rows are therefore found through the post's author.
 *
 * @package BCC\Core\Repositories
 */

declare(strict_types=1);

namespace BCC\Core\Repositories;

use BCC\Core\Feed\FeedItemNormalizer;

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

    /** What a member's own delete gives a post or comment. */
    private const STATUS_HIDDEN = 'trash';

    public const GROUPS = 'groups';
    public const PAGES  = 'pages';

    /** PeepSo's module numbers (PeepSo, PeepSoSharePhotos, PeepSoMessagesPlugin). */
    private const MODULE_PROFILE  = 0;
    /** The number beside it is a photo's OR a photo post's. */
    private const MODULE_PHOTOS   = 4;
    private const MODULE_MESSAGES = 6;

    /** bcc-trust marks an article with this, drafts too. ⚠ Only this value: a page's photo post has the key too. */
    private const META_MODULE  = '_bcc_activity_module';
    private const META_ARTICLE = 'blog';

    /**
     * The modules whose number is always a post's: posts and comments (1), communities (8), pages (9),
     * polls (30), post backgrounds (111), blog posts (6661) and bcc-trust's own (200 to 209). Not 0:
     * bcc-trust's oldest rows have it, with numbers of other tables.
     */
    private const POST_MODULES = '1, 8, 9, 30, 111, 200, 201, 202, 203, 204, 205, 206, 207, 208, 209, 6661';

    /**
     * Rows that go as a whole, by the column that names the member.
     *
     * Not here on purpose: `last_user_id` in the two queues. It is how far the queue got, so it can
     * name anyone, and deleting by it would drop what is still owed to other members. Nor
     * `pho_owner_id` of an album, which can be a community's number ({@see deleteAlbumsOf()}).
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
        ['peepso_search_ranking', 'user_id'],
        ['peepso_users', 'usr_id'],
    ];

    /** Rows of any member that hang on an erased post, by its activity id. */
    private const BY_ACTIVITY = [
        ['peepso_activity_ranking', 'rank_act_id'],
        ['peepso_activity_views', 'act_id'],
        ['peepso_activity_read', 'act_id'],
        ['peepso_reactions', 'reaction_act_id'],
        ['peepso_notifications', 'not_act_id'],
        ['peepso_saved_posts', 'post_id'], // It says post, but PeepSo stores the activity id.
    ];

    /** Rows of any member that hang on an erased post, by its post id. */
    private const BY_POST = [
        ['peepso_revisions', 'post_id'],
        ['peepso_polls_user_answers', 'pu_poll_id'],
    ];

    /** Rows of any member on a thing of any kind, with the column that says which kind. */
    private const BY_MODULE = [
        ['peepso_likes', 'like_external_id', 'like_module_id'],
        ['peepso_report', 'rep_external_id', 'rep_module_id'],
        ['peepso_notifications', 'not_external_id', 'not_module_id'],
    ];

    public const TEXTS_OF_POSTS = 'posts';
    /** Texts as JSON: {@see META_WITH_TEXT}. */
    public const TEXTS_OF_META  = 'postmeta';

    /**
     * Where a mention can stand: the table, its key, the columns that hold a text, and the column with
     * the post's number if there is one. Posts of every type (WordPress keeps old versions as posts), an
     * article's extra fields, the text on a photo, and PeepSo's history of edits.
     *
     * @var array<string, array{0: string, 1: list<string>, 2: string|null}>
     */
    public const TEXTS = [
        self::TEXTS_OF_POSTS => ['ID', ['post_title', 'post_content', 'post_excerpt'], 'ID'],
        self::TEXTS_OF_META  => ['meta_id', ['meta_value'], 'post_id'],
        'peepso_activities'  => ['act_id', ['act_description'], null],
        'peepso_revisions'   => ['id', ['content_before', 'content_after'], null],
    ];

    /**
     * The extra fields of an article in which its author writes freely (bcc-trust, PostsService): the
     * disclosure note and the sources. Its category, tags and tickers can't hold a mention.
     */
    private const META_WITH_TEXT = ['_bcc_blog_disclosure', '_bcc_blog_sources'];

    /** PeepSo's own rendered copy of a post's text, with the names in it and without a number. */
    private const META_RENDERED = 'peepso_human_friendly';

    /** @var array<string, array{table: string, id: string, user: string, status: string, type: string, meta: string, by: list<string>}> */
    private const MEMBERSHIPS = [
        self::GROUPS => [
            'table' => 'peepso_group_members', 'id' => 'gm_group_id', 'user' => 'gm_user_id',
            'status' => 'gm_user_status', 'type' => 'peepso-group', 'meta' => 'peepso_group_',
            'by' => ['gm_invited_by_id', 'gm_accepted_by_id'],
        ],
        self::PAGES => [
            'table' => 'peepso_page_members', 'id' => 'pm_page_id', 'user' => 'pm_user_id',
            'status' => 'pm_user_status', 'type' => 'peepso-page', 'meta' => 'peepso_page_',
            'by' => ['pm_invited_by_id', 'pm_accepted_by_id'],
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
     * Their posts and comments that are not hidden yet, drafts and posts waiting for approval too.
     *
     * @return list<int>|null
     */
    public static function visiblePostIdsBy(int $userId, int $limit): ?array
    {
        if ($userId <= 0) {
            return [];
        }
        global $wpdb;

        return self::ids($wpdb->prepare(
            "SELECT ID AS id FROM {$wpdb->posts}
              WHERE post_author = %d AND post_type IN (%s, %s) AND post_status <> %s
              ORDER BY ID DESC LIMIT %d",
            $userId,
            self::TYPE_POST,
            self::TYPE_COMMENT,
            self::STATUS_HIDDEN,
            max(1, $limit)
        ));
    }

    /**
     * Hide these posts. The author is asked again, so only this member's can change.
     *
     * @param list<int> $postIds
     */
    public static function hidePosts(array $postIds, int $userId): int|false
    {
        $postIds = self::positive($postIds);
        if ($postIds === [] || $userId <= 0) {
            return 0;
        }
        global $wpdb;

        return self::write($wpdb->prepare(
            "UPDATE {$wpdb->posts} SET post_status = %s
              WHERE ID IN (" . self::marks($postIds) . ') AND post_author = %d AND post_type IN (%s, %s)',
            ...[self::STATUS_HIDDEN, ...$postIds, $userId, self::TYPE_POST, self::TYPE_COMMENT]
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
     * ⚠ A photo's activity row carries the PHOTO's id in the same column, so a row of the photo module
     * counts only when no other member has a photo with that number, or when it is the post's row of
     * the two: PeepSo writes `act_description` as '' or a text for a photo and leaves it NULL for a
     * post. A later edit can change either, so it only counts when the other row has the opposite.
     * The wall does not help: PeepSo puts the wall's owner on it, whoever posted. A row of a module we
     * do not know counts only on the member's own wall.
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
        $table  = self::table('peepso_activities');
        $photos = self::table('peepso_photos');
        if ($table === null || $photos === null || $table === '') {
            return $table === '' ? [] : null;
        }
        $noPhoto = self::unlessPhoto($photos, 'a.act_external_id', $userId);
        global $wpdb;

        return self::activityRefs($wpdb->prepare(
            "SELECT a.act_id, a.act_external_id AS post_id FROM {$table} a
              WHERE a.act_external_id IN (" . self::marks($postIds) . ')
                AND (a.act_module_id IN (' . self::POST_MODULES . ")
                  OR (a.act_module_id <> %d AND a.act_owner_id = %d)
                  OR (a.act_module_id = %d{$noPhoto})
                  OR (a.act_module_id = %d AND a.act_description IS NULL AND EXISTS (
                      SELECT 1 FROM {$table} b
                       WHERE b.act_external_id = a.act_external_id AND b.act_module_id = a.act_module_id
                         AND b.act_description IS NOT NULL)))",
            ...[...$postIds, self::MODULE_PHOTOS, $userId, self::MODULE_PHOTOS, self::MODULE_PHOTOS]
        ));
    }

    /**
     * What anyone wrote on this member's profile. Only here does `act_owner_id` say whose it is: on
     * other rows it is also the number on comments by others. A row whose post is already gone is in
     * the answer too, so a run that stopped in between is finished by the next one.
     *
     * @return list<ActivityRef>|null
     */
    public static function profilePostsOn(int $userId, int $limit): ?array
    {
        if ($userId <= 0) {
            return [];
        }
        $table = self::table('peepso_activities');
        if ($table === null || $table === '') {
            return $table === null ? null : [];
        }
        global $wpdb;

        return self::activityRefs($wpdb->prepare(
            "SELECT a.act_id, a.act_external_id AS post_id FROM {$table} a
              LEFT JOIN {$wpdb->posts} p ON p.ID = a.act_external_id
              WHERE a.act_owner_id = %d AND a.act_module_id = %d AND a.act_external_id > 0
                AND (p.ID IS NULL OR p.post_type = %s)
              ORDER BY a.act_id LIMIT %d",
            $userId,
            FeedItemNormalizer::PROFILE_POST_MODULE_ID,
            self::TYPE_POST,
            max(1, $limit)
        ));
    }

    /**
     * Take the IP address out of photo-module rows that share one of these numbers. For the rows that
     * cannot be told apart from another member's ({@see activitiesOf()}): they stay, and nothing reads
     * this column.
     *
     * @param list<int> $numbers
     * @param bool $single also a row that shares its number with no other, if it has no text (NULL),
     *                     as a post's row has none
     */
    public static function clearIpOfPhotoRows(array $numbers, bool $single): int|false
    {
        $numbers = self::positive($numbers);
        if ($numbers === []) {
            return 0;
        }
        $table = self::table('peepso_activities');
        if ($table === null || $table === '') {
            return $table === null ? false : 0;
        }
        global $wpdb;
        $shared = self::ids($wpdb->prepare(
            "SELECT act_external_id AS id FROM {$table}
              WHERE act_external_id IN (" . self::marks($numbers) . ') AND act_module_id = %d
              GROUP BY act_external_id HAVING COUNT(*) > 1 OR COUNT(act_description) < %d',
            ...[...$numbers, self::MODULE_PHOTOS, $single ? 1 : 0]
        ));
        if ($shared === null || $shared === []) {
            return $shared === null ? false : 0;
        }

        return self::write($wpdb->prepare(
            "UPDATE {$table} SET act_ip = ''
              WHERE act_external_id IN (" . self::marks($shared) . ') AND act_module_id = %d',
            ...[...$shared, self::MODULE_PHOTOS]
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
        if ($postIds === []) {
            return $ok;
        }
        $photos = self::table('peepso_photos');
        if ($photos === null) {
            return false;
        }
        // The number can also be a photo's. This table does not say, so a number that is a photo's stays.
        $ok = self::deleteWhereIn('peepso_activity_followers', 'post_id', $postIds, self::unlessPhoto($photos, 'post_id')) !== false && $ok;
        foreach (self::BY_MODULE as [$suffix, $column, $module]) {
            $isPost = " AND ({$module} IN (" . self::POST_MODULES . ") OR ({$module} = " . self::MODULE_PHOTOS . self::unlessPhoto($photos, $column) . '))';
            $ok     = self::deleteWhereIn($suffix, $column, $postIds, $isPost) !== false && $ok;
        }

        return $ok;
    }

    /**
     * Everyone's likes, reports and notifications on a photo itself, unless a post has its number.
     *
     * @param list<int> $photoIds
     */
    public static function deleteRowsOnPhotos(array $photoIds): bool
    {
        global $wpdb;
        $ok = true;
        foreach (self::BY_MODULE as [$suffix, $column, $module]) {
            $isPhoto = " AND {$module} = " . self::MODULE_PHOTOS
                . " AND NOT EXISTS (SELECT 1 FROM {$wpdb->posts} wp WHERE wp.ID = {$column} AND wp.post_type = '" . self::TYPE_POST . "')";
            $ok = self::deleteWhereIn($suffix, $column, $photoIds, $isPhoto) !== false && $ok;
        }

        return $ok;
    }

    /** Everyone's likes and reports on the member's profile. There the number is the member's. */
    public static function deleteRowsOnProfile(int $userId): bool
    {
        $likes   = self::deleteWhereIn('peepso_likes', 'like_external_id', [$userId], ' AND like_module_id = ' . self::MODULE_PROFILE);
        $reports = self::deleteWhereIn('peepso_report', 'rep_external_id', [$userId], ' AND rep_module_id = ' . self::MODULE_PROFILE);

        return $likes !== false && $reports !== false;
    }

    // ── Private messages ─────────────────────────────────────────────────

    /**
     * Erase the text of messages and who wrote them. The empty row stays, so the other member's
     * thread holds together. `post_name` and `guid` go too: WordPress makes them from the title, which
     * holds text. One statement, so a message is never left half done.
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
                    post_content_filtered = '', guid = '', post_author = 0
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
     * The threads in which someone still has an account. It counts accounts, not rows, so a member
     * who is gone, this one or an earlier one, does not keep a thread alive.
     *
     * @param list<int> $rootIds
     * @return list<int>|null
     */
    public static function threadsWithSomeoneLeft(array $rootIds): ?array
    {
        $rootIds = self::positive($rootIds);
        if ($rootIds === []) {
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
              WHERE mp.mpart_msg_id IN (" . self::marks($rootIds) . ')',
            ...$rootIds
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

    /**
     * This member's photos on these posts and comments.
     *
     * @param list<int> $postIds
     * @return list<int>|null
     */
    public static function photoIdsOfPosts(array $postIds, int $userId): ?array
    {
        $postIds = self::positive($postIds);
        if ($postIds === [] || $userId <= 0) {
            return [];
        }
        $table = self::table('peepso_photos');
        if ($table === null || $table === '') {
            return $table === null ? null : [];
        }
        global $wpdb;

        return self::ids($wpdb->prepare(
            "SELECT pho_id AS id FROM {$table} WHERE pho_post_id IN (" . self::marks($postIds) . ') AND pho_owner_id = %d',
            ...[...$postIds, $userId]
        ));
    }

    /**
     * PeepSo writes the member who posted as the owner, also in a community (8) or on a page (9). Its
     * own upgrade code reads that column as the community's number there, so for those the post must
     * not be someone else's.
     *
     * @return list<int>|null
     */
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
            "SELECT pho_id AS id FROM {$table}
              WHERE pho_owner_id = %d
                AND (pho_module_id = 0
                  OR NOT EXISTS (SELECT 1 FROM {$wpdb->posts} wp WHERE wp.ID = pho_post_id AND wp.post_author <> %d))
              ORDER BY pho_id LIMIT %d",
            $userId,
            $userId,
            max(1, $limit)
        ));
    }

    /**
     * The activity rows of a member's photos (the photo's own row, which can hold a text). `post_id` is
     * the photo's number here.
     *
     * ⚠ Another member's photo post can have that number in the same module, so the row counts only
     * when no post of theirs can own it, or when it is the photo's row of the two
     * ({@see activitiesOf()}). A post with a row in a post module cannot own it, nor can an article:
     * its draft has no row yet. The status says nothing: WordPress restores a photo post from the
     * trash as a draft, with its row.
     *
     * @param list<int> $photoIds
     * @return list<ActivityRef>|null
     */
    public static function photoActivitiesOf(array $photoIds, int $userId): ?array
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

        return self::activityRefs($wpdb->prepare(
            "SELECT a.act_id, a.act_external_id AS post_id FROM {$table} a
              WHERE a.act_external_id IN (" . self::marks($photoIds) . ")
                AND a.act_module_id = %d
                AND ((a.act_description IS NOT NULL AND EXISTS (
                    SELECT 1 FROM {$table} c
                     WHERE c.act_external_id = a.act_external_id AND c.act_module_id = a.act_module_id
                       AND c.act_description IS NULL)) OR NOT EXISTS (
                    SELECT 1 FROM {$wpdb->posts} wp
                     WHERE wp.ID = a.act_external_id AND wp.post_type = %s AND wp.post_author <> %d
                       AND NOT EXISTS (
                           SELECT 1 FROM {$wpdb->postmeta} pm
                            WHERE pm.post_id = wp.ID AND pm.meta_key = '" . self::META_MODULE . "'
                               AND pm.meta_value = '" . self::META_ARTICLE . "')
                       AND NOT EXISTS (
                           SELECT 1 FROM {$table} b
                            WHERE b.act_external_id = wp.ID AND b.act_module_id IN (" . self::POST_MODULES . '))))',
            ...[...$photoIds, self::MODULE_PHOTOS, self::TYPE_POST, $userId]
        ));
    }

    /** @param list<int> $photoIds */
    public static function deletePhotos(array $photoIds): int|false
    {
        return self::deleteWhereIn('peepso_photos', 'pho_id', $photoIds);
    }

    /** Only profile albums (module 0). In a community or page the owner is the community or page. */
    public static function deleteAlbumsOf(int $userId): int|false
    {
        return self::deleteWhereIn('peepso_photos_album', 'pho_owner_id', [$userId], ' AND pho_module_id = ' . self::MODULE_PROFILE);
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
     * @param list<int> $ids 0 is a row that belongs to no community or page
     */
    public static function deleteMemberships(string $kind, array $ids, int $userId): int|false
    {
        $m = self::MEMBERSHIPS[$kind];
        if (in_array(0, $ids, true) && self::deleteWhereIn($m['table'], $m['user'], [$userId], " AND {$m['id']} = 0") === false) {
            return false;
        }

        return $userId <= 0 ? 0 : self::deleteWhereIn($m['table'], $m['id'], $ids, " AND {$m['user']} = " . $userId);
    }

    /**
     * Other members' rows say who invited or accepted them. They keep their row, without this member.
     *
     * @param self::GROUPS|self::PAGES $kind
     */
    public static function forgetInviter(string $kind, int $userId): int|false
    {
        $table = $userId <= 0 ? '' : self::table(self::MEMBERSHIPS[$kind]['table']);
        if ($table === null || $table === '') {
            return $table === null ? false : 0;
        }
        global $wpdb;
        $rows = 0;
        foreach (self::MEMBERSHIPS[$kind]['by'] as $column) {
            $done = self::write($wpdb->prepare("UPDATE {$table} SET {$column} = NULL WHERE {$column} = %d", $userId));
            if ($done === false) {
                return false;
            }
            $rows += $done;
        }

        return $rows;
    }

    // ── Follows ──────────────────────────────────────────────────────────

    /**
     * The next follow rows that name the member, on either side.
     *
     * @return list<int>|null
     */
    public static function followIdsOf(int $userId, int $limit): ?array
    {
        if ($userId <= 0) {
            return [];
        }
        $table = self::table('peepso_user_followers');
        if ($table === null || $table === '') {
            return $table === null ? null : [];
        }
        global $wpdb;
        $limit = max(1, $limit);
        $rows  = self::trustedRowsAssoc($wpdb->prepare(
            "SELECT uf_id FROM {$table} WHERE uf_active_user_id = %d OR uf_passive_user_id = %d LIMIT %d",
            $userId,
            $userId,
            $limit
        ));

        return $rows === null ? null : array_map(self::int(...), array_column($rows, 'uf_id'));
    }

    /** @param list<int> $followIds */
    public static function deleteFollows(array $followIds): int|false
    {
        return self::deleteWhereIn('peepso_user_followers', 'uf_id', $followIds);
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
        $table = self::table('peepso_brute_force_attempts_logs');
        if ($table === null || $table === '') {
            return $table === null ? false : 0;
        }
        global $wpdb;

        return self::write($wpdb->prepare(
            "DELETE FROM {$table} WHERE attempts_username IN (" . self::marks($names, '%s') . ')',
            ...$names
        ));
    }

    // ── Mentions ─────────────────────────────────────────────────────────

    /**
     * The next texts after this key that MAY hold a mention of the member: it also finds longer numbers
     * with these digits in them, so the caller looks closer.
     *
     * @param key-of<self::TEXTS> $table
     * @return list<array{id: int, post: int, texts: array<string, string>}>|null post = the post it belongs to, 0 when that isn't known
     */
    public static function textsThatMayMention(string $table, int $userId, int $after, int $limit): ?array
    {
        if ($userId <= 0) {
            return [];
        }
        $name = self::table($table);
        if ($name === null || $name === '') {
            return $name === null ? null : [];
        }
        [$key, $columns, $post] = self::TEXTS[$table];
        $only = $table === self::TEXTS_OF_META ? self::META_WITH_TEXT : [];
        global $wpdb;
        $rows = self::trustedRowsAssoc($wpdb->prepare(
            "SELECT {$key} AS text_id, " . ($post ?? '0') . ' AS text_post, ' . implode(', ', $columns) . " FROM {$name}
              WHERE {$key} > %d" . ($only === [] ? '' : ' AND meta_key IN (' . self::marks($only, '%s') . ')') . " AND (" . implode(' LIKE %s OR ', $columns) . " LIKE %s)
              ORDER BY {$key} LIMIT %d",
            $after,
            ...[...$only, ...array_fill(0, count($columns), '%@peepso_user_%' . $userId . '%'), max(1, $limit)]
        ));
        if ($rows === null) {
            return null;
        }

        return array_map(static fn (array $row): array => [
            'id'    => self::int($row['text_id'] ?? 0),
            'post'  => self::int($row['text_post'] ?? 0),
            'texts' => array_filter(array_intersect_key($row, array_flip($columns)), 'is_string'),
        ], $rows);
    }

    /**
     * Write the new texts of one row, all or none, and only when they still are what was read, byte for
     * byte. So an edit by its author at the same moment is never overwritten. Compared as utf8mb4, because
     * PeepSo's tables have the character set of the database, and a text that did not arrive whole over
     * this connection must not match either.
     *
     * @param key-of<self::TEXTS> $table
     * @param array<string, string> $old by column
     * @param non-empty-array<string, string> $new by column, only those that change
     */
    public static function replaceTexts(string $table, int $id, array $old, array $new): bool
    {
        $name = self::table($table);
        if ($id <= 0 || $name === null || $name === '') {
            return false;
        }
        global $wpdb;
        // First, because the mention in the text is how the next run finds this post again.
        if ($table === self::TEXTS_OF_POSTS && self::write($wpdb->prepare(
            "DELETE FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s",
            $id,
            self::META_RENDERED
        )) === false) {
            return false;
        }

        $key     = self::TEXTS[$table][0];
        $columns = array_keys($new);
        $read    = array_map(static fn (string $column): string => strtoupper(bin2hex($old[$column] ?? '')), $columns);

        return self::write($wpdb->prepare(
            "UPDATE {$name} SET " . implode(' = %s, ', $columns) . " = %s
              WHERE {$key} = %d AND HEX(CONVERT(" . implode(' USING utf8mb4)) = %s AND HEX(CONVERT(', $columns) . ' USING utf8mb4)) = %s',
            ...[...array_values($new), $id, ...$read]
        )) === 1;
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

    /**
     * " AND no photo has the number in this column", or, with a member, "no photo of anyone else".
     *
     * @param string $photos the table's name, '' when there is none
     */
    private static function unlessPhoto(string $photos, string $column, int $exceptOwner = 0): string
    {
        if ($photos === '') {
            return '';
        }
        $owner = $exceptOwner > 0 ? " AND ph.pho_owner_id <> {$exceptOwner}" : '';

        return " AND NOT EXISTS (SELECT 1 FROM {$photos} ph WHERE ph.pho_id = {$column}{$owner})";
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

    /** The affected rows, or false. */
    private static function write(string $sql): int|false
    {
        global $wpdb;
        $done = $wpdb->query($sql);

        return is_int($done) ? $done : false;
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
