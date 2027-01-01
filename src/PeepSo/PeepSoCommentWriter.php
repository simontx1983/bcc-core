<?php
/**
 * PeepSoCommentWriter — thin wrapper around PeepSoActivity::add_comment
 * for create + WP's wp_delete_post for remove.
 *
 * BCC must NOT INSERT directly into peepso_activities for comments
 * (single-graph rule, mirrors PeepSoReactionWriter / PeepSoFollowWriter).
 * PeepSo's add_comment owns:
 *   - content sanitization (htmlspecialchars + strip_content). Its
 *     site_status_limit cut is kept away from our text, see wholeText()
 *   - permission check on the parent post owner (PeepSo::check_permissions
 *     with PERM_COMMENT)
 *   - the `peepso_disable_comments` post-meta gate on the parent
 *   - notification fan-out to author + post followers
 *   - the `peepso_after_add_comment` action hook other plugins listen to
 *
 * Bypassing add_comment would silently break all of those concerns,
 * so this writer is the only allowed write path from BCC.
 *
 * Contract:
 *   - addComment(int $parentPostId, int $authorId, string $content, int $parentModuleId, bool $hasMedia = false): int
 *       Creates a comment on the parent wp_post. `$parentPostId` is
 *       the parent activity's `act_external_id` (the parent's
 *       wp_posts.ID), NOT its act_id. `$parentModuleId` is the
 *       parent activity's `act_module_id` — the SMALLINT PeepSo uses
 *       to disambiguate which module owns the post (1 for status,
 *       4 for photos, 30 for polls, 6661 for blog posts, etc.).
 *       PeepSo's `add_comment` needs this to find the parent
 *       activity row via `get_activity_data($postId, $moduleId)`;
 *       defaulting to MODULE_ID=1 (status) silently fails on every
 *       other kind. Returns the new comment's wp_posts.ID on success,
 *       0 on failure.
 *
 *       `$hasMedia` (§3.5, bcc-trust media-only comments): PeepSo
 *       predates that feature and always requires non-empty content —
 *       both its own internal check and its content-sanitizer's
 *       "empty after strip" rejection (see the class doc below) fire
 *       on a literal empty string, regardless of whether the caller
 *       considers the comment complete because it carries an
 *       attachment. When `$content` is empty/whitespace-only AND
 *       `$hasMedia` is true, EMPTY_BODY_PLACEHOLDER is written instead
 *       so PeepSo's write path succeeds; CommentRepository strips it
 *       back out on read so it never reaches the API response.
 *
 *   - deleteComment(int $commentPostId): bool
 *       Soft-deletes the comment by trashing the wp_post (post_status
 *       transitions to 'trash'). PeepSo's read paths filter on
 *       post_status='publish' so trashed comments disappear from
 *       feeds without breaking referential integrity.
 *
 *       Caller is responsible for authorization — this method does
 *       NOT check whether $viewerId owns the comment. Use
 *       CommentRepository::getCommentAuthorId() before calling.
 *
 * Returns false / 0 on:
 *   - PeepSoActivity class missing (PeepSo deactivated)
 *   - invalid IDs (zero or negative)
 *   - PeepSoActivity::add_comment refusal (parent comments disabled,
 *     parent owner blocked the commenter, content empty after strip)
 *
 * @package BCC\Core\PeepSo
 * @since v1.5 (2026-05, hybrid PeepSo-proxy comments)
 */

namespace BCC\Core\PeepSo;

if (!defined('ABSPATH')) {
    exit;
}

final class PeepSoCommentWriter
{
    /**
     * Written in place of empty comment text when a media-only comment
     * (§3.5, bcc-trust) has no body — see the `$hasMedia` contract note
     * above. A zero-width space rather than a plain space specifically
     * because PHP/MySQL `trim()` only strips ASCII whitespace, so a
     * plain space would fail the exact same "empty after trim" checks
     * this exists to route around; a ZWSP survives that class of check
     * while staying invisible. Unverified against PeepSo's own
     * content-sanitizer internals (no access to its source from here) —
     * if comments still fail with this in place, that sanitizer may be
     * stripping it too and a different bypass would be needed.
     */
    public const EMPTY_BODY_PLACEHOLDER = "\u{200B}";

    /**
     * Create a comment on the given parent post.
     *
     * @param int    $parentPostId    Parent activity's act_external_id (wp_posts.ID).
     * @param int    $authorId        Commenter's user ID.
     * @param string $content         Raw comment body — PeepSo will sanitize.
     * @param int    $parentModuleId  Parent activity's act_module_id (SMALLINT).
     *                                MUST be the value stored on the parent's
     *                                peepso_activities row, not a guess —
     *                                PeepSo looks up the parent via
     *                                (act_external_id, act_module_id) and
     *                                returns FALSE if the pair doesn't
     *                                resolve.
     * @param bool   $hasMedia        §3.5 — true when the comment carries a
     *                                photo attachment or GIF, so empty
     *                                `$content` is still a complete comment
     *                                (see EMPTY_BODY_PLACEHOLDER above).
     * @return int wp_posts.ID of the new comment, 0 on failure.
     */
    public static function addComment(
        int $parentPostId,
        int $authorId,
        string $content,
        int $parentModuleId,
        bool $hasMedia = false
    ): int {
        $trimmedContent = trim($content);
        if ($parentPostId <= 0 || $authorId <= 0 || $parentModuleId <= 0 || ($trimmedContent === '' && !$hasMedia)) {
            return 0;
        }
        if (!class_exists('PeepSoActivity')) {
            \BCC\Core\Observability\DegradationMetrics::record('peepso_absence', 'comment_writer_add');
            static $loggedOnce = false;
            if (!$loggedOnce) {
                \BCC\Core\Log\Logger::warning('[bcc-core] PeepSo not loaded — degraded path in ' . __METHOD__);
                $loggedOnce = true;
            }
            return 0;
        }

        // Media-only comment: substitute the placeholder so PeepSo's own
        // non-empty-content requirement is satisfied (see
        // EMPTY_BODY_PLACEHOLDER doc). Otherwise the member's text
        // goes in whole, backslashes too — PeepSo owns sanitizing it.
        $writeContent = $trimmedContent === ''
            ? self::EMPTY_BODY_PLACEHOLDER
            : PeepSoAddPostGuard::keepBackslashes($content);

        // PeepSoActivity is a singleton with a get_instance() pattern.
        // The method returns the new comment's post.ID on success, or
        // FALSE on permission/disable/empty failures (see activity.php
        // line 361 — it doesn't throw).
        //
        // `module_id` in $extra makes PeepSo's add_comment look up the
        // parent via the right (post_id, module_id) pair. Without it,
        // PeepSo defaults to PeepSoActivity::MODULE_ID = 1 (status),
        // which fails for every other kind (photo=4, poll=30, blog=6661,
        // etc.).
        // ⚠⚠ F-361 — through the GUARD, never straight to add_comment.
        // `add_comment()` fires `peepso_after_add_comment`, and
        // `PeepSoPagesPlugin::after_add_comment` (peepso-pages/pages.php:3097)
        // reads `post_as_page` from the REQUEST — query string first — so any
        // member commenting on a page's post could have their comment render
        // as authored BY the page. The photos and giphy comment listeners
        // read the request the same way.
        //
        // Two listeners are kept, and neither reads the request: the
        // root-post `post_modified` bump (so replies still resurface a
        // thread) and the anonymous-OP marker (dropping that one would
        // de-anonymise an anonymous poster's own replies). @mentions are NOT
        // kept (F-423): BCC's own NotificationDispatcher notifies them,
        // gated on the parent post's audience; see {@see PeepSoAddPostGuard}.
        $result = PeepSoAddPostGuard::aroundHooks(
            [PeepSoAddPostGuard::HOOK_COMMENT],
            [
                PeepSoAddPostGuard::KEEP_COMMENT_BUMP,
                PeepSoAddPostGuard::KEEP_COMMENT_ANON_OP,
            ],
            [], // a comment drives nothing through the request
            static fn () => self::wholeText($writeContent, static fn () => \PeepSoActivity::get_instance()->add_comment(
                $parentPostId,
                $authorId,
                $writeContent,
                ['module_id' => $parentModuleId]
            ))
        );

        if ($result === false || !is_int($result)) {
            return 0;
        }
        if ($result <= 0) {
            return 0;
        }

        // Backstop. ⚠ STRIPS rather than deletes — see
        // PeepSoAddPostGuard::stripForgedStamps(): the comment is the
        // member's own words, and the destructive path would take nested
        // replies and likes with it. The return value is ignored on purpose;
        // the forgery is already undone and the comment is legitimate.
        PeepSoAddPostGuard::stripForgedStamps($result);

        return $result;
    }

    /**
     * Runs one comment write with PeepSo's `site_status_limit` high enough
     * for this text, so the caller's own limit is the only one.
     *
     * add_comment() cuts the escaped text at that many BYTES, not characters.
     * A character takes up to four bytes and an escaped quotation mark six,
     * so six times the text's bytes always fits it whole. The site's own
     * setting is only ever raised, only for this one write, and it is back
     * when the write returns or throws. add_post() and the message writers
     * don't cut.
     *
     * @template TResult
     * @param callable(): TResult $write
     * @return TResult
     */
    private static function wholeText(string $text, callable $write)
    {
        $raise = static fn (mixed $limit): int => max(is_numeric($limit) ? (int) $limit : 0, 6 * strlen($text));

        add_filter('peepso_filter_get_option_site_status_limit', $raise, PHP_INT_MAX);
        try {
            return $write();
        } finally {
            remove_filter('peepso_filter_get_option_site_status_limit', $raise, PHP_INT_MAX);
        }
    }

    /**
     * Soft-delete a comment by trashing its wp_post. PeepSo's read
     * paths (and BCC's CommentRepository) filter on post_status =
     * 'publish' so the comment disappears from view immediately.
     *
     * Trashing rather than wp_delete_post(force=true) preserves the
     * peepso_activities row + any moderation/audit history. PeepSo's
     * own delete_post() walks the activity row and removes both, but
     * also deletes nested replies + likes — heavy-handed for a
     * "viewer removed their own comment" path.
     */
    public static function deleteComment(int $commentPostId): bool
    {
        if ($commentPostId <= 0) {
            return false;
        }

        // ⚠⚠ F-361 — PIN-ONLY, AND A TRASH IS NOT EXEMPT.
        //
        // This looks like it should be out of scope: nothing is being
        // created, and the three request-reading listeners are usually
        // described as running on an INSERT. They run here too.
        // `wp_trash_post()` calls `wp_update_post()` in its own body
        // (wp-includes/post.php), `wp_update_post()` calls
        // `wp_insert_post()`, and that fires the `wp_insert_post` action at
        // :5204 with `$update = true`. Traced, not assumed.
        //
        // ⚠ A TRASH is a post write: `wp_trash_post()` reaches the
        // `wp_insert_post` action, where third-party listeners run and read
        // request input. A listener that appears to opt out by payload may
        // still fire on this path, so "it would not do anything here" is not
        // a reason to leave the write unpinned. Details are with the security review (private tracker).
        //
        // The consequence here is smaller than on a create — the row is
        // being trashed — but an untrash would restore it carrying whatever
        // was stamped, and the invariant is worth more than the
        // case-by-case judgment: EVERY BCC post write goes through
        // `pinOnly`, so the guard test can be mechanical and its allowlist
        // can stay empty. {@see PeepSoAddPostGuard::pinOnly()}.
        $trashed = PeepSoAddPostGuard::pinOnly(
            [], // removing a comment drives nothing through the request
            static fn () => wp_trash_post($commentPostId)
        );

        return $trashed !== false && $trashed !== null;
    }
}
