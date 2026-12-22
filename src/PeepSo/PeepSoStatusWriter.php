<?php
/**
 * PeepSoStatusWriter — thin wrapper around PeepSo's official status
 * write API per the §C2 / §A3 single-graph rule.
 *
 * BCC must NOT INSERT directly into peepso_activities for native
 * status posts — PeepSo owns the write path:
 *   - creates the peepso-activity-status CPT row (via wp_insert_post)
 *   - inserts the activity_stream row (act_module_id=PeepSoActivity::MODULE_ID,
 *     stored as the integer 1 — NOT the string 'status'; act_module_id is
 *     a numeric column despite BCC-owned modules using string keys like
 *     'review'/'watch_batch')
 *   - fires `peepso_activity_after_add_post`
 *   - dispatches notifications (when owner != author)
 *   - bookkeeping for post-meta + activity-stream cache
 *
 * This wrapper delegates to `PeepSoActivity::add_post()` (the same
 * method PeepSo's own Compose UI calls) and surfaces the resulting
 * wp_post ID + act_id pair to callers. Callers may then fire BCC's
 * own §A3 event (`bcc_post_created`) layered on top.
 *
 * V1 scope: status posts on the actor's own wall only (owner ===
 * author). Wall-of-other support is deferred — the Composer surface
 * doesn't expose that path until §D3 lands.
 *
 * @package BCC\Core\PeepSo
 * @since V1 (2026-04, §D1 Composer status posts)
 */

namespace BCC\Core\PeepSo;

if (!defined('ABSPATH')) {
    exit;
}

final class PeepSoStatusWriter
{
    /**
     * Return shape:
     *   - ['ok' => true,  'post_id' => int, 'act_id' => int]    success
     *   - ['ok' => false, 'reason' => 'unavailable']            PeepSo deactivated
     *   - ['ok' => false, 'reason' => 'forbidden']              PeepSo permission check failed
     *   - ['ok' => false, 'reason' => 'empty_content']          stripped content was empty
     *   - ['ok' => false, 'reason' => 'persist_failed']         wp_insert_post or activity insert failed
     *   - ['ok' => false, 'reason' => 'hijacked']               a PeepSo listener stamped the post; it was deleted
     *
     * ⚠ `empty_content` is NOT returned when $repostOfRootActId > 0. A bare
     * repost with no comment is a legitimate post, and PeepSo agrees — its
     * own `add_post` refuses empty content only when there is no repost
     * either (activity.php:163-165). The guard is relaxed in exactly that
     * shape rather than removed.
     */
    /**
     * Create a status post on $authorId's own wall, or on a group wall
     * when $groupId > 0.
     *
     * The wp_post is created with post_type = peepso-post and
     * post_status = publish. The activity row is inserted with
     * act_module_id = PeepSoActivity::MODULE_ID (integer 1) and
     * act_external_id pointing at the post id — the same shape PeepSo's
     * own UI produces.
     *
     * Group-wall write path: when $groupId > 0 the caller has already
     * verified existence + viewer membership upstream (PostsService
     * gates via {@see GroupsService::resolveGroupAccess}). We do NOT
     * pass $groupId to PeepSo's `add_post` as the `$owner` parameter:
     * `PeepSoActivity::add_post` runs `PeepSo::check_permissions($owner,
     * PERM_POST, $author)`, which interprets `$owner` as a user_id
     * (resolves via `get_user_meta`) — passing a group_id there would
     * cause `check_permissions` to deny the write almost universally.
     *
     * Instead we use PeepSo's documented integration surface for
     * group-scoped posts — write the post normally, then stamp
     * `peepso_group_id` post-meta and fire `peepso_groups_new_post`.
     * That mirrors what PeepSoGroupsPlugin::after_add_post does at
     * peepso-groups/groups.php:1600 when its $_POST-driven flow fires.
     * Driving PeepSo's routing keys through the request superglobals here
     * was considered but rejected — it would still work, but would
     * leak group state into request superglobals AND collide with
     * `module_id` driving when this writer is shared with future
     * group-photo / group-gif paths. Stamping the post-meta directly
     * is the smaller seam that satisfies all read-side consumers
     * (FeedRankingService::hydrateGroupContexts, /groups/{id}/feed,
     * group-followers notifications via the action) uniformly.
     *
     * @return array{ok: true, post_id: int, act_id: int}|array{ok: false, reason: string}
     */
    public static function createSelfStatus(
        int $authorId,
        string $content,
        int $groupId = 0,
        string $visibility = 'members_only',
        int $repostOfRootActId = 0
    ): array {
        if ($authorId <= 0) {
            return ['ok' => false, 'reason' => 'forbidden'];
        }
        if (!class_exists('PeepSoActivity')) {
            \BCC\Core\Observability\DegradationMetrics::record('peepso_absence', 'status_writer_create');
            static $loggedOnce = false;
            if (!$loggedOnce) {
                \BCC\Core\Log\Logger::warning('[bcc-core] PeepSo not loaded — degraded path in ' . __METHOD__);
                $loggedOnce = true;
            }
            return ['ok' => false, 'reason' => 'unavailable'];
        }
        $stripped = trim($content);
        if ($stripped === '' && $repostOfRootActId <= 0) {
            return ['ok' => false, 'reason' => 'empty_content'];
        }

        // PeepSo's add_post is an instance method — fetch the singleton
        // via the same accessor PeepSo's UI uses.
        $activity = \PeepSoActivity::get_instance();

        // F-291 — honour the member's DEFAULT POST AUDIENCE on their own
        // wall. Without `act_access` in $extra, PeepSo falls back to the
        // author's PROFILE accessibility (activity.php:232) and then
        // OVERWRITES `peepso_last_used_post_privacy` with that value
        // (:260), so the stored setting was not merely ignored — it was
        // clobbered by the next post, and the member watched their own
        // choice revert.
        //
        // Passing the stored value makes that overwrite a no-op, because
        // what PeepSo writes back is what we just handed it. That is why
        // this fix needs no second field and no migration.
        //
        // ⚠ GROUP POSTS ARE EXCLUDED (user decision, 2026-11-12). Inside
        // a group the ROOM is the audience — the ratified §F-02 carve-out
        // — and a personal default applied there would empty a Hall of
        // the posts of any member who set "only me". Group creates keep
        // PeepSo's existing behaviour exactly.
        $extra = [];

        // F-346 â a REPOST. `$extra['repost']` is the one and only seam into
        // `act_repost_id`: PeepSo reads it at activity.php:153-155, and there
        // is no other way in (`add_activity` lives in bcc-trust and does not
        // reach this column).
        //
        // â  PeepSo stores the chain ROOT, not the id handed to it â it calls
        // `get_repost_root()` first. The parameter is named for that: callers
        // must resolve the root THEMSELVES and pass it, because the
        // once-per-post rule and the 409 have to be keyed on the same value
        // PeepSo will store. Keyed on a submitted repost's own act_id
        // instead, the rule is bypassable by reposting someone's repost.
        //
        // â  Deriving the root needs no recursion despite PeepSo's recursive
        // query: because every repost row already stores the ROOT, one hop is
        // exact â `root = act.act_repost_id > 0 ? act.act_repost_id :
        // act.act_id`.
        if ($repostOfRootActId > 0) {
            $extra['repost'] = $repostOfRootActId;
        }

        if ($groupId <= 0) {
            $audience = self::storedDefaultAudience($authorId);
            if ($audience !== null) {
                $extra['act_access'] = $audience;
            }
        }

        // ⚠⚠ F-361 — the write goes through the GUARD, never straight to
        // add_post. PeepSo's `peepso_activity_after_add_post` listeners read
        // request input and carry no authorization of their own, so the guard
        // pins the request for the duration of the write: only BCC's own
        // arguments reach them. {@see PeepSoAddPostGuard}.
        //
        // @mentions are NOT kept (F-423): BCC's own NotificationDispatcher
        // notifies mentionees, gated on the post's audience. See the class
        // note on PeepSoTags in {@see PeepSoAddPostGuard}.
        $postId = PeepSoAddPostGuard::around(
            [], // nothing kept: every listener on this hook is detached
            [], // a status post drives nothing through the request
            static fn () => $activity->add_post($authorId, $authorId, $stripped, $extra)
        );

        if ($postId === false || (int) $postId <= 0) {
            return ['ok' => false, 'reason' => 'persist_failed'];
        }
        $postId = (int) $postId;

        // Backstop for a detach that did not work: if a listener stamped this
        // post anyway, destroy it and fail rather than serve it as
        // legitimate. ⚠ Runs BEFORE attachToGroup(), which is where BCC
        // applies its OWN, gated stamp — so a stamp seen here is always
        // someone else's. ⚠ It cannot un-send a notification that listener
        // already fired; the detach above is the fix, this is the net.
        $hijacked = PeepSoAddPostGuard::failClosedIfHijacked($postId, $groupId);
        if ($hijacked !== null) {
            return ['ok' => false, 'reason' => $hijacked];
        }

        $actId = self::resolveActIdForPost($postId);
        if ($actId <= 0) {
            // The wp_post landed but the activity row didn't appear.
            // PeepSo logs the underlying error itself; callers should
            // treat this as a soft failure (the post exists, but the
            // feed won't surface it). Surface the post_id so the
            // caller can decide whether to clean up.
            return ['ok' => false, 'reason' => 'persist_failed'];
        }

        if ($groupId > 0 && !self::attachOrDestroy($postId, $groupId, $visibility)) {
            return ['ok' => false, 'reason' => 'persist_failed'];
        }

        return [
            'ok'      => true,
            'post_id' => $postId,
            'act_id'  => $actId,
        ];
    }

    /**
     * The member's stored DEFAULT POST AUDIENCE, or null to leave
     * PeepSo's own behaviour untouched (F-291).
     *
     * Reads `peepso_last_used_post_privacy`, the field BCC's profile-prefs
     * endpoint writes and reads as "default post audience". PeepSo calls
     * it "last used" and rewrites it after every own-wall post; passing it
     * back in is what reconciles the two.
     *
     * ⚠ RETURNS NULL RATHER THAN A DEFAULT in two cases, and both are
     * deliberate:
     *   - UNSET — the member never chose. Inventing a value here would
     *     change the audience of every existing account's next post.
     *   - UNRECOGNISED — a value outside PeepSo's ladder. Writing it would
     *     be worse than ignoring it: §F-02's read gate denies an unknown
     *     level, so the post would be visible to NOBODY, including its
     *     author, with no setting that explains why.
     * In both cases null means "pass no `act_access`", and PeepSo applies
     * the author's profile level exactly as it does today.
     *
     * The ladder is PeepSo's: 10 public, 20 site members, 30 friends,
     * 40 author only (`PeepSo::ACCESS_*`, plus 30 from peepso-friends).
     */
    private static function storedDefaultAudience(int $authorId): ?int
    {
        $raw = get_user_meta($authorId, 'peepso_last_used_post_privacy', true);
        if (!is_scalar($raw)) {
            return null;
        }

        // ⚠ A CLEAN INTEGER ONLY. `(int)` alone reads '10.5' as 10 and so
        // hands back PUBLIC — inventing a PERMISSIVE meaning for a
        // malformed privacy value, which is the one direction never to
        // guess in. ctype_digit also rejects '-10' and any stray text.
        $trimmed = trim((string) $raw);
        if ($trimmed === '' || !ctype_digit($trimmed)) {
            return null;
        }

        $value = (int) $trimmed;

        return in_array($value, [10, 20, 30, 40], true) ? $value : null;
    }

    /**
     * Stamp `peepso_group_id` post-meta and fire `peepso_groups_new_post`
     * so all downstream consumers see this post as group-scoped:
     *
     *   - {@see \BCC\Trust\Core\Services\Feed\FeedRankingService::hydrateGroupContexts}
     *     decorates the FeedItem with the {id, type, verification} block.
     *   - The /groups/{id}/feed endpoint's postmeta-JOIN scoping picks
     *     it up.
     *   - PeepSoGroupsPlugin's group-followers notification handler
     *     (registered against `peepso_groups_new_post` at
     *     peepso-groups/groups.php:543) fans out to followers.
     *   - PeepSo's popular-posts widget cache invalidates (the
     *     `after_add_post` body at line 1630).
     *
     * Mirrors the side effects PeepSoGroupsPlugin::after_add_post would
     * have produced if we'd driven PeepSo's routing keys through the
     * path. We don't drive that path because (a) it would also stamp
     * the post-meta — second source of truth → race risk; (b) the
     * module_id slot conflicts with the photo/gif writers when this
     * helper is reused for future group-photo / group-gif paths.
     *
     * `$visibility` is the per-post visibility marker (members_only |
     * public_group | public_all). It's stamped as `_bcc_post_visibility`
     * post-meta and drives whether the post syndicates to the GLOBAL
     * feed (only `public_all` does — see
     * {@see \BCC\Core\Repositories\PeepSoActivityRepository::getActivities}).
     * Absent meta is treated as `members_only` downstream, so callers
     * that don't care can omit it. Validation of the value set is the
     * caller's responsibility (PostsService clamps it); the writer
     * stores whatever it's given.
     *
     * Each of the three keys keeps EXACTLY ONE row: they are written with
     * {@see \BCC\Core\Repositories\PostMetaRepository::replaceWithOneRow()}
     * (insert, then delete the key's other rows; no read first), never
     * update_post_meta().
     *
     * ⛔ ALL OR NOTHING (F-615, private tracker). When a key could not be
     * written, this logs, REMOVES the post's `peepso_group_id` so the post
     * is not left half-attached, does NOT fire `peepso_groups_new_post`, and
     * answers false. A caller that attaches again then finds the post not
     * attached and attaches it whole, so the group is notified once, when
     * the post is really in it. Visibility and privacy-at-post rows written
     * before the failure are left: without the marker the post is in no
     * group, and the next attach replaces them.
     *
     * ⚠ PRECONDITION: only for a post that is NOT yet in a group. On a
     * failure the marker is removed whoever wrote it. Every caller meets
     * this: the status, photo and GIF writers attach a post they have just
     * created ({@see attachOrDestroy()}), and bcc-trust attaches a blog it
     * has just created, or one its group-facts read says is not attached.
     *
     * The caller decides what false means for the post: the core writers
     * destroy it; bcc-trust puts a blog back to draft.
     *
     * @return bool true when the post is attached: all three keys hold
     *              exactly one row and the group was notified
     */
    public static function attachToGroup(int $postId, int $groupId, string $visibility = 'members_only'): bool
    {
        if ($postId <= 0 || $groupId <= 0) {
            return false;
        }

        $written = [
            'peepso_group_id' => \BCC\Core\Repositories\PostMetaRepository::replaceWithOneRow($postId, 'peepso_group_id', (string) $groupId),
            \BCC\Core\Feed\GroupSyndicationGate::META_VISIBILITY => \BCC\Core\Repositories\PostMetaRepository::replaceWithOneRow(
                $postId,
                \BCC\Core\Feed\GroupSyndicationGate::META_VISIBILITY,
                $visibility
            ),
        ];
        // F-23 / Gate 12: record the group's privacy at the moment the
        // visibility is stamped, so a public_all post made while the group
        // was ALREADY closed or secret keeps syndicating, while one made
        // while it was open drops if the group later closes
        // (\BCC\Core\Feed\GroupSyndicationGate). An unreadable privacy is
        // recorded as open ('0'), the direction that drops rather than
        // leaks.
        //
        // F-460: read through ProbesReads (PeepSoGroupPrivacy), never
        // get_post_meta(): a read that cannot be trusted answers null, and
        // callers fail closed. It takes the STRICTEST privacy row, and null
        // is stamped '0', as before.
        // ⚠ The stamp is written once and never revisited. So an unknown
        // read stamps a post made in a group that was ALREADY non-open as
        // '0', and it will not syndicate later: it drops, it never leaks.
        $privacy = \BCC\Core\Repositories\PeepSoGroupPrivacy::privacyForGroup($groupId);
        $written[\BCC\Core\Feed\GroupSyndicationGate::META_PRIVACY_AT_POST] = \BCC\Core\Repositories\PostMetaRepository::replaceWithOneRow(
            $postId,
            \BCC\Core\Feed\GroupSyndicationGate::META_PRIVACY_AT_POST,
            (string) ($privacy ?? \BCC\Core\Repositories\PeepSoGroupPrivacy::OPEN)
        );

        $failed = array_keys(array_filter($written, static fn(bool $ok): bool => !$ok));
        if ($failed !== []) {
            // All or nothing: no marker, no notification (see the docblock).
            $markerRemoved = delete_post_meta($postId, 'peepso_group_id');
            \BCC\Core\Log\Logger::error('[PeepSoStatusWriter] attachToGroup could not write a group key; post not attached', [
                'post_id'        => $postId,
                'group_id'       => $groupId,
                'keys'           => $failed,
                'marker_removed' => $markerRemoved,
            ]);

            return false;
        }

        do_action('peepso_groups_new_post', $groupId, $postId);

        return true;
    }

    /**
     * Attach a post a writer has just created to its group, or destroy it.
     *
     * F-615 (private tracker): a writer answers `ok` only for a post that is
     * in its group. When {@see attachToGroup()} could not attach it, the post
     * is destroyed through the one destroy path,
     * {@see PeepSoAddPostGuard::destroyPost()} (PeepSo's own delete, then
     * OrphanedPostRepair's bounded retry), and the writer answers
     * `persist_failed`, as for any other write that did not complete.
     *
     * @internal for the status, photo and GIF writers
     *
     * @return bool true when attached; false when the post was destroyed
     */
    public static function attachOrDestroy(int $postId, int $groupId, string $visibility): bool
    {
        if (self::attachToGroup($postId, $groupId, $visibility) === false) {
            \BCC\Core\Log\Logger::error('[PeepSoStatusWriter] post could not be attached to its group; destroying it', [
                'post_id'  => $postId,
                'group_id' => $groupId,
            ]);
            PeepSoAddPostGuard::destroyPost($postId);

            return false;
        }

        return true;
    }

    /**
     * Create a §D6 blog post on $authorId's own wall.
     *
     * Differs from createSelfStatus in that it bypasses
     * `PeepSoActivity::add_post` (which always emits a status-kinded
     * peepso_activities row). Blog posts need module_id='blog' on the
     * activities row, so that side-effect would have to be reversed
     * after the fact — cleaner to write the wp_post directly here and
     * leave the activity-row insert to ActivityStreamWriter (which
     * subscribes to bcc_blog_post_created and routes through
     * PeepSoActivityWriter, the canonical write path for BCC-defined
     * activity kinds — same pattern reviews and pull batches use).
     *
     * Storage:
     *   - post_type    = peepso-activity-status (reused, no CPT registration)
     *   - post_status  = $status (validated 'draft'|'publish')
     *   - post_title   = sanitize_text_field($title) or '' when $title is null
     *   - post_excerpt = §D6 excerpt (300–500 chars; Floor renders this)
     *   - post_content = §D6 full_text (no cap; blog tab renders this)
     *   - post_author  = $authorId
     *
     * PR-A (§D6 crypto-blog composer) widened the signature to accept
     * an optional title + status. Legacy 2-string callers continue to
     * work unchanged. The status param is the gate that lets the
     * caller persist a draft — drafts must NOT fire
     * `bcc_blog_post_created`; the BlogStatusTransitionHandler does
     * that on draft→publish.
     *
     * Pass title, excerpt and text UNSLASHED, as the author wrote them:
     * they are stored exactly so (after the cleaning), backslashes included.
     *
     * Returns the wp_post ID on success or 0 on failure. Caller
     * (PostsService) writes any sidecar metadata + fires the §A3 event.
     *
     * @throws \InvalidArgumentException When $status is not 'draft' or 'publish'.
     */
    public static function createSelfBlogPost(
        int $authorId,
        string $excerpt,
        string $fullText,
        ?string $title = null,
        string $status = 'publish'
    ): int {
        if ($authorId <= 0) {
            return 0;
        }
        if ($status !== 'draft' && $status !== 'publish') {
            throw new \InvalidArgumentException(
                "PeepSoStatusWriter::createSelfBlogPost: status must be 'draft' or 'publish', got " . $status
            );
        }

        $excerpt  = trim($excerpt);
        $fullText = trim($fullText);
        if ($excerpt === '' || $fullText === '') {
            return 0;
        }

        // Title sanitization: caller passes `null` for the legacy
        // shape (no title) and a string otherwise. Sanitization runs
        // inside the writer so external callers can't bypass it.
        $titleField = '';
        if (is_string($title) && trim($title) !== '') {
            $titleField = sanitize_text_field($title);
        }

        // post_type = PeepSo's canonical CPT slug `peepso-post` (11
        // chars). WP's wp_posts.post_type column is varchar(20); the
        // string `peepso-activity-status` (22 chars) that earlier code
        // tried fails the strict length validation WP 6.7+ added.
        // Blog vs status discrimination is handled downstream by the
        // `_bcc_activity_module='blog'` post_meta marker, NOT by the
        // post_type field — see BlogStatusTransitionHandler.
        // ⚠⚠ F-361 — PIN-ONLY, because this is a bare wp_insert_post() and
        // PeepSo listeners sit on that CORE hook and read request input, so
        // the request is pinned for the duration of the write.
        // Nothing is detached — `wp_insert_post` is WordPress's own hook and
        // emptying it would break far more than it protected — so the pin is
        // the whole control here. {@see PeepSoAddPostGuard::pinOnly()}.
        //
        // wp_slash(): wp_insert_post() unslashes what it is given, and the
        // caller passes the text as the author wrote it. Without it a code
        // sample loses its backslashes. Slashed last, after the cleaning.
        $postId = PeepSoAddPostGuard::pinOnly(
            [], // a blog post drives nothing through the request
            static fn () => wp_insert_post(wp_slash([
                'post_type'    => 'peepso-post',
                'post_status'  => $status,
                'post_author'  => $authorId,
                'post_title'   => $titleField,
                // wp_kses_post on save protects against script injection in
                // the body. Markdown stays as-is; the frontend renders it.
                'post_excerpt' => wp_kses_post($excerpt),
                'post_content' => wp_kses_post($fullText),
            ]), true)
        );

        if (is_wp_error($postId) || (int) $postId <= 0) {
            return 0;
        }

        return (int) $postId;
    }

    /**
     * Resolve the act_id PeepSo just inserted by reading peepso_activities
     * back. add_post returns the wp_post ID, not the act_id, so we look
     * up the row by (act_external_id, act_module_id = PeepSoActivity::MODULE_ID).
     * LIMIT 1 — the (external_id, module_id) pair is effectively unique
     * for status posts.
     *
     * Why not match `'status'`: peepso_activities.act_module_id is a
     * numeric column. PeepSo writes the integer module id (1 for the
     * activity module), not the string 'status'. Filtering by string
     * always returns 0 rows. Matching by the canonical PeepSoActivity::MODULE_ID
     * constant is the correct lookup. (BCC-owned modules like
     * 'review'/'watch_batch' DO write strings — those are write paths
     * BCC owns, not PeepSo's native status path.)
     */
    private static function resolveActIdForPost(int $postId): int
    {
        global $wpdb;
        $table = $wpdb->prefix . 'peepso_activities';

        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT act_id FROM {$table}
              WHERE act_external_id = %d
                AND act_module_id   = %d
              LIMIT 1",
            $postId,
            \PeepSoActivity::MODULE_ID
        ));
    }
}
