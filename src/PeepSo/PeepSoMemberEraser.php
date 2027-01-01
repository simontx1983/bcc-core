<?php
/**
 * Removes what PeepSo keeps about a member whose account is GONE.
 *
 * One small step at a time, so the caller can note what is done and try again what failed:
 *
 *     foreach (PeepSoMemberEraser::STEPS as $step) {
 *         $answer = PeepSoMemberEraser::run($step, $userId);
 *     }
 *
 * DONE = nothing left, MORE = call again, FAILED = try later, REFUSED = nothing was touched.
 * Every step can be repeated and picks up where it stopped. A failed step never blocks another one,
 * except photos, which wait for the posts (see erasePhotos()).
 *
 * "Hide" comes first because deleting takes many calls: it puts what the member wrote out of sight at once.
 *
 * What stays, on purpose:
 *  - a private message as an EMPTY row of author 0, for as long as someone is left in the thread.
 *    When the last participant with an account goes, the whole thread goes, with what people wrote
 *    who left it earlier and still have an account;
 *  - other members' comments and quotes. A mention of the member in them becomes "Deleted member"; a
 *    name or handle that somebody typed by hand stays, because nothing says whom it means;
 *  - what was written in a page's name (post types of its own): it is the page's;
 *  - the member's communities and pages, without an owner, and the albums in them, also one this
 *    member made: PeepSo stores the community as its owner and does not say who typed its name;
 *  - the member's bare number where it says nothing by itself: `act_owner_id` and the automatic
 *    titles of others' comments on their wall, names in `peepso_mayfly` (they expire), `last_user_id`
 *    in the queues;
 *  - an activity row that may be another member's, when a photo and a photo post have the same number
 *    and a later edit gave both a text, or neither: then nothing tells the two apart. The IP address
 *    goes, a text on it stays;
 *  - an activity row on its own that may be another member's: a photo's row, when a post of theirs has
 *    that number and is not an article, or a post's row with a text, when a photo of theirs has it. It
 *    stays as it is, IP address and text too. A post's row without a text loses its IP address.
 *
 * ⚠ RUN IT WHILE THE MEMBER'S POSTS STILL EXIST: before PeepSo's own `deleted_user` clean-up, or
 * instead of it. An activity row does not say who wrote the post, so it is found through the post.
 *
 * The caller is bcc-trust's account deletion, which comes in its own change. Until then one part runs
 * by itself on every deletion: the follow rows, see {@see onDeletedUser()}.
 *
 * @package BCC\Core\PeepSo
 */

declare(strict_types=1);

namespace BCC\Core\PeepSo;

use BCC\Core\Log\Logger;
use BCC\Core\Media\MemberFileRemover;
use BCC\Core\Media\MemberFolders;
use BCC\Core\Repositories\PeepSoMemberErasureRepository;

if (!defined('ABSPATH')) {
    exit;
}

final class PeepSoMemberEraser
{
    public const DONE    = 'done';
    public const MORE    = 'more';
    public const FAILED  = 'failed';
    public const REFUSED = 'refused';

    public const STEP_HIDE        = 'hide';
    public const STEP_THREADS     = 'threads';
    public const STEP_MESSAGES    = 'messages';
    public const STEP_NOTICES     = 'notices';
    public const STEP_POSTS       = 'posts';
    public const STEP_ON_PROFILE  = 'on_profile';
    public const STEP_PHOTOS      = 'photos';
    public const STEP_MEMBERSHIPS = 'memberships';
    public const STEP_OWN_ROWS    = 'own_rows';
    public const STEP_MENTIONS    = 'mentions';
    public const STEP_EXPORTS     = 'exports';

    /** In this order. */
    public const STEPS = [
        self::STEP_HIDE,
        self::STEP_THREADS,
        self::STEP_MESSAGES,
        self::STEP_NOTICES,
        self::STEP_POSTS,
        self::STEP_ON_PROFILE,
        self::STEP_PHOTOS,
        self::STEP_MEMBERSHIPS,
        self::STEP_OWN_ROWS,
        self::STEP_MENTIONS,
        self::STEP_EXPORTS,
    ];

    /** What a mention becomes. No "@" in front: in an article that would become a link to a profile. */
    public const DELETED_MEMBER = 'Deleted member';

    /** Rows per call where one statement handles them all. */
    private const BATCH = 200;
    /** Follow rows per call: one statement by their own number. */
    private const FOLLOW_BATCH = 1000;
    /** How long {@see onDeletedUser()} may work while somebody waits for the answer. */
    private const SECONDS_AT_ONCE = 3.0;
    /** Posts per call: WordPress deletes them one by one. */
    private const POST_BATCH = 50;

    /** Statuses PeepSo keeps a separate count for. */
    private const COUNTED_STATUSES = ['pending_admin', 'pending_user', 'banned'];

    /**
     * Do one batch of one step.
     *
     * @param string $displayName the name the member had, for the mentions step only. It can only be read
     *                            while the account exists, so the caller passes it in if it still has it
     *                            ({@see mentionPattern()} says what it is for)
     * @return self::DONE|self::MORE|self::FAILED|self::REFUSED
     */
    public static function run(string $step, int $userId, string $displayName = ''): string
    {
        // The account must be PROVEN gone; a lookup that failed is not proof.
        if ($userId <= 0 || !in_array($step, self::STEPS, true) || !MemberFolders::isGone($userId)) {
            return self::REFUSED;
        }

        return match ($step) {
            self::STEP_HIDE        => self::hidePosts($userId),
            self::STEP_THREADS     => self::leaveThreads($userId),
            self::STEP_MESSAGES    => self::eraseMessages($userId),
            self::STEP_NOTICES     => self::eraseNotices($userId),
            self::STEP_POSTS       => self::erasePosts($userId),
            self::STEP_ON_PROFILE  => self::erasePostsOnProfile($userId),
            self::STEP_PHOTOS      => self::erasePhotos($userId),
            self::STEP_MEMBERSHIPS => self::eraseMemberships($userId),
            self::STEP_MENTIONS    => self::replaceMentions($userId, $displayName),
            self::STEP_EXPORTS     => self::eraseExports($userId),
            default                => self::eraseOwnRows($userId),
        };
    }

    /**
     * On WordPress's `deleted_user`: the follow rows go, on both sides, so nobody's number of watchers
     * counts somebody who is gone.
     *
     * The account is already deleted, so a failure is logged and stops nothing. The rows are also in
     * {@see PeepSoMemberErasureRepository::OWN_ROWS}: whoever runs all the {@see STEPS} on a deletion
     * takes this action off, as it needs no second run.
     */
    public static function onDeletedUser(int $userId): void
    {
        $answer = self::REFUSED;
        if ($userId > 0 && MemberFolders::isGone($userId)) {
            $until = microtime(true) + self::SECONDS_AT_ONCE;
            do {
                $answer = self::eraseFollows($userId);
            } while ($answer === self::MORE && microtime(true) < $until);
        }
        if ($answer !== self::DONE) {
            Logger::warning('[bcc-core] a deleted member\'s follow rows were not all removed', ['answer' => $answer]);
        }
    }

    /** @return self::DONE|self::MORE|self::FAILED */
    private static function eraseFollows(int $userId): string
    {
        $ids = PeepSoMemberErasureRepository::followIdsOf($userId, self::FOLLOW_BATCH);
        if ($ids === null || PeepSoMemberErasureRepository::deleteFollows($ids) === false) {
            return self::FAILED;
        }

        return count($ids) < self::FOLLOW_BATCH ? self::DONE : self::MORE;
    }

    /**
     * Failed sign-ins, kept by the name that was typed. The names (login, email, handle) can only be
     * read while the account exists, so the caller passes them in.
     *
     * @param list<string> $names
     * @return self::DONE|self::FAILED
     */
    public static function eraseFailedSignIns(array $names): string
    {
        return PeepSoMemberErasureRepository::deleteFailedSignIns($names) === false ? self::FAILED : self::DONE;
    }

    /**
     * Posts and comments out of sight, newest first. They get the status a member's own delete gives
     * them, which no feed, profile, post page or comment list reads.
     *
     * Not through wp_update_post(): its hooks would work on each post, and a moment later it is deleted
     * for good. The caller drops the stored first feed page and the search answers.
     *
     * @return self::DONE|self::MORE|self::FAILED
     */
    private static function hidePosts(int $userId): string
    {
        $ids = PeepSoMemberErasureRepository::visiblePostIdsBy($userId, self::BATCH);
        if ($ids === null || PeepSoMemberErasureRepository::hidePosts($ids, $userId) === false) {
            return self::FAILED;
        }
        foreach ($ids as $id) {
            clean_post_cache($id);
        }

        return count($ids) < self::BATCH ? self::DONE : self::MORE;
    }

    /**
     * When nobody with an account is left in a thread, the whole thread goes.
     *
     * @return self::DONE|self::MORE|self::FAILED
     */
    private static function leaveThreads(int $userId): string
    {
        $threads = PeepSoMemberErasureRepository::threadsOf($userId, self::BATCH);
        if ($threads === null) {
            return self::FAILED;
        }
        $kept = PeepSoMemberErasureRepository::threadsWithSomeoneLeft(array_column($threads, 'root'));
        if ($kept === null) {
            return self::FAILED;
        }

        $pairs  = [];
        $groups = [];
        $empty  = [];
        foreach ($threads as $thread) {
            if ($thread['root'] <= 0) {
                $groups[] = $thread['key']; // It belongs to no thread, so only this row goes.
            } elseif (!in_array($thread['root'], $kept, true)) {
                $empty[$thread['root']] = true;
            } elseif ($thread['is_group']) {
                $groups[] = $thread['key'];
            } else {
                $pairs[] = $thread['key'];
            }
        }

        $pairsLeft  = PeepSoMemberErasureRepository::leaveThreads($pairs, false);
        $groupsLeft = PeepSoMemberErasureRepository::leaveThreads($groups, true);
        if ($pairsLeft === false || $groupsLeft === false) {
            return self::FAILED;
        }

        foreach (array_keys($empty) as $rootId) {
            $answer = self::deleteThread($rootId);
            if ($answer !== self::DONE) {
                return $answer;
            }
        }

        return count($threads) < self::BATCH ? self::DONE : self::MORE;
    }

    /**
     * The participants go last: they are how an interrupted run finds the thread again.
     *
     * @return self::DONE|self::MORE|self::FAILED
     */
    private static function deleteThread(int $rootId): string
    {
        $ids = PeepSoMemberErasureRepository::threadPostIds($rootId, self::POST_BATCH);
        if ($ids === null || !self::deleteMessagePosts($ids)) {
            return self::FAILED;
        }
        if (count($ids) === self::POST_BATCH) {
            return self::MORE;
        }

        return PeepSoMemberErasureRepository::deleteThreadParticipants($rootId) === false ? self::FAILED : self::DONE;
    }

    /**
     * The text goes last: the author on the row is how an interrupted run finds the message again.
     *
     * @return self::DONE|self::MORE|self::FAILED
     */
    private static function eraseMessages(int $userId): string
    {
        $ids = PeepSoMemberErasureRepository::postIdsBy($userId, [PeepSoMemberErasureRepository::TYPE_MESSAGE], self::BATCH);
        if (
            $ids === null
            || PeepSoMemberErasureRepository::deletePostMeta($ids) === false
            || PeepSoMemberErasureRepository::deleteMessageActivities($ids) === false
            || PeepSoMemberErasureRepository::blankMessages($ids, $userId) === false
        ) {
            return self::FAILED;
        }
        foreach ($ids as $id) {
            clean_post_cache($id);
        }

        return count($ids) < self::BATCH ? self::DONE : self::MORE;
    }

    /**
     * "Joined" and "left" lines in a thread.
     *
     * @return self::DONE|self::MORE|self::FAILED
     */
    private static function eraseNotices(int $userId): string
    {
        $ids = PeepSoMemberErasureRepository::postIdsBy($userId, [PeepSoMemberErasureRepository::TYPE_NOTICE], self::POST_BATCH);
        if ($ids === null || !self::deleteMessagePosts($ids)) {
            return self::FAILED;
        }

        return count($ids) < self::POST_BATCH ? self::DONE : self::MORE;
    }

    /** @param list<int> $ids */
    private static function deleteMessagePosts(array $ids): bool
    {
        if (PeepSoMemberErasureRepository::deleteMessageActivities($ids) === false || PeepSoMemberErasureRepository::deleteInboxRowsOf($ids) === false) {
            return false;
        }

        return self::deletePosts($ids) === [];
    }

    /**
     * Posts and comments, with everything that hangs on them, and other members' plain reposts of
     * them. A plain repost has no words of its own; a quote has, so it stays.
     *
     * @return self::DONE|self::MORE|self::FAILED
     */
    private static function erasePosts(int $userId): string
    {
        $postIds = PeepSoMemberErasureRepository::postIdsBy($userId, [PeepSoMemberErasureRepository::TYPE_POST, PeepSoMemberErasureRepository::TYPE_COMMENT], self::POST_BATCH);
        if ($postIds === null) {
            return self::FAILED;
        }
        $activities = PeepSoMemberErasureRepository::activitiesOf($postIds, $userId);
        if ($activities === null) {
            return self::FAILED;
        }

        // Before the originals: without the original's activity id its reposts cannot be found.
        $reposts = PeepSoMemberErasureRepository::plainRepostsOf(array_column($activities, 'act_id'), self::POST_BATCH);
        if ($reposts === null || !self::deleteWithRows(array_column($reposts, 'post_id'), $reposts)) {
            return self::FAILED;
        }
        if (count($reposts) === self::POST_BATCH) {
            return self::MORE;
        }

        // Now, because the photo rows go with their post (bcc-trust removes the files on WordPress's
        // delete hook), and without them these rows cannot be found any more.
        $photoIds = PeepSoMemberErasureRepository::photoIdsOfPosts($postIds, $userId);
        if ($photoIds === null || !self::deletePhotoActivities($photoIds, $userId)) {
            return self::FAILED;
        }
        // A post with no row that is surely its own: a draft, or a photo has its number.
        $unclear = array_values(array_diff($postIds, array_column($activities, 'post_id')));
        if (PeepSoMemberErasureRepository::clearIpOfPhotoRows($unclear, true) === false) {
            return self::FAILED;
        }

        if (!self::deleteWithRows($postIds, $activities)) {
            return self::FAILED;
        }

        return count($postIds) < self::POST_BATCH ? self::DONE : self::MORE;
    }

    /**
     * What others wrote on this member's profile. It was written to the member, and nobody can open the
     * profile any more. Comments under it stay, as they do under the member's own posts.
     *
     * @return self::DONE|self::MORE|self::FAILED
     */
    private static function erasePostsOnProfile(int $userId): string
    {
        $rows = PeepSoMemberErasureRepository::profilePostsOn($userId, self::POST_BATCH);
        if ($rows === null || !self::deleteWithRows(array_column($rows, 'post_id'), $rows)) {
            return self::FAILED;
        }

        return count($rows) < self::POST_BATCH ? self::DONE : self::MORE;
    }

    /**
     * The activity rows outlive the posts by one statement, because WordPress's delete hooks look
     * them up. They are emptied first, so an interruption in between leaves nothing personal.
     *
     * @param list<int> $postIds
     * @param list<array{act_id: int, post_id: int}> $activities
     */
    private static function deleteWithRows(array $postIds, array $activities): bool
    {
        $actIds = array_column($activities, 'act_id');
        if (PeepSoMemberErasureRepository::blankActivities($actIds) === false || !PeepSoMemberErasureRepository::deleteAttachedRows($actIds, $postIds)) {
            return false;
        }
        $left = self::deletePosts($postIds);
        if ($left === null) {
            return false;
        }
        $gone = array_filter($activities, static fn (array $row): bool => !in_array($row['post_id'], $left, true));

        return PeepSoMemberErasureRepository::deleteActivities(array_values(array_column($gone, 'act_id'))) !== false && $left === [];
    }

    /**
     * Through WordPress, so its caches and our own hooks follow (stored pictures, reach counters).
     *
     * @param list<int> $ids
     * @return list<int>|null the posts that are still there; null when that could not be read
     */
    private static function deletePosts(array $ids): ?array
    {
        foreach ($ids as $id) {
            wp_delete_post($id, true);
        }

        return PeepSoMemberErasureRepository::existingPosts($ids);
    }

    /**
     * The activity rows of these photos, with everything that hangs on them.
     *
     * @param list<int> $photoIds
     */
    private static function deletePhotoActivities(array $photoIds, int $userId): bool
    {
        $rows = PeepSoMemberErasureRepository::photoActivitiesOf($photoIds, $userId);
        if ($rows === null) {
            return false;
        }
        $actIds = array_column($rows, 'act_id');
        // Another member's photo post has this photo's number. Two rows: nothing says which is whose.
        // One: it is theirs, because a post always has a row and a photo in a comment or message none.
        $unclear = array_values(array_diff($photoIds, array_column($rows, 'post_id')));

        return PeepSoMemberErasureRepository::clearIpOfPhotoRows($unclear, false) !== false
            && PeepSoMemberErasureRepository::deleteAttachedRows($actIds, [])
            && PeepSoMemberErasureRepository::deleteRowsOnPhotos($photoIds)
            && PeepSoMemberErasureRepository::deleteActivities($actIds) !== false;
    }

    /**
     * Photo and album rows. The files of a photo post are found through these rows when the post is
     * deleted, so a post that is still there means: not finished, run the posts again first.
     *
     * @return self::DONE|self::MORE|self::FAILED
     */
    private static function erasePhotos(int $userId): string
    {
        $posts = PeepSoMemberErasureRepository::postIdsBy($userId, [PeepSoMemberErasureRepository::TYPE_POST], 1);
        if ($posts !== []) {
            return self::FAILED;
        }

        $photoIds = PeepSoMemberErasureRepository::photoIdsOf($userId, self::BATCH);
        if (
            $photoIds === null
            || !self::deletePhotoActivities($photoIds, $userId)
            || PeepSoMemberErasureRepository::deletePhotos($photoIds) === false
        ) {
            return self::FAILED;
        }
        if (count($photoIds) === self::BATCH) {
            return self::MORE;
        }

        return PeepSoMemberErasureRepository::deleteAlbumsOf($userId) === false ? self::FAILED : self::DONE;
    }

    /**
     * Memberships, invitations and requests. An owner's community or page stays, without an owner.
     *
     * PeepSo's "left the group" events are NOT fired: they would write new rows about the member.
     *
     * @return self::DONE|self::MORE|self::FAILED
     */
    private static function eraseMemberships(int $userId): string
    {
        $more = false;
        foreach ([PeepSoMemberErasureRepository::GROUPS, PeepSoMemberErasureRepository::PAGES] as $kind) {
            $owned = PeepSoMemberErasureRepository::ownedIds($kind, $userId, self::BATCH);
            if ($owned === null || PeepSoMemberErasureRepository::clearOwner($kind, $owned, $userId) === false) {
                return self::FAILED;
            }
            foreach ($owned as $id) {
                clean_post_cache($id);
            }

            $rows     = PeepSoMemberErasureRepository::membershipsOf($kind, $userId, self::BATCH);
            $existing = $rows === null ? null : PeepSoMemberErasureRepository::existingPosts(array_column($rows, 'id'));
            if ($rows === null || $existing === null || PeepSoMemberErasureRepository::forgetInviter($kind, $userId) === false) {
                return self::FAILED;
            }
            // Counted without the member BEFORE the row goes, so an interruption cannot leave a wrong number.
            foreach ($rows as $row) {
                if (!in_array($row['id'], $existing, true)) {
                    continue; // The community or page is gone, so there is no count to keep.
                }
                $status = in_array($row['status'], self::COUNTED_STATUSES, true) ? $row['status'] : '';
                $total  = PeepSoMemberErasureRepository::countWithout($kind, $row['id'], $userId, $status);
                if ($total === null) {
                    return self::FAILED;
                }
                // `false` also means "it already was that number", so the stored number decides.
                if (
                    update_post_meta($row['id'], $total['key'], $total['count']) === false
                    && (string) get_post_meta($row['id'], $total['key'], true) !== (string) $total['count']
                ) {
                    return self::FAILED;
                }
            }
            if (PeepSoMemberErasureRepository::deleteMemberships($kind, array_column($rows, 'id'), $userId) === false) {
                return self::FAILED;
            }
            $more = $more || count($owned) === self::BATCH || count($rows) === self::BATCH;
        }

        return $more ? self::MORE : self::DONE;
    }

    /**
     * One table that fails does not keep the others from being cleaned.
     *
     * @return self::DONE|self::FAILED
     */
    private static function eraseOwnRows(int $userId): string
    {
        $ok = PeepSoMemberErasureRepository::deleteRowsOnProfile($userId);
        foreach (PeepSoMemberErasureRepository::OWN_ROWS as [$suffix, $column]) {
            $ok = PeepSoMemberErasureRepository::deleteOwnRows($suffix, $column, $userId) !== false && $ok;
        }

        return $ok ? self::DONE : self::FAILED;
    }

    /**
     * Mentions in what OTHER members wrote. Only the mention changes, never another character of theirs.
     *
     * Not through wp_update_post(): that would filter the text, change its edit date and notify people.
     * A text that fails does not keep the others from being done, and is found again by the next run.
     *
     * @return self::DONE|self::MORE|self::FAILED
     */
    private static function replaceMentions(int $userId, string $displayName): string
    {
        $pattern = self::mentionPattern($userId, $displayName);
        $failed  = false;
        $changed = 0;
        foreach (array_keys(PeepSoMemberErasureRepository::TEXTS) as $table) {
            $after = 0;
            do {
                $rows = PeepSoMemberErasureRepository::textsThatMayMention($table, $userId, $after, self::BATCH);
                if ($rows === null) {
                    $failed = true;
                    break;
                }
                foreach ($rows as $row) {
                    $after = $row['id'];
                    $new   = [];
                    foreach ($row['texts'] as $column => $text) {
                        $replaced = $table === PeepSoMemberErasureRepository::TEXTS_OF_META
                            ? self::replaceInJson($pattern, $text)
                            : preg_replace($pattern, self::DELETED_MEMBER, $text);
                        if ($replaced === null) {
                            $failed = true;
                        } elseif ($replaced !== $text) {
                            $new[$column] = $replaced;
                        }
                    }
                    if ($new === []) {
                        continue; // Another member's number that looks alike.
                    }
                    $changed++;
                    $failed = !PeepSoMemberErasureRepository::replaceTexts($table, $row['id'], $row['texts'], $new) || $failed;
                    if ($row['post'] > 0) {
                        clean_post_cache($row['post']);
                    }
                }
            } while (count($rows) === self::BATCH && $changed < self::BATCH);

            if ($changed >= self::BATCH) {
                return $failed ? self::FAILED : self::MORE;
            }
        }

        return $failed ? self::FAILED : self::DONE;
    }

    /**
     * The same in a field that holds JSON: text by text, so a "(" that is never closed can't take
     * anything of the next text with it.
     *
     * A field that is no JSON any more is shown nowhere, but the name is still in it: it is done as one text.
     */
    private static function replaceInJson(string $pattern, string $json): ?string
    {
        $value = json_decode($json, true);
        if (!is_array($value)) {
            return preg_replace($pattern, self::DELETED_MEMBER, $json);
        }
        $found  = false;
        $failed = false;
        array_walk_recursive($value, static function (mixed &$text) use ($pattern, &$found, &$failed): void {
            if (!is_string($text)) {
                return;
            }
            $new    = preg_replace($pattern, self::DELETED_MEMBER, $text);
            $failed = $failed || $new === null;
            $found  = $found || $new !== $text;
            $text   = $new;
        });
        if ($failed) {
            return null;
        }
        if (!$found) {
            return $json;
        }
        $new = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return $new === false ? null : $new;
    }

    /**
     * A mention is stored as `@peepso_user_<id>(<name>)`. The pattern is the one of PeepSo's
     * classes/tags.php and bcc-trust's MentionExtractor, for this one number.
     *
     * Both end the name at the first ")", so of "Jane (CEO) Doe" the last part would stay in the text.
     * When the name is known and stands there EXACTLY, all of it goes. Otherwise the rest stays: what
     * follows could be the author's own words.
     */
    private static function mentionPattern(int $userId, string $displayName): string
    {
        $whole = '';
        if (str_contains($displayName, ')')) {
            $forms = array_map(static fn (string $form): string => preg_quote($form, '/'), self::storedForms($displayName));
            $whole = '\((?-i:' . implode('|', $forms) . ')\)|';
        }

        return '/@peepso_user_[a-z]*0*' . $userId . '(?!\d)(?:' . $whole . '\([^)]+\))?/i';
    }

    /**
     * How a name can stand in a stored text.
     *
     * The account itself holds it with "&", "<" and ">" as entities, while the mention was made from the
     * name as people read it, so both are tried.
     *
     * @return list<string>
     */
    private static function storedForms(string $displayName): array
    {
        $forms = [];
        foreach ([$displayName, html_entity_decode($displayName, ENT_QUOTES | ENT_HTML5, 'UTF-8')] as $name) {
            // An article's extra fields are JSON, and those saved without wp_slash() lost their
            // backslashes: an accent stands there as "u00eb".
            $json  = substr((string) json_encode($name), 1, -1);
            $forms = [
                ...$forms,
                $name,
                htmlspecialchars($name, ENT_QUOTES),   // PeepSo, a comment
                htmlspecialchars($name, ENT_NOQUOTES), // WordPress's cleaning
                // bcc-trust, an article's title, excerpt and text: PlainTextFields::textToStore()
                strtr($name, ['&' => '&amp;amp;', '<' => '&amp;lt;', '>' => '&amp;gt;']),
                $json,
                stripslashes($json),
            ];
        }

        return array_values(array_unique(array_filter($forms, static fn (string $form): bool => $form !== '')));
    }

    /**
     * PeepSo's data-export files. The requests go first (own rows does this too): PeepSo's job runs every
     * few minutes and would write a new export for one that is still open.
     *
     * @return self::DONE|self::FAILED
     */
    private static function eraseExports(int $userId): string
    {
        if (PeepSoMemberErasureRepository::deleteOwnRows('peepso_gdpr_request_data', 'request_user_id', $userId) === false) {
            return self::FAILED;
        }
        $status = MemberFolders::removeExportsFor($userId)['status'];

        return in_array($status, [MemberFileRemover::REMOVED, MemberFileRemover::MISSING], true) ? self::DONE : self::FAILED;
    }
}
