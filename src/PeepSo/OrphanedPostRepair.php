<?php

declare(strict_types=1);

namespace BCC\Core\PeepSo;

if (!defined('ABSPATH')) {
    exit;
}

use BCC\Core\Cron\AsyncDispatcher;
use BCC\Core\Log\Logger;
use BCC\Core\Observability\DegradationMetrics;
use BCC\Core\Repositories\PeepSoActivityRepository;
use BCC\Core\Repositories\PostMetaRepository;

/**
 * F-542 — the post {@see PeepSoAddPostGuard::failClosedIfHijacked()} tried to
 * destroy may still be there, and nothing used to notice.
 *
 * ── WHAT GOES WRONG WITHOUT THIS ────────────────────────────────────
 *
 * `failClosedIfHijacked()` destroys a post it cannot vouch for, through
 * `PeepSoActivity::delete_post()`, and DISCARDS the result. It is reached in
 * the branch where a read has already failed, so the destroy can fail for the
 * same reason. The writer then returns `ok => false` and never reaches
 * `attachToGroup()`, so a surviving post carries NO group stamp at all and
 * reads as an ordinary post on the member's own wall.
 *
 * ── BEST-EFFORT REPAIR, AND WHERE THE GUARANTEE ACTUALLY IS ─────────
 *
 * ⚠⚠ The trash below is a BEST-EFFORT REPAIR, not a guarantee, and saying so
 * matters because the obvious reading is wrong. It takes no read of OURS — it
 * does not ask whether the post survived, it just writes — but
 * `wp_update_post()` performs its own `get_post()` (wp-includes/post.php),
 * and a FAILED `get_post()` is indistinguishable from "the post is gone": it
 * returns 0 before touching a row. In the very scenario that brings us here,
 * that read can fail too, and then this repair silently does nothing.
 *
 * ⇒ So {@see retry()} IS THE GUARANTEE. The bounded retry re-checks and
 * re-trashes until the post is gone or confirmed trashed, and records a
 * distinct metric if it gives up. Treating the cron as belt-and-braces would
 * mean having no guarantee at all.
 *
 * ── TWO DELIBERATE CHOICES ──────────────────────────────────────────
 *
 * ⭐ `wp_update_post(['post_status' => 'trash'])`, NOT `wp_trash_post()`.
 * PeepSo registers a `wp_trash_post` listener that reads post-meta and, when
 * it is set, writes to a DIFFERENT post (peepso/peepso.php:2863). That action
 * does not fire for a status write, so the cascade cannot be reached. Calling
 * `wp_trash_post()` would hand a third-party cascading write a post-meta read
 * in exactly the scenario where meta reads are failing.
 *
 * ⭐ The trash is PINNED. `save_post` still fires, and PeepSo's
 * `peepso/classes/blogposts.php:26` listener has NO post-type guard — it runs
 * on this write and can itself call `wp_update_post()` on a linked post. The
 * request is neutralised so nothing it reads can have come from the caller.
 *
 * Every other listener on `save_post` / `transition_post_status` was read and
 * returns early for this post type; the inventory is with the security review.
 *
 * ── TWO TARGETS: TRASH, AND DRAFT (F-615 follow-up, private tracker) ─
 *
 * {@see afterDestroy()} contains a post BCC tried to destroy: target TRASH,
 * exactly as before.
 *
 * {@see afterFailedRevert()} contains a group post that was published, could
 * not be attached to its group, and could not be put back to draft either
 * (bcc-trust's blog publish path). It is published with no group marker, so
 * it reads as an ordinary post outside its group. Target DRAFT, so the
 * author's work is kept (owner decision, 2026-12-02).
 *
 * ⚠⚠ What "settled" means differs, and the difference is the hazard. A
 * queued retry fires minutes later. A post can legitimately be PUBLISHED
 * again in that window: the author is told to try again, and the next
 * publish can attach it properly. A retry that wrote draft over every
 * `publish` would then unpublish a good group post. So for the draft target
 * a post that is `publish` AND carries a group marker, read through the
 * trusted read, is settled: it is in its group now. A marker that cannot be
 * read is NOT settled, so the cost of a read outage is a draft, never a post
 * outside its group.
 *
 * ⛔ A post in the trash is settled for BOTH targets. Writing draft over it
 * would bring back a post someone deleted.
 *
 * ⛔ The target is never a free-form status. The two public entry points
 * fix it, and {@see retry()} folds anything it does not recognise to TRASH,
 * the most restrictive. A public "set this post's status" would be a
 * publishing primitive.
 *
 * @package BCC\Core\PeepSo
 */
final class OrphanedPostRepair
{
    /**
     * The retry hook. Args are a zero-indexed list: [$postId, $attempt] for
     * the trash target, [$postId, $attempt, 'draft'] for the draft target.
     */
    public const RETRY_HOOK = 'bcc_core_orphaned_post_repair';

    /** Contain by trashing. The default, and the meaning of a 2-arg job. */
    public const TARGET_TRASH = 'trash';

    /** Contain by putting back to draft. Only through {@see afterFailedRevert()}. */
    public const TARGET_DRAFT = 'draft';

    /** PeepSo's group marker, which bcc-core's attachToGroup() writes. */
    private const GROUP_KEY = 'peepso_group_id';

    /** Action Scheduler group label. */
    private const GROUP = 'bcc-core';

    /**
     * ⛔ BOUNDED. A repair that retried forever would turn a database fault
     * into an unbounded queue, and the thing it is chasing is already a
     * best-effort repair. After this many attempts it records
     * `orphan_repair_abandoned` and stops, so the give-up is visible rather
     * than silent.
     */
    private const MAX_ATTEMPTS = 5;

    /** Seconds between attempts. Long enough for a transient fault to clear. */
    private const RETRY_DELAY = 300;

    /**
     * ⚠⚠ THE EVENT NAMES ARE INLINE LITERALS AT THE CALL SITES, not
     * constants, and that is required rather than careless.
     *
     * `DegradationEventRegistrationTest` scans every
     * `DegradationMetrics::record(` call in `src/` with a regex that only
     * reads a ONE-LINE LITERAL subsystem and event, and fails on any call it
     * cannot parse. That scan is what ties each call site to the canonical
     * subsystem map in `bcc-core.php`, so a constant here would buy tidiness
     * at the cost of the check that keeps the map honest.
     *
     * The two events, for reference — both live in the `peepso_absence`
     * subsystem:
     *   orphan_repair_unconfirmed  the destroy could not be confirmed, so a
     *                              best-effort trash ran and a retry queued
     *   orphan_repair_abandoned    the bounded retry gave up with the post
     *                              still unconfirmed
     */

    /**
     * Called immediately after the destroy, by
     * {@see PeepSoAddPostGuard::destroyPost()}: for a hijacked post, and for
     * a writer's post that could not be attached to its group (F-615,
     * private tracker).
     *
     * ⚠ Deliberately returns void and throws nothing: it runs inside a path
     * that is already refusing a write, and a failure to REPAIR must never
     * change that refusal into something else.
     */
    public static function afterDestroy(int $postId): void
    {
        self::contain($postId, self::TARGET_TRASH);
    }

    /**
     * Called by bcc-trust when a published group post could not be attached
     * to its group AND could not be put back to draft. Puts it back to draft,
     * with the same probe and bounded retry as {@see afterDestroy()}.
     *
     * Unlike the destroy, the first write is preceded by a read: a draft
     * write must never land on a post in the trash, nor on one published
     * properly in the meantime (see the class docblock). In the outage that
     * brings us here that read usually cannot be trusted, and an unknown
     * answer writes, so the read costs no containment.
     *
     * ⚠ Returns void and throws nothing, for the same reason as
     * {@see afterDestroy()}: the caller is already answering a failure.
     */
    public static function afterFailedRevert(int $postId): void
    {
        self::contain($postId, self::TARGET_DRAFT);
    }

    /**
     * The shared body of both entry points.
     *
     * @param self::TARGET_* $target
     */
    private static function contain(int $postId, string $target): void
    {
        if ($postId <= 0) {
            return;
        }

        // The destroy writes unconditionally: it has already decided. The
        // draft target reads first, so it can never revive a trashed post.
        if ($target === self::TARGET_DRAFT
            && self::isSettled($postId, self::tryProbe($postId, $target), $target)
        ) {
            return;
        }

        // ⛔ EVERY STEP IS INDIVIDUALLY CONTAINED, and the order below is the
        // point: a step that throws must not stop the ones after it. A failed
        // WRITE still gets probed and still gets queued — losing the retry
        // because the write blew up would turn a recoverable orphan into a
        // permanent one, which is the exact failure this class exists to
        // close.
        self::tryWrite($postId, $target);

        // The probed read decides only whether to REPORT and queue — never
        // whether to act. Acting already happened, unconditionally, above.
        $status = self::tryProbe($postId, $target);

        if (self::isSettled($postId, $status, $target)) {
            return;
        }

        // Either the post is still live, or the read could not be trusted.
        // ⛔ UNKNOWN queues too: the one thing worse than a needless retry is
        // an orphan nobody is looking for.
        self::reportUnconfirmed($postId, 1, true, $target);

        self::trySchedule($postId, 1, $target);
    }

    /**
     * The retry. Re-checks, re-writes the target status, and reschedules until
     * the post is settled ({@see isSettled()}) — or until {@see MAX_ATTEMPTS}
     * is reached, which records `orphan_repair_abandoned`.
     *
     * ⚠ Bound to a hook, so the signature is positional: Action Scheduler and
     * `wp_schedule_single_event` both bind `$args` BY INDEX. `$target` is
     * third and defaults to TRASH, so a job queued before the draft target
     * existed (two args) runs exactly as it always did.
     *
     * ⛔ Contained step by step for the same reason as {@see afterDestroy()},
     * and it matters more here: this runs under a scheduler, and a throw
     * escaping into Action Scheduler marks the action failed, which can stop
     * the chain that is the actual guarantee.
     */
    public static function retry(int $postId = 0, int $attempt = 1, string $target = self::TARGET_TRASH): void
    {
        if ($postId <= 0) {
            return;
        }

        // A queued arg is data, not a decision: anything but the draft
        // target is the trash target, the most restrictive.
        $target = $target === self::TARGET_DRAFT ? self::TARGET_DRAFT : self::TARGET_TRASH;

        // ⭐ Read FIRST. For the draft target this is what stops a retry from
        // unpublishing a post that has been published properly since.
        if (self::isSettled($postId, self::tryProbe($postId, $target), $target)) {
            return;
        }

        // Still live, or still unreadable. Try again before deciding.
        self::tryWrite($postId, $target);

        if (self::isSettled($postId, self::tryProbe($postId, $target), $target)) {
            return;
        }

        if ($attempt >= self::MAX_ATTEMPTS) {
            self::reportAbandoned($postId, $attempt, $target);

            return;
        }

        // ⚠ The LOG line is written on every unconfirmed attempt, but the
        // METRIC is deliberately NOT re-recorded here — `afterDestroy()`
        // already counted this orphan once, and counting it again per attempt
        // would multiply a single orphan into up to MAX_ATTEMPTS activations
        // on /system/health. The log is what carries the per-attempt detail,
        // and it is the thing ops reads post_ids out of.
        self::reportUnconfirmed($postId, $attempt, false, $target);

        self::trySchedule($postId, $attempt + 1, $target);
    }

    /**
     * Is the post no longer readable as a post outside its group? NULL is
     * NOT settled — an unreadable answer is the whole reason this class
     * exists.
     *
     *   both targets   gone, or in the trash (never revived)
     *   draft target   also a draft, or published WITH a group marker the
     *                  trusted read can vouch for (attached since)
     */
    private static function isSettled(int $postId, ?string $status, string $target): bool
    {
        if ($status === PeepSoActivityRepository::POST_GONE || $status === 'trash') {
            return true;
        }
        if ($target !== self::TARGET_DRAFT) {
            return false;
        }
        if ($status === self::TARGET_DRAFT) {
            return true;
        }

        return $status === 'publish' && self::tryGroupMarked($postId);
    }

    /**
     * Does the post carry a group marker, by the trusted read?
     *
     * ⛔ Only a positive whole-number group id counts. A value the read
     * cannot vouch for, a read that throws, and a value that is not a group
     * id are all "no", and "no" keeps the retry containing the post: this
     * answer can only ever make the repair stand DOWN, so it must be sure.
     */
    private static function tryGroupMarked(int $postId): bool
    {
        try {
            $read = PostMetaRepository::valuesOrUnknown([$postId], [self::GROUP_KEY]);
        } catch (\Throwable $e) {
            self::tryLog('[bcc-core] orphaned post repair: the group marker read threw', [
                'post_id' => $postId,
                'target'  => self::TARGET_DRAFT,
                'error'   => $e->getMessage(),
            ]);

            return false;
        }

        if ($read === null) {
            return false;
        }

        foreach ($read[$postId][self::GROUP_KEY] ?? [] as $value) {
            if (ctype_digit($value) && (int) $value > 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * ⚠ A THROWN probe is UNKNOWN, not "gone". Treating a thrown read as
     * settled would be the original fail-open wearing a different hat.
     */
    private static function tryProbe(int $postId, string $target): ?string
    {
        try {
            return PeepSoActivityRepository::postStatusOrUnknown($postId);
        } catch (\Throwable $e) {
            self::tryLog('[bcc-core] orphaned post repair: the status read threw', [
                'post_id' => $postId,
                'target'  => $target,
                'error'   => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * The write, contained. Its result is not read; see the class docblock.
     *
     * @param self::TARGET_* $target
     */
    private static function tryWrite(int $postId, string $target): void
    {
        try {
            self::attemptWrite($postId, $target);
        } catch (\Throwable $e) {
            // A listener woken by the write threw, or the write itself did.
            // Nothing to decide here: the probe below answers, and an
            // unconfirmed answer queues.
            self::tryLog('[bcc-core] orphaned post repair: the ' . $target . ' write threw', [
                'post_id' => $postId,
                'target'  => $target,
                'error'   => $e->getMessage(),
            ]);
        }
    }

    /**
     * ⚠⚠ THE FILE LOG IS WRITTEN FIRST, AND THAT ORDER IS LOAD-BEARING.
     * `DegradationMetrics` and the scheduler both reach for the database, so
     * in the outage this class is most likely to be running in, they are the
     * two things most likely to be lost. `AsyncDispatcher::scheduleSingle()`
     * is `void`, so a schedule that never landed is INVISIBLE — the log line
     * is the only durable record that this post needs looking at.
     *
     * ⇒ Ops runbook: re-check every `post_id` in these lines whose post is
     * not actually settled for its `target` (gone or trashed; for `draft`,
     * also a draft, or published in its group). See docs/GOLDEN_PATHS.md
     * §12.3.
     */
    private static function reportUnconfirmed(int $postId, int $attempt, bool $record, string $target): void
    {
        self::tryLog('[bcc-core] orphaned post repair could not be confirmed', [
            'post_id' => $postId,
            'attempt' => $attempt,
            'target'  => $target,
        ]);

        if ($record) {
            self::recordUnconfirmed();
        }
    }

    /** The give-up, which must be visible rather than silent. */
    private static function reportAbandoned(int $postId, int $attempt, string $target): void
    {
        self::tryLog('[bcc-core] orphaned post repair gave up with the post unconfirmed', [
            'post_id'  => $postId,
            'attempts' => $attempt,
            'target'   => $target,
        ]);

        self::recordAbandoned();
    }

    /**
     * @param array<string, mixed> $context
     */
    private static function tryLog(string $message, array $context): void
    {
        try {
            Logger::error($message, $context);
        } catch (\Throwable $e) {
            // A log that cannot be written is not a reason to drop the repair.
            unset($e);
        }
    }

    /**
     * ⚠⚠ TWO NEAR-IDENTICAL HELPERS, NOT ONE TAKING THE EVENT AS A
     * PARAMETER, and the duplication is REQUIRED rather than sloppy.
     *
     * `DegradationEventRegistrationTest` reads every `record()` call in `src/`
     * with a regex that only accepts one-line LITERAL arguments, because that
     * scan is what ties each call site to the canonical subsystem map in
     * `bcc-core.php`. `record('peepso_absence', $event)` is unreadable to it
     * and fails the suite — centralising these would hide both events from
     * the only check that keeps the map honest.
     *
     * ⚠ This file has now failed that test twice while being written: once
     * for using constants, once for using a parameter. If a third form
     * suggests itself, it is probably also unreadable — keep the literals.
     */
    private static function recordUnconfirmed(): void
    {
        try {
            DegradationMetrics::record('peepso_absence', 'orphan_repair_unconfirmed');
        } catch (\Throwable $e) {
            unset($e);
        }
    }

    /** @see recordUnconfirmed() for why this is not one helper with a parameter. */
    private static function recordAbandoned(): void
    {
        try {
            DegradationMetrics::record('peepso_absence', 'orphan_repair_abandoned');
        } catch (\Throwable $e) {
            unset($e);
        }
    }

    private static function trySchedule(int $postId, int $nextAttempt, string $target): void
    {
        // ⚠ A trash job keeps the 2-arg shape it always had. Only a draft job
        // carries a third arg. If core were rolled back to a release that
        // binds two args, a draft job would run as TRASH, which is stricter
        // containment, never looser.
        $args = $target === self::TARGET_DRAFT
            ? [$postId, $nextAttempt, self::TARGET_DRAFT]
            : [$postId, $nextAttempt];

        try {
            AsyncDispatcher::scheduleSingle(
                time() + self::RETRY_DELAY,
                self::RETRY_HOOK,
                $args,
                self::GROUP
            );
        } catch (\Throwable $e) {
            // ⚠ Already logged above, which is the point of logging first.
            self::tryLog('[bcc-core] orphaned post repair: the retry could not be queued', [
                'post_id' => $postId,
                'attempt' => $nextAttempt,
                'target'  => $target,
                'error'   => $e->getMessage(),
            ]);
        }
    }

    /**
     * The write itself: pinned, and `wp_update_post` rather than
     * `wp_trash_post()` for the reasons in the class docblock.
     *
     * ⚠ The return value is NOT read. `wp_update_post` answers 0 both for "no
     * such post" and for "its own get_post() could not be trusted", so the
     * value cannot tell success from an unreadable table. The probed read in
     * the callers is what decides anything.
     *
     * ⛔ Only the two targets reach here: the entry points pass a constant,
     * and {@see retry()} folds a queued arg to one before anything else.
     *
     * @param self::TARGET_* $target
     */
    private static function attemptWrite(int $postId, string $target): void
    {
        PeepSoAddPostGuard::pinOnly(
            [], // a repair drives nothing through the request
            static fn (): bool => (bool) wp_update_post([
                'ID'          => $postId,
                'post_status' => $target,
            ])
        );
    }
}
