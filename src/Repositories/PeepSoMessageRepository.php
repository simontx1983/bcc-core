<?php
/**
 * PeepSoMessageRepository — read-only access to PeepSo's DM graph
 * (peepso_message_participants + peepso_message_recipients + the
 * peepso-message CPT in wp_posts) for the §4.X messages surface.
 *
 * Single-graph rule: BCC reads from PeepSo's tables here and writes
 * exclusively through PeepSoMessageWriter. Never copy these rows
 * elsewhere — the canonical conversation graph stays in PeepSo.
 *
 * Bounded-query posture per §1–§5: every method has an explicit
 * column projection, prepared placeholders, and a hard `LIMIT` (or
 * a PK lookup). No SELECT *.
 *
 * @package BCC\Core\Repositories
 * @since v1.5 (2026-05, BCC messages adapter)
 */

namespace BCC\Core\Repositories;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * @phpstan-type ConversationListRow array{
 *     root_msg_id: int,
 *     last_msg_id: int,
 *     last_msg_author_id: int,
 *     last_msg_content: string,
 *     last_msg_posted_at: string,
 *     is_group: bool,
 *     last_activity: string|null
 * }
 * @phpstan-type MessageRow array{
 *     id: int,
 *     author_id: int,
 *     body: string,
 *     posted_at: string,
 *     post_type: string
 * }
 */
final class PeepSoMessageRepository
{
    use ProbesReads;

    /** Hard cap on the inbox-list IN()-clause when batching unread counts. */
    private const INBOX_BATCH_MAX = 100;

    /**
     * One row per conversation the viewer participates in (matches
     * PeepSoMessagesModel::get_messages's "latest message per parent"
     * shape) — paginated by `mpart_last_activity DESC` so the most
     * recently active conversation is page 0 entry 0.
     *
     * Bounded by `LIMIT $limit OFFSET $offset`, with `$limit` clamped
     * to 50 by the caller (REST endpoint args schema).
     *
     * @return list<array{
     *     root_msg_id: int,
     *     last_msg_id: int,
     *     last_msg_author_id: int,
     *     last_msg_content: string,
     *     last_msg_posted_at: string,
     *     is_group: bool,
     *     last_activity: string|null
     * }>
     */
    public static function findConversationsForUser(int $userId, int $limit, int $offset): array
    {
        return self::findConversationsForUserOrUnknown($userId, $limit, $offset) ?? [];
    }

    /**
     * `findConversationsForUser()` that can say "I could not tell".
     *
     * Returns the rows, or NULL when the read failed (F-300). The old
     * `get_results() ?: []` reported a failed read as an empty inbox, so
     * the client rendered "No conversations yet" over a DB error.
     * Additive on purpose, like PeepSoBlockRepository's `...OrUnknown`
     * reads: bcc-trust CI resolves this repo's default branch, and the old
     * method keeps its exact contract by delegating here.
     *
     * @return list<array{
     *     root_msg_id: int,
     *     last_msg_id: int,
     *     last_msg_author_id: int,
     *     last_msg_content: string,
     *     last_msg_posted_at: string,
     *     is_group: bool,
     *     last_activity: string|null
     * }>|null
     */
    public static function findConversationsForUserOrUnknown(int $userId, int $limit, int $offset): ?array
    {
        return self::readConversations($userId, $limit, $offset, '');
    }

    /**
     * {@see findConversationsForUserOrUnknown()} narrowed to the
     * conversations with a participant who matches `$nameQuery`
     * (structure A: the inbox's search). An empty query is the unfiltered
     * read.
     *
     * Only the participants the viewer is SHOWN are searched, as PeepSo's
     * get_participants() lists them: never the viewer, and never a member
     * either side has blocked. Each matches by the shared member-name filter
     * {@see UserMetaRepository::publicNameMatchSql()}, so a hidden real name
     * is never searched. Message text is never searched.
     *
     * @return list<array{
     *     root_msg_id: int,
     *     last_msg_id: int,
     *     last_msg_author_id: int,
     *     last_msg_content: string,
     *     last_msg_posted_at: string,
     *     is_group: bool,
     *     last_activity: string|null
     * }>|null
     */
    public static function findConversationsMatchingOrUnknown(int $userId, string $nameQuery, int $limit, int $offset): ?array
    {
        return self::readConversations($userId, $limit, $offset, $nameQuery);
    }

    /**
     * The inbox read behind both list methods; `$nameQuery` '' is unfiltered.
     *
     * @return list<array{
     *     root_msg_id: int,
     *     last_msg_id: int,
     *     last_msg_author_id: int,
     *     last_msg_content: string,
     *     last_msg_posted_at: string,
     *     is_group: bool,
     *     last_activity: string|null
     * }>|null
     */
    private static function readConversations(int $userId, int $limit, int $offset, string $nameQuery): ?array
    {
        if ($userId <= 0 || $limit <= 0) {
            return [];
        }

        global $wpdb;

        [$matchSql, $matchArgs] = self::participantMatchClause($userId, $nameQuery);

        // Outer query joins each viewer-visible parent conversation to
        // its most-recent message via a correlated MAX(mrec_msg_id).
        // Filters: viewer is a participant (mpart_msg_id), conversation
        // not deleted from viewer's inbox (mrec_deleted=0). Ordered by
        // the participant row's last_activity (PeepSo updates this on
        // every send via update_last_activity).
        $sql = $wpdb->prepare(
            "SELECT
                mpart.mpart_msg_id              AS root_msg_id,
                mpart.mpart_is_group            AS is_group,
                mpart.mpart_last_activity       AS last_activity,
                last_msg.ID                     AS last_msg_id,
                last_msg.post_author            AS last_msg_author_id,
                last_msg.post_content           AS last_msg_content,
                last_msg.post_date_gmt          AS last_msg_posted_at
             FROM {$wpdb->prefix}peepso_message_participants AS mpart
             INNER JOIN {$wpdb->posts} AS last_msg
                ON last_msg.ID = (
                    SELECT MAX(mrec.mrec_msg_id)
                    FROM {$wpdb->prefix}peepso_message_recipients AS mrec
                    INNER JOIN {$wpdb->posts} AS p
                        ON p.ID = mrec.mrec_msg_id
                    WHERE mrec.mrec_user_id = %d
                      AND mrec.mrec_deleted = 0
                      AND (mrec.mrec_parent_id = mpart.mpart_msg_id
                           OR mrec.mrec_msg_id = mpart.mpart_msg_id)
                      AND p.post_status = 'publish'
                      AND p.post_type IN ('peepso-message', 'peepso-message-notic')
                )
             WHERE mpart.mpart_user_id = %d
               AND last_msg.ID IS NOT NULL{$matchSql}
             ORDER BY mpart.mpart_last_activity DESC, mpart.mpart_msg_id DESC
             LIMIT %d OFFSET %d",
            $userId,
            $userId,
            ...[...$matchArgs, $limit, max(0, $offset)]
        );

        if (!self::runProbe((string) $sql)) {
            return null;
        }
        $rows = self::lastRowsAsArrays();

        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'root_msg_id'         => (int) ($row['root_msg_id'] ?? 0),
                'last_msg_id'         => (int) ($row['last_msg_id'] ?? 0),
                'last_msg_author_id'  => (int) ($row['last_msg_author_id'] ?? 0),
                'last_msg_content'    => (string) ($row['last_msg_content'] ?? ''),
                'last_msg_posted_at'  => (string) ($row['last_msg_posted_at'] ?? ''),
                'is_group'            => ((int) ($row['is_group'] ?? 0)) === 1,
                'last_activity'       => $row['last_activity'] !== null ? (string) $row['last_activity'] : null,
            ];
        }
        return $out;
    }

    /**
     * Total visible conversations for the viewer (offset pagination
     * total). One bounded COUNT — no LIMIT because COUNT itself
     * collapses the row count, and the participant count for a single
     * user is naturally bounded by their actual conversation count.
     */
    public static function countConversationsForUser(int $userId): int
    {
        if ($userId <= 0) {
            return 0;
        }
        global $wpdb;

        return (int) $wpdb->get_var(self::conversationCountSql($userId, ''));
    }

    /**
     * The total for {@see findConversationsMatchingOrUnknown()}: the same
     * conversations, counted. NULL when the read failed, so a search never
     * reports "0 conversations" over a database error.
     */
    public static function countConversationsMatchingOrUnknown(int $userId, string $nameQuery): ?int
    {
        if ($userId <= 0) {
            return 0;
        }
        $rows = self::trustedRows(self::conversationCountSql($userId, $nameQuery));
        if ($rows === null) {
            return null;
        }

        return isset($rows[0]->n) && is_numeric($rows[0]->n) ? (int) $rows[0]->n : 0;
    }

    /**
     * The prepared count behind both count methods; `$nameQuery` '' is
     * unfiltered.
     */
    private static function conversationCountSql(int $userId, string $nameQuery): string
    {
        global $wpdb;

        [$matchSql, $matchArgs] = self::participantMatchClause($userId, $nameQuery);

        // Mirror the WHERE of findConversationsForUser — only count parents
        // where the viewer has a non-deleted recipient row whose resolved
        // message post is actually published. The list's INNER JOIN requires
        // p.post_status='publish' AND post_type IN (message, notice); the
        // count must apply the SAME post filter or it overcounts conversations
        // whose only visible recipient rows point at an unpublished/deleted
        // post, yielding an empty trailing page. [audit L-B1]
        return (string) $wpdb->prepare(
            "SELECT COUNT(DISTINCT mpart.mpart_msg_id) AS n
             FROM {$wpdb->prefix}peepso_message_participants AS mpart
             WHERE mpart.mpart_user_id = %d
               AND EXISTS (
                   SELECT 1
                   FROM {$wpdb->prefix}peepso_message_recipients AS mrec
                   INNER JOIN {$wpdb->posts} AS p
                       ON p.ID = mrec.mrec_msg_id
                   WHERE mrec.mrec_user_id = %d
                     AND mrec.mrec_deleted = 0
                     AND (mrec.mrec_parent_id = mpart.mpart_msg_id
                          OR mrec.mrec_msg_id = mpart.mpart_msg_id)
                     AND p.post_status = 'publish'
                     AND p.post_type IN ('peepso-message', 'peepso-message-notic')
               ){$matchSql}",
            $userId,
            $userId,
            ...$matchArgs
        );
    }

    /**
     * The inbox search, as a fragment on the outer `mpart` row: a participant
     * other than the viewer, not blocked either way (PeepSo's
     * get_participants() leaves those out), matching the shared member-name
     * filter. `['', []]` for an empty query; `' AND 1 = 0'` for one that
     * matches nothing.
     *
     * @return array{0: string, 1: list<int|string>}
     */
    private static function participantMatchClause(int $userId, string $nameQuery): array
    {
        $like = UserMetaRepository::nameQueryLike($nameQuery);
        if ($like === null) {
            return ['', []];
        }
        if ($like === false) {
            return [' AND 1 = 0', []];
        }

        global $wpdb;

        return [
            " AND EXISTS (SELECT 1 FROM {$wpdb->prefix}peepso_message_participants AS bcc_q_p"
            . " WHERE bcc_q_p.mpart_msg_id = mpart.mpart_msg_id"
            . " AND bcc_q_p.mpart_user_id <> %d"
            . " AND NOT EXISTS (SELECT 1 FROM {$wpdb->prefix}peepso_blocks AS bcc_q_b"
            . " WHERE (bcc_q_b.blk_user_id = bcc_q_p.mpart_user_id AND bcc_q_b.blk_blocked_id = %d)"
            . " OR (bcc_q_b.blk_user_id = %d AND bcc_q_b.blk_blocked_id = bcc_q_p.mpart_user_id))"
            . ' AND ' . UserMetaRepository::publicNameMatchSql('bcc_q_p.mpart_user_id') . ')',
            [$userId, $userId, $userId, $like, $like],
        ];
    }

    /**
     * Batch-resolve unread-message counts for a list of conversation
     * roots. One GROUP BY scan keyed on `mrec_parent_id IN (...)` —
     * replaces N+1 per-row calls in the inbox view.
     *
     * Empty / unknown ids are absent from the map; callers default to 0.
     *
     * Bounded by INBOX_BATCH_MAX (100) which already exceeds the inbox
     * `per_page` ceiling (50).
     *
     * ⚠ #122: unread messages whose AUTHOR the viewer has blocked do
     * not count. The exclusion is a correlated `NOT EXISTS`, never a
     * join onto `wp_posts`: a join would silently drop any recipient
     * row whose post is missing, changing the count for every viewer
     * including those who block nobody. With `NOT EXISTS` a missing
     * post makes the subquery empty, the predicate true, and the row
     * still counts - so the only behaviour that changes is the one
     * this issue asks for. The predicate is one-directional: "the
     * viewer blocks the author", never the reverse.
     *
     * @param list<int> $rootMsgIds
     * @return array<int, int> root_msg_id => unread count
     */
    public static function getUnreadCountsByConversation(int $userId, array $rootMsgIds): array
    {
        if ($userId <= 0 || $rootMsgIds === []) {
            return [];
        }

        $clean = [];
        foreach ($rootMsgIds as $id) {
            $i = (int) $id;
            if ($i > 0) {
                $clean[$i] = true;
            }
        }
        if ($clean === []) {
            return [];
        }
        $ids = array_slice(array_keys($clean), 0, self::INBOX_BATCH_MAX);

        global $wpdb;
        $placeholders = implode(',', array_fill(0, count($ids), '%d'));

        // #122: the viewer id is bound twice - once for their own
        // recipient rows, once for the blocked-sender exclusion.
        $args = $ids;
        array_unshift($args, $userId);
        $args[] = $userId;

        /** @var list<array{mrec_parent_id: string, c: string}> $rows */
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT mrec_parent_id, COUNT(*) AS c
                 FROM {$wpdb->prefix}peepso_message_recipients r
                 WHERE mrec_user_id = %d
                   AND mrec_viewed = 0
                   AND mrec_deleted = 0
                   AND mrec_parent_id IN ({$placeholders})
                   AND NOT EXISTS (
                       SELECT 1
                         FROM {$wpdb->posts} p
                         JOIN {$wpdb->prefix}peepso_blocks b
                           ON b.blk_blocked_id = p.post_author
                        WHERE p.ID = r.mrec_msg_id
                          AND b.blk_user_id = %d
                   )
                 GROUP BY mrec_parent_id",
                ...$args
            ),
            ARRAY_A
        ) ?: [];

        $map = [];
        foreach ($rows as $row) {
            $map[(int) $row['mrec_parent_id']] = (int) $row['c'];
        }
        return $map;
    }

    /**
     * Number of the viewer's CONVERSATIONS that hold at least one
     * unread message — for the global header badge.
     *
     * ⚠⚠ #122 replaced the `PeepSoMessageRecipients::get_unread_messages_count`
     * wrap with BCC-owned SQL, because that helper exposes no filter
     * and the blocked-sender exclusion cannot be applied from outside
     * it. The two PeepSo exclusions it provided are reproduced here
     * DELIBERATELY VERBATIM in shape — muted conversations, and
     * conversations carrying a participant row for a user who no
     * longer exists — because `docs/api-contract-v1.md` documents both
     * as contract for `GET /me/messages/unread-count`.
     *
     * ⚠ That includes reproducing a latent PeepSo defect rather than
     * quietly fixing it: the deleted-participant clause is a `NOT IN`
     * over a subquery, so a NULL `mpart_msg_id` would make the whole
     * predicate UNKNOWN and the badge read 0. Fixing it here would
     * change the badge for reasons unrelated to #122, so it is left
     * exactly as PeepSo has it and recorded as a separate concern.
     *
     * ⚠ The count is CONVERSATION-level, which is why the blocked
     * exclusion filters ROWS before `GROUP BY`: a conversation holding
     * one unread message from a blocked sender and one from anybody
     * else must still count 1. Subtracting blocked messages from a
     * conversation count would get that case wrong.
     *
     * ⚠ The `class_exists` guard and its degradation metric are kept
     * even though the SQL no longer needs PeepSo's class: the method's
     * "PeepSo absent => 0" contract and the `peepso_absence` signal are
     * pre-existing behaviour, and #122 is not the place to change them.
     */
    public static function getUnreadConversationCountForUser(int $userId): int
    {
        if ($userId <= 0) {
            return 0;
        }
        if (!class_exists('PeepSoMessageRecipients')) {
            \BCC\Core\Observability\DegradationMetrics::record('peepso_absence', 'message_repo_unread_count');
            static $loggedOnce = false;
            if (!$loggedOnce) {
                \BCC\Core\Log\Logger::warning('[bcc-core] PeepSo not loaded — degraded path in ' . __METHOD__);
                $loggedOnce = true;
            }
            return 0;
        }

        global $wpdb;
        $recipients   = $wpdb->prefix . 'peepso_message_recipients';
        $participants = $wpdb->prefix . 'peepso_message_participants';
        $blocks       = $wpdb->prefix . 'peepso_blocks';

        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM (
                 SELECT r.mrec_parent_id
                   FROM {$recipients} r
                  WHERE r.mrec_user_id = %d
                    AND r.mrec_viewed = 0
                    AND r.mrec_deleted = 0
                    AND r.mrec_parent_id NOT IN (
                        SELECT mpart_msg_id FROM {$participants}
                         WHERE mpart_user_id NOT IN (SELECT ID FROM {$wpdb->users})
                    )
                    AND r.mrec_parent_id NOT IN (
                        SELECT mpart_msg_id FROM {$participants}
                         WHERE mpart_muted = 1 AND mpart_user_id = %d
                    )
                    AND NOT EXISTS (
                        SELECT 1
                          FROM {$wpdb->posts} p
                          JOIN {$blocks} b ON b.blk_blocked_id = p.post_author
                         WHERE p.ID = r.mrec_msg_id
                           AND b.blk_user_id = %d
                    )
                  GROUP BY r.mrec_parent_id
             ) g",
            $userId,
            $userId,
            $userId
        ));
    }

    /**
     * Is the viewer a participant of the given conversation root? The
     * canonical authorization gate — every read or write against a
     * conversation MUST verify this first. Wraps PeepSo's primitive.
     */
    public static function userIsParticipant(int $userId, int $rootMsgId): bool
    {
        if ($userId <= 0 || $rootMsgId <= 0) {
            return false;
        }
        if (!class_exists('PeepSoMessageParticipants')) {
            \BCC\Core\Observability\DegradationMetrics::record('peepso_absence', 'message_repo_is_participant');
            static $loggedOnce = false;
            if (!$loggedOnce) {
                \BCC\Core\Log\Logger::warning('[bcc-core] PeepSo not loaded — degraded path in ' . __METHOD__);
                $loggedOnce = true;
            }
            return false;
        }
        $part = new \PeepSoMessageParticipants();
        return (bool) $part->in_conversation($userId, $rootMsgId);
    }

    /**
     * Resolve the canonical root conversation id for any message id.
     * Mirrors PeepSoMessagesModel::get_root_conversation. Used to
     * normalize inbound `{id}` path params (the URL might carry a
     * specific message's id; we always store/key on the root).
     */
    public static function findRootConversationId(int $msgId): int
    {
        if ($msgId <= 0) {
            return 0;
        }
        if (!class_exists('PeepSoMessagesModel')) {
            \BCC\Core\Observability\DegradationMetrics::record('peepso_absence', 'message_repo_root_conversation_id');
            static $loggedOnce = false;
            if (!$loggedOnce) {
                \BCC\Core\Log\Logger::warning('[bcc-core] PeepSo not loaded — degraded path in ' . __METHOD__);
                $loggedOnce = true;
            }
            return 0;
        }
        $model = new \PeepSoMessagesModel();
        return (int) $model->get_root_conversation($msgId);
    }

    /**
     * Which of these conversations are one-to-one with a member whose account
     * was deleted. {@see \BCC\Core\PeepSo\PeepSoMemberEraser} leaves
     * participant 0 in their place, and that is the only sign: a name that
     * could not be looked up never counts. A group is never in the answer.
     * Read 100 at a time, so a longer list is answered in full.
     *
     * `getParticipantUserIds()` drops participant 0, so without this such a
     * conversation looks like one with nobody else in it.
     *
     * @param list<int> $rootIds
     * @return list<int>|null null = the read failed
     */
    public static function conversationsWithDeletedPeerOrUnknown(array $rootIds): ?array
    {
        return self::conversationsWithParticipantOrUnknown($rootIds, 'mpart_user_id = 0 AND mpart_is_group = 0');
    }

    /**
     * Which of these conversations are groups, also one that has shrunk to
     * two people. PeepSo sets the flag on every row each time it adds
     * someone, so one row says it. Read 100 at a time, like the one above.
     *
     * @param list<int> $rootIds
     * @return list<int>|null null = the read failed
     */
    public static function groupConversationsOrUnknown(array $rootIds): ?array
    {
        return self::conversationsWithParticipantOrUnknown($rootIds, 'mpart_is_group = 1');
    }

    /**
     * @param list<int>      $rootIds
     * @param literal-string $condition on a participant row
     * @return list<int>|null null = the read failed
     */
    private static function conversationsWithParticipantOrUnknown(array $rootIds, string $condition): ?array
    {
        $rootIds = array_values(array_unique(array_filter($rootIds, static fn (int $id): bool => $id > 0)));
        if ($rootIds === []) {
            return [];
        }

        global $wpdb;
        $found = [];
        foreach (array_chunk($rootIds, self::INBOX_BATCH_MAX) as $chunk) {
            $marks = implode(',', array_fill(0, count($chunk), '%d'));
            $sql   = $wpdb->prepare(
                "SELECT DISTINCT mpart_msg_id AS root_id
                   FROM {$wpdb->prefix}peepso_message_participants
                  WHERE mpart_msg_id IN ({$marks})
                    AND {$condition}
                  LIMIT %d",
                ...[...$chunk, count($chunk)]
            );
            $rows = self::trustedRowsAssoc((string) $sql);
            if ($rows === null) {
                return null;
            }
            foreach ($rows as $row) {
                $found[] = (int) ($row['root_id'] ?? 0);
            }
        }

        return $found;
    }

    /**
     * Participants of a conversation, optionally excluding users who
     * have a mutual block with `$viewerId` (PeepSo's get_participants
     * already wires this filter when `$viewerId` is non-null).
     *
     * Bounded — a conversation's participant count is naturally small;
     * no explicit LIMIT but we cap at 200 defensively.
     *
     * @return list<int>
     */
    public static function getParticipantUserIds(int $rootMsgId, ?int $viewerId = null): array
    {
        if ($rootMsgId <= 0) {
            return [];
        }
        if (!class_exists('PeepSoMessageParticipants')) {
            \BCC\Core\Observability\DegradationMetrics::record('peepso_absence', 'message_repo_participants');
            static $loggedOnce = false;
            if (!$loggedOnce) {
                \BCC\Core\Log\Logger::warning('[bcc-core] PeepSo not loaded — degraded path in ' . __METHOD__);
                $loggedOnce = true;
            }
            return [];
        }
        $part = new \PeepSoMessageParticipants();
        $rows = $part->get_participants($rootMsgId, $viewerId);

        $out = [];
        foreach ($rows ?: [] as $row) {
            $u = (int) $row;
            if ($u > 0) {
                $out[] = $u;
            }
            if (count($out) >= 200) {
                break;
            }
        }
        return $out;
    }

    /**
     * Paginated message history for a conversation. Returns rows in
     * `posted_at ASC` order (oldest first within the page) for chat-
     * style rendering, but `offset` walks BACKWARD through history —
     * i.e., offset=0 returns the most-recent `$limit` messages,
     * offset=$limit returns the next-older window. Caller paginates
     * by incrementing offset.
     *
     * Implementation: the first read selects the page's msg ids, newest
     * first, by LIMIT/OFFSET, the second fetches their
     * wp_posts rows in ASC order. Only messages that can be shown count
     * for the page, each once: fewer than `$limit` rows means that there
     * is nothing older. PeepSo keeps recipient rows of messages that are
     * gone, and nothing in its table stops a second row for the same one.
     *
     * @return list<array{
     *     id: int,
     *     author_id: int,
     *     body: string,
     *     posted_at: string,
     *     post_type: string
     * }>
     */
    public static function findMessagesInConversation(
        int $rootMsgId,
        int $userId,
        int $limit,
        int $offset
    ): array {
        return self::findMessagesInConversationOrUnknown($rootMsgId, $userId, $limit, $offset) ?? [];
    }

    /**
     * `findMessagesInConversation()` that can say "I could not tell".
     *
     * Returns the rows, or NULL when EITHER of its two reads failed
     * (F-300). The old `?: []` reported a failed read as an empty thread,
     * and the caller then went on to mark the conversation read.
     *
     * @return list<array{
     *     id: int,
     *     author_id: int,
     *     body: string,
     *     posted_at: string,
     *     post_type: string
     * }>|null
     */
    public static function findMessagesInConversationOrUnknown(
        int $rootMsgId,
        int $userId,
        int $limit,
        int $offset
    ): ?array {
        if ($rootMsgId <= 0 || $userId <= 0 || $limit <= 0) {
            return [];
        }

        global $wpdb;

        // Step 1: page of msg ids this user received (only this user's rows
        // so a delete-from-inbox respects per-user state), of messages
        // step 2 will find. Newest-first selection means OFFSET walks
        // backwards in history.
        //
        // The replies come from the posts index on post_parent, which holds
        // them newest first: the read costs what this conversation's rows
        // cost, not what the site's do. PeepSo writes the same root to
        // post_parent and mrec_parent_id. The root has no parent, so it is
        // read by its own id. ⚠ GROUP BY, not DISTINCT: for DISTINCT,
        // MariaDB reads the whole conversation before the LIMIT.
        $shown      = "p.post_type IN ('peepso-message', 'peepso-message-notic') AND p.post_status = 'publish'";
        $recipients = $wpdb->prefix . 'peepso_message_recipients';
        $offset     = max(0, $offset);
        $idSql = $wpdb->prepare(
            "SELECT page.mrec_msg_id
             FROM (
                 SELECT replies.mrec_msg_id
                 FROM (
                     SELECT p.ID AS mrec_msg_id
                     FROM {$wpdb->posts} p
                     INNER JOIN {$recipients} mrec
                             ON mrec.mrec_msg_id = p.ID AND mrec.mrec_parent_id = %d AND mrec.mrec_user_id = %d
                     WHERE p.post_parent = %d AND {$shown}
                     GROUP BY p.ID
                     ORDER BY p.ID DESC
                     LIMIT %d
                 ) replies
                 UNION
                 SELECT p.ID
                 FROM {$wpdb->posts} p
                 INNER JOIN {$recipients} mrec ON mrec.mrec_msg_id = p.ID AND mrec.mrec_user_id = %d
                 WHERE p.ID = %d AND {$shown}
             ) page
             ORDER BY page.mrec_msg_id DESC
             LIMIT %d OFFSET %d",
            $rootMsgId,
            $userId,
            $rootMsgId,
            $offset + $limit,
            $userId,
            $rootMsgId,
            $limit,
            $offset
        );
        if (!self::runProbe((string) $idSql)) {
            return null;
        }
        $ids = [];
        foreach (self::lastRowsAsArrays() as $idRow) {
            $ids[] = (int) ($idRow['mrec_msg_id'] ?? 0);
        }
        if ($ids === []) {
            return [];
        }

        // Step 2: fetch the matching wp_posts rows ordered ASC for
        // chat-style rendering on the page. IN() is bounded by `$limit`.
        $placeholders = implode(',', array_fill(0, count($ids), '%d'));
        $postSql = $wpdb->prepare(
            "SELECT
                p.ID                            AS id,
                p.post_author                   AS author_id,
                p.post_content                  AS body,
                p.post_date_gmt                 AS posted_at,
                p.post_type                     AS post_type
             FROM {$wpdb->posts} p
             WHERE p.ID IN ({$placeholders})
               AND {$shown}
             ORDER BY p.post_date_gmt ASC, p.ID ASC",
            ...$ids
        );

        if (!self::runProbe((string) $postSql)) {
            return null;
        }
        $rows = self::lastRowsAsArrays();

        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'id'         => (int) ($row['id'] ?? 0),
                'author_id'  => (int) ($row['author_id'] ?? 0),
                'body'       => (string) ($row['body'] ?? ''),
                'posted_at'  => (string) ($row['posted_at'] ?? ''),
                'post_type'  => (string) ($row['post_type'] ?? ''),
            ];
        }
        return $out;
    }

    /**
     * Did this viewer actually RECEIVE this message? i.e. does a
     * recipient row exist for the pair.
     *
     * Added for bcc-trust #122's tap-to-reveal route, which must never
     * hand over text the viewer was not sent. Participation in the
     * conversation is NOT sufficient, because a participant can be
     * missing a recipient row for a message in three ordinary ways:
     *
     *   1. ⚠ THE OTHER PARTY BLOCKED THEM. `PeepSoMessageRecipients::add_message`
     *      builds rows from `get_participants($parentId, $currentUser)`,
     *      and that overload LEFT JOINs `peepso_blocks` in BOTH
     *      directions with `AND blk_blocked_id IS NULL`
     *      (`messageparticipants.php:119-129`). So for a message sent
     *      after a block, PeepSo deliberately creates no row for the
     *      blocked side — it was never delivered.
     *   2. the message predates their joining a group conversation.
     *   3. they deleted that one message from their own view:
     *      `delete_from_conversation` HARD-DELETES their row
     *      (`messagerecipients.php:197-206`) — note its docblock claims
     *      a "soft delete" and is wrong about its own behaviour.
     *
     * ⚠⚠ THE PREDICATE DELIBERATELY MATCHES `findMessagesInConversation`
     * EXACTLY, including the absence of an `mrec_deleted` filter, because
     * the invariant it exists to enforce is "a reveal returns no more
     * than the thread read would have returned for this viewer".
     *
     * That asymmetry is intentional and worth understanding before
     * anyone "tightens" it. `delete_from_inbox` soft-sets
     * `mrec_deleted = 1` across a whole conversation
     * (`messagerecipients.php:158-180`), and the thread read does NOT
     * filter it — so a conversation removed from the inbox is still
     * readable by id. Adding `AND mrec_deleted = 0` here would make a
     * reveal STRICTER than the thread, producing a message the viewer
     * can see in the thread but cannot reveal. The inbox and the unread
     * counts DO filter it; the per-message read does not.
     *
     * Existence probe, not COUNT(*): COUNT scans every matching row
     * because its LIMIT binds to the one aggregate row, while SELECT 1
     * stops at the first hit.
     */
    public static function viewerReceivedMessage(int $userId, int $messageId): bool
    {
        if ($userId <= 0 || $messageId <= 0) {
            return false;
        }

        global $wpdb;

        $found = $wpdb->get_var($wpdb->prepare(
            "SELECT 1
               FROM {$wpdb->prefix}peepso_message_recipients
              WHERE mrec_user_id = %d
                AND mrec_msg_id = %d
              LIMIT 1",
            $userId,
            $messageId
        ));

        return $found !== null;
    }

    /**
     * Mark every unread message in `$rootMsgId` as viewed for `$userId`.
     * Wraps PeepSoMessageRecipients::mark_as_viewed (which internally
     * walks the conversation tree via mrec_parent_id).
     */
    public static function markConversationAsViewed(int $userId, int $rootMsgId): void
    {
        if ($userId <= 0 || $rootMsgId <= 0) {
            return;
        }
        if (!class_exists('PeepSoMessageRecipients')) {
            \BCC\Core\Observability\DegradationMetrics::record('peepso_absence', 'message_repo_mark_viewed');
            static $loggedOnce = false;
            if (!$loggedOnce) {
                \BCC\Core\Log\Logger::warning('[bcc-core] PeepSo not loaded — degraded path in ' . __METHOD__);
                $loggedOnce = true;
            }
            return;
        }
        $recipients = new \PeepSoMessageRecipients();
        $recipients->mark_as_viewed($userId, $rootMsgId, true);
    }

    /**
     * For each `$rootMsgId` in `$rootIds` where `$userId` IS a
     * participant, return the latest message's id + posted_at_gmt.
     * Threads where the viewer isn't a participant are absent from
     * the map (server-side auth gate — never trust the frontend's
     * `open_threads` query param). Used by the §4.31 /me/badges
     * endpoint to give the frontend a "your open conversation moved
     * forward" hint without polling the conversation read endpoint
     * every 5s.
     *
     * Bounded by the caller (BadgesService caps `$rootIds` at 5).
     *
     * @param list<int> $rootIds
     * @return array<int, array{latest_message_id: int, posted_at: string}>
     */
    public static function getLatestPerThreadForViewer(int $userId, array $rootIds): array
    {
        if ($userId <= 0 || $rootIds === []) {
            return [];
        }

        $clean = [];
        foreach ($rootIds as $id) {
            $i = (int) $id;
            if ($i > 0) {
                $clean[$i] = true;
            }
        }
        if ($clean === []) {
            return [];
        }
        $ids = array_slice(array_keys($clean), 0, self::INBOX_BATCH_MAX);

        global $wpdb;
        $placeholders = implode(',', array_fill(0, count($ids), '%d'));

        $args = $ids;
        array_unshift($args, $userId);

        // INNER JOIN against peepso_message_participants is the auth
        // gate — only roots where the viewer has a participant row
        // get a hint. Correlated MAX(mrec_msg_id) returns the
        // newest message id the viewer can see (mrec_deleted = 0
        // respects per-user inbox state).
        $sql = $wpdb->prepare(
            "SELECT
                mpart.mpart_msg_id   AS root_msg_id,
                latest.ID            AS latest_message_id,
                latest.post_date_gmt AS posted_at
             FROM {$wpdb->prefix}peepso_message_participants AS mpart
             INNER JOIN {$wpdb->posts} AS latest
                ON latest.ID = (
                    SELECT MAX(mrec.mrec_msg_id)
                    FROM {$wpdb->prefix}peepso_message_recipients AS mrec
                    INNER JOIN {$wpdb->posts} AS p
                        ON p.ID = mrec.mrec_msg_id
                    WHERE mrec.mrec_user_id = %d
                      AND mrec.mrec_deleted = 0
                      AND (mrec.mrec_parent_id = mpart.mpart_msg_id
                           OR mrec.mrec_msg_id = mpart.mpart_msg_id)
                      AND p.post_status = 'publish'
                      AND p.post_type IN ('peepso-message', 'peepso-message-notic')
                )
             WHERE mpart.mpart_user_id = %d
               AND mpart.mpart_msg_id IN ({$placeholders})",
            ...$args
        );

        /** @var list<array{root_msg_id: string, latest_message_id: string, posted_at: string}>|null $rows */
        $rows = $wpdb->get_results($sql, ARRAY_A);
        if (!is_array($rows)) {
            return [];
        }

        $out = [];
        foreach ($rows as $row) {
            $rootId = (int) ($row['root_msg_id'] ?? 0);
            if ($rootId <= 0) {
                continue;
            }
            $out[$rootId] = [
                'latest_message_id' => (int) ($row['latest_message_id'] ?? 0),
                'posted_at'         => (string) ($row['posted_at'] ?? ''),
            ];
        }
        return $out;
    }

    /**
     * Count messages authored by `$authorId` in the last
     * `$windowSeconds` — drives the §4.X.send rate limit. Bounded:
     * the post_date index keeps this a range scan, never a full
     * table read.
     */
    public static function countRecentByAuthor(int $authorId, int $windowSeconds): int
    {
        if ($authorId <= 0 || $windowSeconds <= 0) {
            return 0;
        }
        global $wpdb;

        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->posts}
             WHERE post_author = %d
               AND post_type = 'peepso-message'
               AND post_status = 'publish'
               AND post_date_gmt >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL %d SECOND)",
            $authorId,
            $windowSeconds
        ));
    }

    /**
     * The rows of the SELECT that `runProbe()` just vouched for, as
     * associative arrays (the shape `get_results(..., ARRAY_A)` gave).
     * Read from `last_result` rather than re-running the query.
     *
     * @return list<array<string, mixed>>
     */
    private static function lastRowsAsArrays(): array
    {
        global $wpdb;
        $out = [];
        foreach ((array) ($wpdb->last_result ?? []) as $row) {
            $out[] = (array) $row;
        }
        return $out;
    }
}
