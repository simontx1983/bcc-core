<?php
/**
 * PeepSoGroupWriter — thin wrapper around PeepSo's official group
 * membership write API per the §C2 / §E3 single-graph rule.
 *
 * BCC must NOT INSERT directly into peepso_group_members — PeepSo
 * owns the write path (status enum, post-meta member-count cache via
 * PeepSoGroupUsers::update_members_count(), integration filters).
 * This wrapper delegates to PeepSoGroupUser's documented methods and
 * fires the same `do_action` hooks PeepSo's AJAX layer fires, so any
 * downstream subscriber (activity stream writer, notification
 * dispatcher) works identically whether the membership change came
 * from the PeepSo UI or from BCC's REST endpoint.
 *
 * Privacy semantics: `PeepSoGroupUser::member_join` writes
 * `gm_user_status = 'member'` unconditionally — it does NOT branch on
 * `is_closed` / `is_secret`. The `pending_admin` state is produced
 * only by PeepSo's frontend AJAX layer (`PeepSoGroupUserAjax::join_request`,
 * which calls `member_modify('pending_admin')` after `member_join`).
 * This wrapper is the trusted-backend door — it bypasses PeepSo's UI
 * gating, which is exactly what BCC's own server-side gates (Locals
 * geofence, NFT-holder gate) need.
 *
 * Counter consistency: PeepSo's group-header template renders the
 * `peepso_group_members_count` post meta, which is recomputed by
 * `PeepSoGroupUsers::update_members_count()`. Member_join itself does
 * not touch that meta — only the AJAX caller does. We mirror the AJAX
 * order (member_join → update_members_count → do_action) so PeepSo's
 * frontend stays in sync with backend writes.
 *
 * @package BCC\Core\PeepSo
 * @since V1 (2026-04, Locals join/leave)
 */

namespace BCC\Core\PeepSo;

if (!defined('ABSPATH')) {
    exit;
}

final class PeepSoGroupWriter
{
    /**
     * Join $userId to $groupId.
     *
     * Behavior:
     *   - No existing row → INSERT with gm_user_status='member'
     *   - Existing 'member%' row → idempotent success (no-op): nothing is
     *     written, so an owner / manager / moderator keeps the role and a
     *     member_readonly row stays muted; no counter refresh, no join hook
     *   - Existing 'banned' row → REFUSED (returns false); a group-level
     *     ban must stick until an admin lifts it
     *   - Existing pending/block_invites row → upgraded by PeepSo's
     *     member_join to 'member'; we surface as success
     *   - Membership read failed → REFUSED (returns false): a failure must
     *     not read as "no row" while a banned row may be there
     *
     * Returns:
     *   - true  on success (membership now active)
     *   - false when PeepSoGroupUser is missing (PeepSo deactivated),
     *           inputs are invalid (zero/negative IDs), the user has
     *           a banned membership row in this group, or the
     *           membership read failed
     */
    public static function join(int $userId, int $groupId): bool
    {
        return self::withMemberLock($groupId, $userId, static fn (): bool => self::joinUnlocked($userId, $groupId), false);
    }

    /** join() under the pair lock. */
    private static function joinUnlocked(int $userId, int $groupId): bool
    {
        if ($userId <= 0 || $groupId <= 0) {
            return false;
        }
        if (!class_exists('PeepSoGroupUser') || !class_exists('PeepSoGroupUsers')) {
            // Observability counter: PeepSo absence on a writer hot path
            // (holder-group join). Recorded on every call — the per-method
            // static below dedups the log line, but the metric counter is
            // intentionally per-call so operators see "the join writer
            // silently no-opped 1247 times in the last hour" rather than
            // "we logged it once."
            \BCC\Core\Observability\DegradationMetrics::record('peepso_absence', 'group_writer_join');
            static $loggedOnce = false;
            if (!$loggedOnce) {
                \BCC\Core\Log\Logger::warning('[bcc-core] PeepSo not loaded — degraded path in ' . __METHOD__);
                $loggedOnce = true;
            }
            return false;
        }

        // A group-level ban must stick: PeepSo's member_join falls through
        // to member_modify('member') on ANY existing row — including
        // gm_user_status='banned' — so without this guard every caller
        // (REST joins, auto-join reconcile, future doors) would silently
        // flip an admin's ban back to full membership. Refuse centrally
        // here rather than per-caller so the invariant can't be missed.
        // A read that did not run refuses too: it must not read as "no row".
        $status = \BCC\Core\Repositories\PeepSoGroupRepository::getMembershipStatusOrFail($userId, $groupId);
        if ($status === false) {
            \BCC\Core\Log\Logger::error('[bcc-core] group join refused — membership read failed', [
                'user_id'  => $userId,
                'group_id' => $groupId,
            ]);
            return false;
        }
        if ($status === 'banned') {
            \BCC\Core\Log\Logger::warning('[bcc-core] group join refused — banned membership row', [
                'user_id'  => $userId,
                'group_id' => $groupId,
            ]);
            return false;
        }

        // Already a member (any member% role): nothing to write. PeepSo's
        // member_join() on an existing row runs member_modify('member'), so
        // calling it here would rewrite an owner, manager or moderator to a
        // plain member (the owner losing the group's owner row) and lift a
        // member_readonly mute. No counter refresh and no join hook either:
        // nobody joined.
        if (is_string($status) && str_starts_with($status, 'member')) {
            return true;
        }

        $member = new \PeepSoGroupUser($groupId, $userId);
        $member->member_join();

        // Recompute PeepSo's `peepso_group_members_count` post meta. Without
        // this, the group-header template (group-header.php) renders a stale
        // count whenever a join goes through this wrapper rather than PeepSo's
        // AJAX endpoint. Mirrors groupuserajax.php's update_members_count()
        // call placed between member_join() and the do_action() below.
        (new \PeepSoGroupUsers($groupId))->update_members_count();

        // Mirror PeepSo's AJAX layer (peepso-groups/classes/api/groupuserajax.php)
        // — downstream subscribers expect this hook to fire on join.
        do_action('peepso_action_group_user_join', $groupId, $userId);

        return true;
    }

    /**
     * Remove $userId from $groupId.
     *
     * Behavior:
     *   - Active 'member%' row → row removed by PeepSo's member_leave
     *   - No existing row or a pending row → member_leave (deletes the
     *     pending request/invite, if any); success
     *   - 'banned' row → NO-OP success: the row is KEPT and no leave hook
     *     fires. PeepSo's member_leave() raw-DELETEs the (user, group) row
     *     whatever its status, so leaving used to erase the ban, and the
     *     next join() saw no banned row (Leave then Join undid a ban).
     *   - 'member_owner' row → refused (false)
     *   - Membership read failed → refused (false): a banned row may be
     *     there, and member_leave() would delete it
     *
     * Returns:
     *   - true  when the user is not a member afterwards (left, never was,
     *           or banned — a banned user is not a member)
     *   - false when PeepSoGroupUser is missing, inputs are invalid, the
     *           user owns the group, or the membership read failed
     */
    public static function leave(int $userId, int $groupId): bool
    {
        return self::withMemberLock($groupId, $userId, static fn (): bool => self::leaveUnlocked($userId, $groupId), false);
    }

    /** leave() under the pair lock. */
    private static function leaveUnlocked(int $userId, int $groupId): bool
    {
        if ($userId <= 0 || $groupId <= 0) {
            return false;
        }
        if (!class_exists('PeepSoGroupUser')) {
            \BCC\Core\Observability\DegradationMetrics::record('peepso_absence', 'group_writer_leave');
            static $loggedOnce = false;
            if (!$loggedOnce) {
                \BCC\Core\Log\Logger::warning('[bcc-core] PeepSo not loaded — degraded path in ' . __METHOD__);
                $loggedOnce = true;
            }
            return false;
        }

        // Refuse to remove the owner — PeepSo's member_leave is
        // unconditional on gm_user_status (does a raw DELETE on
        // (user_id, group_id)) so without this guard we could leave a
        // group ownerless, which PeepSo treats as broken state. Admins
        // who legitimately want to delete a group should do it through
        // PeepSo's group-delete flow, not by removing the owner row.
        $status = \BCC\Core\Repositories\PeepSoGroupRepository::getMembershipStatusOrFail($userId, $groupId);
        if ($status === false) {
            \BCC\Core\Log\Logger::error('[bcc-core] group leave refused — membership read failed', [
                'user_id'  => $userId,
                'group_id' => $groupId,
            ]);
            return false;
        }
        if ($status === 'member_owner') {
            return false;
        }
        // A ban must survive the banned user's own Leave: member_leave()
        // would DELETE the banned row, and join() would then let them back.
        if ($status === 'banned') {
            return true;
        }

        $member = new \PeepSoGroupUser($groupId, $userId);
        $member->member_leave();
        // PeepSo's member_leave() already calls
        // PeepSoGroupUsers::update_members_count() internally, so we
        // do NOT duplicate the call here (unlike join(), where
        // member_join() does not refresh the counter).

        // Mirror PeepSo's AJAX leave path so notifications / activity
        // subscribers see the same event whether the user left from
        // PeepSo's UI or from BCC's REST endpoint.
        do_action('peepso_action_group_user_delete', $groupId, $userId);

        return true;
    }

    // ── Join requests and invitations (F-272) ───────────────────────────
    //
    // PeepSo's own states: `pending_admin` = the user asked to join a
    // closed group and waits on an owner/manager; `pending_user` = an
    // owner/manager invited the user, who has not answered yet.
    //
    // Every transition is ONE conditional statement
    // (PeepSoGroupMembershipWriteRepository) that names the state it expects
    // in its WHERE clause, so it is decided by the row's state AT WRITE TIME:
    //   - a banned row is never touched, even by a ban that lands between our
    //     read and our write (the F-266 class of bug);
    //   - a raced transition (approve vs cancel, accept vs revoke) is a
    //     conflict, never a silent overwrite;
    //   - a pending row is created as pending in one INSERT — never "insert a
    //     full member, then demote it", which left a full member behind when
    //     the second step failed (an approval bypass).
    // A failed statement is OUTCOME_UNAVAILABLE, never "nothing to change".
    //
    // The read before each write only picks the right outcome for the common
    // case (banned → refused; wrong state → conflict) without writing; the
    // write's own WHERE clause is what enforces the rule.
    //
    // Authorization (who may approve/invite) and the eligibility gates belong
    // to the caller; these doors check row state only.
    //
    // Removing a pending row fires NO leave hook: the user never was a
    // member, and `peepso_action_group_user_delete` subscribers treat it as
    // a removal. PeepSo's notification hooks (join_request_send, …) are not
    // fired either — BCC dispatches its own notifications.

    /** The transition happened. */
    public const OUTCOME_DONE = 'done';
    /** The row is (or became) another, non-banned state. */
    public const OUTCOME_CONFLICT = 'conflict';
    /** The row is banned (or blocks invitations): never changed here. */
    public const OUTCOME_REFUSED = 'refused';
    /** PeepSo missing, invalid ids, a read or write that failed, or the pair lock was busy. */
    public const OUTCOME_UNAVAILABLE = 'unavailable';

    /** How long a membership write waits for its (user, group) pair lock. */
    private const MEMBER_LOCK_WAIT_SECONDS = 2;

    /**
     * Ask to join a closed group: no row → `pending_admin`.
     *
     * @return self::OUTCOME_*
     */
    public static function requestJoin(int $userId, int $groupId): string
    {
        return self::createPending($userId, $groupId, 'pending_admin', null, __FUNCTION__);
    }

    /**
     * Withdraw one's own request: `pending_admin` → no row.
     *
     * @return self::OUTCOME_*
     */
    public static function cancelJoinRequest(int $userId, int $groupId): string
    {
        return self::removePending($userId, $groupId, 'pending_admin', __FUNCTION__);
    }

    /**
     * An owner/manager approves a request: `pending_admin` → `member`.
     *
     * @return self::OUTCOME_*
     */
    public static function approveJoinRequest(int $userId, int $groupId, int $actorId): string
    {
        return self::promotePending($userId, $groupId, 'pending_admin', $actorId, __FUNCTION__);
    }

    /**
     * An owner/manager denies a request: `pending_admin` → no row.
     *
     * @return self::OUTCOME_*
     */
    public static function denyJoinRequest(int $userId, int $groupId): string
    {
        return self::removePending($userId, $groupId, 'pending_admin', __FUNCTION__);
    }

    /**
     * Invite a user: no row → `pending_user`, recording the inviter.
     * A user who already asked to join is a conflict: approve the request.
     *
     * @return self::OUTCOME_*
     */
    public static function invite(int $userId, int $groupId, int $inviterId): string
    {
        if ($inviterId <= 0) {
            return self::OUTCOME_UNAVAILABLE;
        }
        return self::createPending($userId, $groupId, 'pending_user', $inviterId, __FUNCTION__);
    }

    /**
     * Withdraw an invitation: `pending_user` → no row.
     *
     * @return self::OUTCOME_*
     */
    public static function revokeInvite(int $userId, int $groupId): string
    {
        return self::removePending($userId, $groupId, 'pending_user', __FUNCTION__);
    }

    /**
     * The invitee accepts: `pending_user` → `member`.
     *
     * @return self::OUTCOME_*
     */
    public static function acceptInvite(int $userId, int $groupId): string
    {
        return self::promotePending($userId, $groupId, 'pending_user', null, __FUNCTION__);
    }

    /**
     * The invitee declines: `pending_user` → no row.
     *
     * @return self::OUTCOME_*
     */
    public static function declineInvite(int $userId, int $groupId): string
    {
        return self::removePending($userId, $groupId, 'pending_user', __FUNCTION__);
    }

    /**
     * Shared guard: valid ids, PeepSo loaded, a membership read that ran,
     * and no ban. Returns [stop, status]: stop is the OUTCOME_* the caller
     * must return as is, or null — then status is the row's (null = no row).
     *
     * @return array{0: self::OUTCOME_*|null, 1: string|null}
     */
    private static function pendingPrecheck(int $userId, int $groupId, string $op): array
    {
        if ($userId <= 0 || $groupId <= 0) {
            return [self::OUTCOME_UNAVAILABLE, null];
        }
        if (!class_exists('PeepSoGroupUsers')) {
            // One registered event for all eight F-272 doors, so the
            // /system/health row shows it (an unregistered event name is
            // counted but never displayed).
            \BCC\Core\Observability\DegradationMetrics::record('peepso_absence', 'group_writer_pending');
            // The door's name goes in the log for triage; once per door
            // per request, like the other writers' degraded-path line.
            static $loggedOps = [];
            if (!isset($loggedOps[$op])) {
                \BCC\Core\Log\Logger::warning('[bcc-core] PeepSo not loaded — degraded path in group ' . $op);
                $loggedOps[$op] = true;
            }
            return [self::OUTCOME_UNAVAILABLE, null];
        }

        $status = \BCC\Core\Repositories\PeepSoGroupRepository::getMembershipStatusOrFail($userId, $groupId);
        if ($status === false) {
            \BCC\Core\Log\Logger::error('[bcc-core] group ' . $op . ' refused — membership read failed', [
                'user_id'  => $userId,
                'group_id' => $groupId,
            ]);
            return [self::OUTCOME_UNAVAILABLE, null];
        }
        if ($status === 'banned') {
            return [self::OUTCOME_REFUSED, null];
        }
        return [null, $status];
    }

    /** @return self::OUTCOME_* */
    private static function createPending(int $userId, int $groupId, string $status, ?int $inviterId, string $op): string
    {
        return self::withMemberLock($groupId, $userId, static fn (): string => self::createPendingUnlocked($userId, $groupId, $status, $inviterId, $op), self::OUTCOME_UNAVAILABLE);
    }

    /** @return self::OUTCOME_* */
    private static function createPendingUnlocked(int $userId, int $groupId, string $status, ?int $inviterId, string $op): string
    {
        [$stop, $current] = self::pendingPrecheck($userId, $groupId, $op);
        if ($stop !== null) {
            return $stop;
        }
        if ($current === 'block_invites' && $status === 'pending_user') {
            return self::OUTCOME_REFUSED;
        }
        if ($current !== null) {
            return self::OUTCOME_CONFLICT;
        }

        $affected = \BCC\Core\Repositories\PeepSoGroupMembershipWriteRepository::insertPendingIfAbsent($userId, $groupId, $status, $inviterId);
        if ($affected === false) {
            self::logWriteFailure($op, $userId, $groupId);
            return self::OUTCOME_UNAVAILABLE;
        }
        // 0 = a row appeared between the read and the insert (possibly a ban).
        return $affected === 1 ? self::OUTCOME_DONE : self::OUTCOME_CONFLICT;
    }

    /** @return self::OUTCOME_* */
    private static function removePending(int $userId, int $groupId, string $expected, string $op): string
    {
        return self::withMemberLock($groupId, $userId, static fn (): string => self::removePendingUnlocked($userId, $groupId, $expected, $op), self::OUTCOME_UNAVAILABLE);
    }

    /** @return self::OUTCOME_* */
    private static function removePendingUnlocked(int $userId, int $groupId, string $expected, string $op): string
    {
        [$stop, $current] = self::pendingPrecheck($userId, $groupId, $op);
        if ($stop !== null) {
            return $stop;
        }
        if ($current !== $expected) {
            return self::OUTCOME_CONFLICT;
        }

        $affected = \BCC\Core\Repositories\PeepSoGroupMembershipWriteRepository::deletePending($userId, $groupId, $expected);
        if ($affected === false) {
            self::logWriteFailure($op, $userId, $groupId);
            return self::OUTCOME_UNAVAILABLE;
        }
        // A pending row is not counted as a member: no count refresh needed.
        return $affected === 1 ? self::OUTCOME_DONE : self::OUTCOME_CONFLICT;
    }

    /** @return self::OUTCOME_* */
    private static function promotePending(int $userId, int $groupId, string $expected, ?int $actorId, string $op): string
    {
        return self::withMemberLock($groupId, $userId, static fn (): string => self::promotePendingUnlocked($userId, $groupId, $expected, $actorId, $op), self::OUTCOME_UNAVAILABLE);
    }

    /** @return self::OUTCOME_* */
    private static function promotePendingUnlocked(int $userId, int $groupId, string $expected, ?int $actorId, string $op): string
    {
        [$stop, $current] = self::pendingPrecheck($userId, $groupId, $op);
        if ($stop !== null) {
            return $stop;
        }
        if ($current !== $expected) {
            return self::OUTCOME_CONFLICT;
        }

        $affected = \BCC\Core\Repositories\PeepSoGroupMembershipWriteRepository::promotePending($userId, $groupId, $expected, $actorId);
        if ($affected === false) {
            self::logWriteFailure($op, $userId, $groupId);
            return self::OUTCOME_UNAVAILABLE;
        }
        if ($affected !== 1) {
            return self::OUTCOME_CONFLICT;
        }

        // Only after the row really became a member: refresh PeepSo's
        // member-count meta (as the AJAX layer does) and fire the join hook.
        if (class_exists('PeepSoGroupUsers')) {
            (new \PeepSoGroupUsers($groupId))->update_members_count();
        }
        do_action('peepso_action_group_user_join', $groupId, $userId);
        return self::OUTCOME_DONE;
    }

    /**
     * Serialize every membership write for one (user, group) pair: join(),
     * leave(), all eight F-272 doors, the staff doors (setMemberRole, ban,
     * liftBan) and both ownership doors run their read AND write under this
     * one key. peepso_group_members has no unique (user, group) index, so
     * without it a sweep auto-join racing a join request could leave TWO
     * rows for the pair (and getMembershipStatusOrFail reads one, LIMIT 1).
     * Callers that take their own outer lock must use a DIFFERENT key. A door
     * that needs more than one lock: {@see withOwnerLock()} has the order.
     *
     * ⚠ Residual: PeepSo's own UI/AJAX doors write without this lock. BCC's
     * headless frontend does not use them.
     *
     * Not acquired (held elsewhere past the wait, or a lock error) → the
     * caller's $onBusy value: fail closed, nothing written.
     *
     * @template T
     * @param callable(): T $write
     * @param T $onBusy
     * @return T
     */
    private static function withMemberLock(int $groupId, int $userId, callable $write, mixed $onBusy): mixed
    {
        $key = self::memberLockKey($groupId, $userId);
        if (!\BCC\Core\DB\AdvisoryLock::acquire($key, self::MEMBER_LOCK_WAIT_SECONDS)) {
            \BCC\Core\Log\Logger::warning('[bcc-core] group membership write skipped — pair lock not acquired', [
                'user_id'  => $userId,
                'group_id' => $groupId,
            ]);
            return $onBusy;
        }
        try {
            return $write();
        } finally {
            \BCC\Core\DB\AdvisoryLock::release($key);
        }
    }

    /** The pair lock's key (≤ 64 chars for MySQL GET_LOCK). */
    public static function memberLockKey(int $groupId, int $userId): string
    {
        return 'bcc_group_member_' . $groupId . '_' . $userId;
    }

    private static function logWriteFailure(string $op, int $userId, int $groupId, string $what = 'membership write did not run'): void
    {
        \BCC\Core\Log\Logger::error('[bcc-core] group ' . $op . ' failed — ' . $what, [
            'user_id'  => $userId,
            'group_id' => $groupId,
        ]);
    }

    /**
     * Initialize a NEW closed group for an explicitly resolved owner.
     * The authenticated actor is never changed or automatically joined.
     * Authorization and a durable creation reservation belong to the caller;
     * configureDraft must persist/verify its binding and gate while unpublished.
     *
     * A failed result may still have a resource. Only compensated=true proves
     * that this exact new draft and its native owner membership were removed.
     * Never retry creation from committed=false alone without caller evidence.
     *
     * @param callable(int): bool $configureDraft
     * @return array{ok: bool, group_id: int, committed: bool, compensated: bool}
     */
    public static function createClosedGroupForOwner(
        int $actorId,
        int $ownerId,
        string $name,
        string $description,
        callable $configureDraft
    ): array {
        $empty = ['ok' => false, 'group_id' => 0, 'committed' => false, 'compensated' => false];
        if ($actorId <= 0 || $ownerId <= 0 || trim($name) === '' || get_current_user_id() !== $actorId
            || !class_exists('PeepSoGroup') || !class_exists('PeepSoGroupUser')) {
            return $empty;
        }
        return PeepSoAddPostGuard::pinOnly([], static function () use ($actorId, $ownerId, $name, $description, $configureDraft): array {
            $groupId = 0;
            try {
                // The native null-ID constructor first promotes the current
                // actor. Start with the correct owner instead, then load the
                // existing-ID SDK branch for canonical defaults and metadata.
                $created = wp_insert_post([
                    'post_type' => 'peepso-group',
                    'post_status' => 'draft',
                    'post_author' => $ownerId,
                    'post_title' => $name,
                    'post_content' => $description,
                    'meta_input' => ['peepso_group_privacy' => 1],
                ], true);
                if (is_wp_error($created) || $created <= 0) {
                    return ['ok' => false, 'group_id' => 0, 'committed' => false, 'compensated' => false];
                }
                $groupId = $created;
                $failed = ['ok' => false, 'group_id' => $groupId, 'committed' => true, 'compensated' => false];
                return self::withMemberLock($groupId, $ownerId, static function () use ($actorId, $ownerId, $groupId, $configureDraft): array {
                    try {
                        if (!class_exists('PeepSoGroup') || !class_exists('PeepSoGroupUser')) {
                            return ['ok' => false, 'group_id' => $groupId, 'committed' => true, 'compensated' => false];
                        }
                        $state = \BCC\Core\Repositories\PeepSoGroupRepository::getNewGroupState($groupId);
                        if ($state === null) {
                            return ['ok' => false, 'group_id' => $groupId, 'committed' => true, 'compensated' => false];
                        }
                        if (!self::newDraftMatches($state, $ownerId) || $state['members'] !== []) {
                            return self::newGroupFailure($groupId, $ownerId, false);
                        }
                        $group = new \PeepSoGroup($groupId);
                        if ((int) $group->get('id') !== $groupId) {
                            return self::newGroupFailure($groupId, $ownerId, false);
                        }
                        $member = new \PeepSoGroupUser($groupId, $ownerId, $group);
                        if (!$member->member_join() || !$member->member_modify('member_owner')) {
                            return self::newGroupFailure($groupId, $ownerId, false);
                        }
                        $state = \BCC\Core\Repositories\PeepSoGroupRepository::getNewGroupState($groupId);
                        if ($state === null) {
                            return ['ok' => false, 'group_id' => $groupId, 'committed' => true, 'compensated' => false];
                        }
                        if (!self::newDraftMatches($state, $ownerId) || $state['members'] !== [$ownerId => 'member_owner']
                            || get_current_user_id() !== $actorId || $configureDraft($groupId) !== true) {
                            return self::newGroupFailure($groupId, $ownerId, false);
                        }
                        // Configuration hooks may write: prove the fresh state
                        // again, including the absence of any distinct actor.
                        $state = \BCC\Core\Repositories\PeepSoGroupRepository::getNewGroupState($groupId);
                        if ($state === null) {
                            return ['ok' => false, 'group_id' => $groupId, 'committed' => true, 'compensated' => false];
                        }
                        $privacy = self::readNewGroupPrivacy($groupId);
                        if ($privacy === null) {
                            return ['ok' => false, 'group_id' => $groupId, 'committed' => true, 'compensated' => false];
                        }
                        if (!self::newDraftMatches($state, $ownerId) || $state['members'] !== [$ownerId => 'member_owner']
                            || get_current_user_id() !== $actorId
                            || $privacy !== \BCC\Core\Repositories\PeepSoGroupPrivacy::CLOSED) {
                            return self::newGroupFailure($groupId, $ownerId, false);
                        }
                        // Once publication is attempted, even an unavailable
                        // result is never destructively compensated here.
                        $published = wp_update_post(['ID' => $groupId, 'post_status' => 'publish'], true);
                        $state = \BCC\Core\Repositories\PeepSoGroupRepository::getNewGroupState($groupId);
                        if (is_wp_error($published) || $published !== $groupId || !self::newPublishedMatches($state, $ownerId)) {
                            return self::newGroupFailure($groupId, $ownerId, true);
                        }
                        // Reload so the native create subscribers receive the
                        // complete published model, not a stale draft instance.
                        $publishedGroup = new \PeepSoGroup($groupId);
                        $state = \BCC\Core\Repositories\PeepSoGroupRepository::getNewGroupState($groupId);
                        if ((int) $publishedGroup->get('id') !== $groupId || !self::newPublishedMatches($state, $ownerId)
                            || get_current_user_id() !== $actorId
                            || self::readNewGroupPrivacy($groupId) !== \BCC\Core\Repositories\PeepSoGroupPrivacy::CLOSED) {
                            return self::newGroupFailure($groupId, $ownerId, true);
                        }
                        do_action('peepso_action_group_create', $publishedGroup);
                        $state = \BCC\Core\Repositories\PeepSoGroupRepository::getNewGroupState($groupId);
                        if (!self::newPublishedMatches($state, $ownerId) || get_current_user_id() !== $actorId
                            || self::readNewGroupPrivacy($groupId) !== \BCC\Core\Repositories\PeepSoGroupPrivacy::CLOSED) {
                            return self::newGroupFailure($groupId, $ownerId, true);
                        }
                        return ['ok' => true, 'group_id' => $groupId, 'committed' => true, 'compensated' => false];
                    } catch (\Throwable $error) {
                        \BCC\Core\Log\Logger::error('[bcc-core] explicit-owner group initialization unavailable', ['group_id' => $groupId]);
                        return ['ok' => false, 'group_id' => $groupId, 'committed' => true, 'compensated' => false];
                    }
                }, $failed);
            } catch (\Throwable $error) {
                // An insertion/hook may throw after writing before it returns
                // its ID. The caller's reservation must retain that ambiguity.
                \BCC\Core\Log\Logger::error('[bcc-core] explicit-owner group outcome unavailable', ['group_id' => $groupId]);
                return ['ok' => false, 'group_id' => $groupId, 'committed' => true, 'compensated' => false];
            }
        });
    }

    /**
     * Each publication/hook boundary needs a new canonical table read.
     * WordPress status hooks can change this value during the same call.
     *
     * @phpstan-impure
     */
    private static function readNewGroupPrivacy(int $groupId): ?int
    {
        return \BCC\Core\Repositories\PeepSoGroupPrivacy::privacyForGroup($groupId);
    }

    /**
     * @param array{post: array{owner_id: int, status: string, type: string}|null, members: array<int, string>}|null $state
     */
    private static function newDraftMatches(?array $state, int $ownerId): bool
    {
        return $state !== null && $state['post'] !== null && $state['post']['owner_id'] === $ownerId
            && $state['post']['status'] === 'draft' && $state['post']['type'] === 'peepso-group';
    }

    /**
     * @param array{post: array{owner_id: int, status: string, type: string}|null, members: array<int, string>}|null $state
     */
    private static function newPublishedMatches(?array $state, int $ownerId): bool
    {
        return $state !== null && $state['post'] !== null && $state['post']['owner_id'] === $ownerId
            && $state['post']['status'] === 'publish' && $state['post']['type'] === 'peepso-group'
            && $state['members'] === [$ownerId => 'member_owner'];
    }

    /**
     * Compensate only a strictly proven exact new draft and expected native
     * owner row. Unexpected members/owner/status or any failed read retain it.
     * Must run under the owner pair lock and request guard.
     *
     * @return array{ok: false, group_id: int, committed: bool, compensated: bool}
     */
    private static function newGroupFailure(int $groupId, int $ownerId, bool $publicationAttempted): array
    {
        $failed = ['ok' => false, 'group_id' => $groupId, 'committed' => true, 'compensated' => false];
        if ($publicationAttempted) {
            return $failed;
        }
        $state = \BCC\Core\Repositories\PeepSoGroupRepository::getNewGroupState($groupId);
        if ($state === null || !self::newDraftMatches($state, $ownerId) || ($state['members'] !== []
            && $state['members'] !== [$ownerId => 'member'] && $state['members'] !== [$ownerId => 'member_owner'])) {
            return $failed;
        }
        if ($state['members'] !== []) {
            if (!class_exists('PeepSoGroup') || !class_exists('PeepSoGroupUser')) {
                return $failed;
            }
            $member = new \PeepSoGroupUser($groupId, $ownerId, new \PeepSoGroup($groupId));
            if (!$member->member_leave()) {
                return $failed;
            }
        }
        $state = \BCC\Core\Repositories\PeepSoGroupRepository::getNewGroupState($groupId);
        if ($state === null || !self::newDraftMatches($state, $ownerId) || $state['members'] !== []) {
            return $failed;
        }
        if (!wp_delete_post($groupId, true)) {
            return $failed;
        }
        $state = \BCC\Core\Repositories\PeepSoGroupRepository::getNewGroupState($groupId);
        if ($state === null || $state['post'] !== null || $state['members'] !== []) {
            return $failed;
        }
        return ['ok' => false, 'group_id' => $groupId, 'committed' => false, 'compensated' => true];
    }

    /**
     * Create a new plain peepso-group owned by $ownerId.
     *
     * V1: name + description + privacy only (open | closed | secret).
     * NFT-gated holder groups and Locals have their own write paths;
     * this method intentionally produces a "plain" user-created group
     * — no gate config, no chain binding, no Local naming prefix.
     *
     * PeepSoGroup's constructor is the documented create entry point.
     * When called with `(null, $dataArray)` it:
     *   1. INSERTs a wp_post (post_type=peepso-group, status=publish)
     *   2. Sets per-property post_meta (privacy, joinable, etc.)
     *   3. Adds the owner as a member via PeepSoGroupUser::member_join
     *      with role=member_owner (triggered by the
     *      `peepso_action_group_create` subscriber chain inside the
     *      peepso-groups plugin)
     *   4. Fires `peepso_action_group_create` for downstream listeners
     *      (activity stream, notifications, BCC's GatedGroupProvisioning,
     *      etc.)
     *
     * Privacy values mirror PeepSoGroupPrivacy constants:
     *   0 = open    (anyone can join)
     *   1 = closed  (request to join, admin approves)
     *   2 = secret  (invite-only; doesn't surface in discovery)
     *
     * Returns the new group_id on success, 0 on failure (PeepSo
     * unavailable, invalid input, wp_insert_post error).
     */
    public static function createPlainGroup(
        int $ownerId,
        string $name,
        string $description,
        int $privacy,
        int $chainTagId = 0,
        int $trustGateMin = 0
    ): int {
        if ($ownerId <= 0 || $name === '') {
            return 0;
        }
        if (!in_array($privacy, [0, 1, 2], true)) {
            return 0;
        }
        // Trust gate values must be one of the canonical tiers — server
        // rejects everything else so a creative client can't smuggle in
        // arbitrary thresholds (e.g. 1, 999) that would either trivialize
        // the gate or lock out every viewer. 0 means "no trust gate."
        if ($trustGateMin !== 0 && !in_array($trustGateMin, [25, 50, 75], true)) {
            return 0;
        }
        if (!class_exists('PeepSoGroup')) {
            \BCC\Core\Observability\DegradationMetrics::record('peepso_absence', 'group_writer_create');
            static $loggedOnce = false;
            if (!$loggedOnce) {
                \BCC\Core\Log\Logger::warning('[bcc-core] PeepSo not loaded — degraded path in ' . __METHOD__);
                $loggedOnce = true;
            }
            return 0;
        }

        // wp_slash(): PeepSo hands both to wp_insert_post() / wp_update_post(),
        // which take one level of backslashes off.
        $data = [
            'owner_id'    => $ownerId,
            'name'        => wp_slash($name),
            'description' => wp_slash($description),
            'meta'        => [
                // Mirrors PeepSoGroupPrivacy::PRIVACY_OPEN/CLOSED/SECRET.
                'privacy' => $privacy,
            ],
        ];

        // ⚠⚠ F-361 — A PEEPSO MODEL WRITE, which #149's guard could not
        // see: it knew WordPress function NAMES, and this is a
        // constructor. `new PeepSoGroup(null, $data)` runs
        // `wp_insert_post()` (peepso-groups group.php:308).
        //
        // TWO arguments CREATE; ONE only loads — which is why the
        // `new \PeepSoGroup($groupId)` reads elsewhere in this file are
        // left alone, and why the guard counts arguments rather than
        // matching the class name.
        //
        // This is reached from a MEMBER creating a community (trust's
        // MyGroupsEndpoint), so the write must stay inside `pinOnly`.
        $group = PeepSoAddPostGuard::pinOnly(
            [], // creating a community drives nothing through the request
            static fn () => new \PeepSoGroup(null, $data)
        );

        // PeepSoGroup returns FALSE from its constructor's get_posts
        // fallback when the wp_post insert failed. The id property
        // is the canonical post-creation success signal.
        $groupId = (int) $group->get('id');
        if ($groupId <= 0) {
            return 0;
        }

        // Chain-tag binding — IMMUTABLE per the create-flow contract.
        // Written outside PeepSoGroup's meta_data_map because that map
        // is PeepSo's own (peepso_group_* keys + their schema). The
        // BCC chain tag lives in its own `_bcc_chain_tag` key so it
        // doesn't collide with NFT gating (`_bcc_gate_chain_id`) or
        // PeepSo's own meta surface. The user-facing form locks this
        // field at creation; we deliberately use add_post_meta (not
        // update_post_meta) so a future code path that tries to mutate
        // it surfaces as a no-op (existing key + unique=true is a
        // PeepSo-style guard rail).
        if ($chainTagId > 0) {
            add_post_meta($groupId, '_bcc_chain_tag', (string) $chainTagId, true);
        }

        // Trust gate — IMMUTABLE per the create-flow contract. Same
        // unique=true add_post_meta posture as the chain tag so a
        // bug that tries to rewrite the threshold is a silent no-op
        // rather than a stealth tier downgrade. MyGroupsEndpoint::postJoin
        // reads this meta and rejects joins from viewers whose
        // reputation score falls below the threshold.
        if ($trustGateMin > 0) {
            add_post_meta($groupId, '_bcc_trust_gate_min', (string) $trustGateMin, true);
        }

        return $groupId;
    }

    /**
     * Transfer ownership of $groupId from $fromUserId to $toUserId.
     *
     * This is the SANCTIONED WRITE PATH ONLY (Rank Phase 7, §21.2). The
     * BCC policy gates — capability resolution (transfer_community /
     * receive_community), ownership caps, and the 30-day custody
     * cooldown — live in bcc-trust (CapabilityResolver +
     * CommunityCustodyService); callers MUST gate before invoking per
     * the peepso-write-guard rule. The preconditions below are defense
     * in depth, not the policy.
     *
     * Runs under the community's owner lock and both people's pair locks
     * (order: {@see withOwnerLock()}), so nothing that was checked can change
     * through another door before it is written.
     *
     * Mirrors PeepSo's canonical owner-change sequence
     * (peepso-groups/classes/api/groupuserajax.php, member_modify with
     * role=member_owner):
     *
     *   1. Read the current owner from both of PeepSo's books.
     *   2. Promote the receiver's EXISTING membership row to member_owner.
     *      Not with PeepSo's member_modify(): that writes whatever the row
     *      says by then. promoteToOwner() names the state it expects.
     *   3. Switch the owner pointer: $group->update(['owner_id' => …])
     *      (post_author via PeepSo's post_data_map), then VERIFY the
     *      pointer moved by re-reading the group — PeepSoGroup::update()
     *      is void and swallows wp_update_post failure (step 3b below).
     *   4. Demote the previous owner's row to member_manager, only while it
     *      still is the owner row, and refresh the member count.
     *   5. Fire `peepso_action_group_user_role_change_manager` (old
     *      owner) then `peepso_action_group_user_role_change_owner`
     *      (new owner) — same order as PeepSo's AJAX layer, so
     *      notification/activity subscribers behave identically.
     *
     * Preconditions (all failures return false + Logger::error; a busy lock
     * too, with a warning):
     *   - group exists (PeepSoGroup resolves the id)
     *   - $fromUserId IS the current owner (both the post_author-backed
     *     owner_id AND the gm_user_status='member_owner' row)
     *   - $toUserId has an ACTIVE membership row (gm_user_status LIKE
     *     'member%', not owner). NEVER inserts one — §C2 single-graph:
     *     membership creation goes through join(), not through a
     *     transfer side effect.
     *
     * Returns true only when the full sequence completed. A mid-sequence
     * failure (e.g. the demote UPDATE failing after the promote landed)
     * returns false with an error log describing the partial state —
     * PeepSo tolerates the intermediate shape (its own AJAX layer does
     * not check these writes at all) and a retry is safe.
     *
     * Known limit: the pointer write is wp_update_post(), which stores the
     * whole post again. A change of the post's status made in wp-admin at
     * that very moment takes no lock and can be overwritten.
     */
    public static function transferOwnership(int $groupId, int $fromUserId, int $toUserId): bool
    {
        if ($groupId <= 0 || $fromUserId <= 0 || $toUserId <= 0 || $fromUserId === $toUserId) {
            return false;
        }
        if (!class_exists('PeepSoGroup') || !class_exists('PeepSoGroupUsers')) {
            \BCC\Core\Observability\DegradationMetrics::record('peepso_absence', 'group_writer_transfer');
            static $loggedOnce = false;
            if (!$loggedOnce) {
                \BCC\Core\Log\Logger::warning('[bcc-core] PeepSo not loaded — degraded path in ' . __METHOD__);
                $loggedOnce = true;
            }
            return false;
        }

        return self::withOwnerLock($groupId, static fn (): bool => self::withMemberLock(
            $groupId,
            min($fromUserId, $toUserId),
            static fn (): bool => self::withMemberLock(
                $groupId,
                max($fromUserId, $toUserId),
                static fn (): bool => self::transferOwnershipLocked($groupId, $fromUserId, $toUserId),
                false
            ),
            false
        ), false);
    }

    /** transferOwnership() under the owner lock and both pair locks. */
    private static function transferOwnershipLocked(int $groupId, int $fromUserId, int $toUserId): bool
    {
        // Read past the object cache: this request may have loaded the group
        // before it had to wait for the locks.
        $owners = \BCC\Core\Repositories\PeepSoGroupRepository::ownersOrUnknown([$groupId]);
        if ($owners === null) {
            \BCC\Core\Log\Logger::error('[bcc-core] group transfer refused — the owner could not be read', [
                'group_id' => $groupId,
            ]);
            return false;
        }

        // Group must exist. PeepSoGroup's constructor resolves via
        // get_posts; a missing/foreign id leaves the id unresolved.
        if (!class_exists('PeepSoGroup') || !isset($owners[$groupId]) || (int) (new \PeepSoGroup($groupId))->get('id') !== $groupId) {
            \BCC\Core\Log\Logger::error('[bcc-core] group transfer refused — group not found', [
                'group_id' => $groupId,
            ]);
            return false;
        }

        // $fromUserId must be the CURRENT owner on both books: the
        // post_author-backed owner_id AND the membership-row role. A
        // mismatch means the caller is stale (or the two stores drifted)
        // — refuse rather than guess.
        $currentOwnerId = $owners[$groupId]['owner_id'];
        if ($currentOwnerId !== $fromUserId) {
            \BCC\Core\Log\Logger::error('[bcc-core] group transfer refused — from-user is not the owner', [
                'group_id'      => $groupId,
                'from_user_id'  => $fromUserId,
                'current_owner' => (int) $currentOwnerId,
            ]);
            return false;
        }
        $fromStatus = \BCC\Core\Repositories\PeepSoGroupRepository::getMembershipStatusOrFail($fromUserId, $groupId);
        if ($fromStatus !== 'member_owner') {
            \BCC\Core\Log\Logger::error('[bcc-core] group transfer refused — owner membership row missing', [
                'group_id'     => $groupId,
                'from_user_id' => $fromUserId,
                'from_status'  => $fromStatus === false ? 'unreadable' : (string) $fromStatus,
            ]);
            return false;
        }

        // Receiver must ALREADY be an active member (gm_user_status LIKE
        // 'member%' — same ACTIVE convention as PeepSoGroupRepository).
        // pending_* / banned / block_invites / absent rows are refused;
        // we never insert a membership row here (§C2 single-graph).
        $toStatus = \BCC\Core\Repositories\PeepSoGroupRepository::getMembershipStatusOrFail($toUserId, $groupId);
        if (!is_string($toStatus) || !str_starts_with($toStatus, 'member') || $toStatus === 'member_owner') {
            \BCC\Core\Log\Logger::error('[bcc-core] group transfer refused — receiver has no active membership', [
                'group_id'   => $groupId,
                'to_user_id' => $toUserId,
                'to_status'  => $toStatus === false ? 'unreadable' : (string) $toStatus,
            ]);
            return false;
        }

        // Step 2 — promote the receiver's row, only while it still says what
        // was read. PeepSo's own screens take no lock: a ban that landed there
        // in between stays a ban, and nothing has been written yet.
        if (\BCC\Core\Repositories\PeepSoGroupMembershipWriteRepository::promoteToOwner($toUserId, $groupId, $toStatus) !== 1) {
            \BCC\Core\Log\Logger::error('[bcc-core] group transfer failed — receiver promote did not apply', [
                'group_id'   => $groupId,
                'to_user_id' => $toUserId,
            ]);
            return false;
        }

        // Step 3 — switch the owner pointer (post_author). PeepSo's
        // update() maps owner_id through post_data_map → wp_update_post.
        // {@see moveOwnerPointer()} writes it and reads it back.
        //
        // Step 3b — VERIFY the pointer actually moved. PeepSoGroup::update()
        // is void and swallows a wp_update_post failure, so a silent miss
        // here would leave the receiver promoted (step 2) while post_author
        // still names the old owner — and we'd then demote the old owner
        // and fire success hooks on top of a broken pointer. Re-read via a
        // fresh PeepSoGroup (wp_update_post cleans the post cache, so this
        // reflects the DB) and fail fast BEFORE the step-4 demote and the
        // step-5 hooks, which have not run yet. PARTIAL-state semantics on
        // this branch: receiver row = member_owner, old-owner row =
        // member_owner, owner_id = old owner. No rollback of the
        // already-applied step-2 promote is attempted; note that a retry
        // of transferOwnership will be REFUSED by the receiver-status
        // precondition (to_status is now member_owner), so the operator
        // sees the partial state loudly instead of a double-fire.
        $pointer = self::moveOwnerPointer($groupId, $toUserId);
        if ($pointer !== $toUserId) {
            \BCC\Core\Log\Logger::error('[bcc-core] group transfer PARTIAL — owner pointer did not move', [
                'group_id'      => $groupId,
                'from_user_id'  => $fromUserId,
                'to_user_id'    => $toUserId,
                'current_owner' => $pointer,
            ]);
            return false;
        }

        // Step 4 — demote the previous owner to member_manager. On
        // failure the group would carry TWO member_owner rows — surface
        // loudly and return false; a retry re-runs the sequence safely
        // (the owner_id check above will then refuse, so the operator
        // sees the partial state instead of a silent success).
        // No row changed is fine: then it is no owner row any more, which is
        // what this step is for.
        $demoted = \BCC\Core\Repositories\PeepSoGroupMembershipWriteRepository::demoteOwner($fromUserId, $groupId);
        self::refreshMemberCount($groupId);
        if ($demoted === false) {
            \BCC\Core\Log\Logger::error('[bcc-core] group transfer PARTIAL — old-owner demote did not apply', [
                'group_id'     => $groupId,
                'from_user_id' => $fromUserId,
                'to_user_id'   => $toUserId,
            ]);
            return false;
        }

        // Step 5 — fire both role-change hooks in PeepSo's AJAX order
        // (manager for the demoted old owner, then owner for the
        // receiver) so downstream subscribers see identical events.
        do_action('peepso_action_group_user_role_change_manager', $groupId, $fromUserId);
        do_action('peepso_action_group_user_role_change_owner', $groupId, $toUserId);

        return true;
    }

    /**
     * Switch the owner pointer (post_author) and answer who it names
     * afterwards (0 = nobody), read from a fresh PeepSoGroup. transferOwnership()
     * and appointOwner() share it.
     */
    private static function moveOwnerPointer(int $groupId, int $toUserId): int
    {
        if (!class_exists('PeepSoGroup')) {
            return 0;
        }
        // wp_update_post() stores the whole post again, as this request knows
        // it. Forget what was loaded before the owner lock was taken, or an
        // edit that was saved meanwhile would be undone.
        clean_post_cache($groupId);
        $group = new \PeepSoGroup($groupId);

        // ⚠ F-361 — the other PeepSo model write: `update()` maps
        // owner_id through post_data_map to `wp_update_post()`
        // (group.php:355), which fires the action. Reached from
        // CommunityCustodyService on a member's own custody request.
        //
        // ⚠ A BLOCK CLOSURE RETURNING A VALUE, not an arrow fn, and not a
        // blanket PHPStan suppression. `pinOnly()` is `@template TResult`
        // over `callable(): TResult`, and `PeepSoGroup::update()` is
        // declared VOID — so an arrow fn gives PHPStan nothing to resolve
        // TResult from ("Unable to resolve the template type TResult",
        // level 8). Returning a value is the honest fix: suppressing the
        // whole call would hide a real signature mismatch that the next
        // void write hits too.
        //
        // ⚠⚠ AND DO NOT SPELL OUT A PHPSTAN SUPPRESSION COMMENT ANYWHERE
        // IN THIS FILE'S PROSE. PHPStan reads that annotation ANYWHERE in a
        // comment and acts on it, so writing it out — even in backticks,
        // even to say it is NOT being used — produces a non-ignorable parse
        // error of its own. Measured: that is precisely what the first
        // version of THIS comment did, and it is the third time on F-361
        // that naming a mechanism in a comment made the mechanism react.
        // Describe it; never write the annotation.
        PeepSoAddPostGuard::pinOnly(
            [], // an owner pointer change drives nothing through the request
            static function () use ($group, $toUserId): bool {
                /** @phpstan-ignore-next-line — PeepSo classes are runtime-only. */
                $group->update(['owner_id' => $toUserId]);

                // update() is void and swallows a wp_update_post failure —
                // the re-read below is what actually verifies the pointer moved,
                // so this `true` claims nothing about success.
                return true;
            }
        );

        return (int) (new \PeepSoGroup($groupId))->get('owner_id');
    }

    /**
     * One change at a time to the community itself: who owns it
     * (transferOwnership(), appointOwner(), releaseOwner()), its name, description, privacy
     * and cover (the staff doors). So what such a door read is still true
     * when it writes.
     *
     * ⚠ THE ORDER, for every door that needs more than one lock:
     *   1. this lock;
     *   2. then the pair locks ({@see withMemberLock()}), lowest account
     *      number first.
     * Every other door takes one pair lock and no lock of this class after it.
     * Never ask for this lock while holding a pair lock. bcc-trust takes its
     * custody and request locks around a call to a door, never inside one. A
     * listener that runs inside a door may take a lock of its own only if
     * nothing is asked for while holding it (the rejoin-block map is one).
     *
     * PeepSo's own screens and wp-admin don't take it.
     *
     * @template T
     * @param callable(): T $write
     * @param T $onBusy
     * @return T
     */
    private static function withOwnerLock(int $groupId, callable $write, mixed $onBusy): mixed
    {
        $key = 'bcc_group_owner_' . $groupId;
        if (!\BCC\Core\DB\AdvisoryLock::acquire($key, self::MEMBER_LOCK_WAIT_SECONDS)) {
            \BCC\Core\Log\Logger::warning('[bcc-core] group write skipped — owner lock not acquired', ['group_id' => $groupId]);
            return $onBusy;
        }
        try {
            return $write();
        } finally {
            \BCC\Core\DB\AdvisoryLock::release($key);
        }
    }

    /**
     * Make $userId the owner of a group that has NO owner: the account its
     * owner pointer (post_author) names does not exist.
     *
     * This is the SANCTIONED WRITE PATH ONLY, like transferOwnership(). Who
     * may appoint, and who may be appointed (rank, ownership limit, Halls
     * for administrators only), is decided in bcc-trust; callers MUST gate
     * first. The suspension check here is defense in depth: it runs under
     * the lock, right before the write.
     *
     * Order: promote the member's EXISTING row, remove owner rows of accounts
     * that are gone (otherwise the group has two), refresh the member count,
     * move the pointer, read both books once more, fire PeepSo's "new owner"
     * action. The pointer is the LAST write: if anything before it fails, the group still counts as one
     * without an owner, and calling again for the same member finishes it.
     *
     * Each membership write names what it relies on in its own statement
     * ({@see \BCC\Core\Repositories\PeepSoGroupMembershipWriteRepository}), so
     * a ban or an account that changes after the check is not overwritten.
     *
     * Outcomes:
     *   - DONE         $userId is the owner on both books, also when that was
     *                  already so
     *   - CONFLICT     another living owner, on either book, or the member's
     *                  row changed at that moment; nothing was written
     *   - REFUSED      no such group, or $userId is not an active member of it
     *                  or is suspended; nothing was written
     *   - UNAVAILABLE  PeepSo missing, a busy lock, a read or write that
     *                  failed, or both books did not name $userId alone at the
     *                  end (PeepSo's own screens take no lock). Part of it may
     *                  be written; calling again is safe, but look first
     *
     * `removed` holds the account numbers whose owner row went, also when a
     * later step failed, so the caller can log them.
     *
     * @return array{outcome: self::OUTCOME_*, removed: list<int>}
     */
    public static function appointOwner(int $groupId, int $userId): array
    {
        if ($groupId <= 0 || $userId <= 0) {
            return self::appointed(self::OUTCOME_REFUSED);
        }

        return self::withOwnerLock($groupId, static fn (): array => self::withMemberLock(
            $groupId,
            $userId,
            static fn (): array => self::appointOwnerLocked($groupId, $userId),
            self::appointed(self::OUTCOME_UNAVAILABLE)
        ), self::appointed(self::OUTCOME_UNAVAILABLE));
    }

    /**
     * appointOwner() under both locks.
     *
     * @return array{outcome: self::OUTCOME_*, removed: list<int>}
     */
    private static function appointOwnerLocked(int $groupId, int $userId): array
    {
        if (!class_exists('PeepSoGroup') || !class_exists('PeepSoGroupUsers')) {
            \BCC\Core\Log\Logger::warning('[bcc-core] PeepSo not loaded — degraded path in ' . __METHOD__);
            return self::appointed(self::OUTCOME_UNAVAILABLE);
        }
        $owners = \BCC\Core\Repositories\PeepSoGroupRepository::ownersOrUnknown([$groupId]);
        if ($owners === null) {
            return self::appointed(self::OUTCOME_UNAVAILABLE);
        }
        if (!isset($owners[$groupId]) || (int) (new \PeepSoGroup($groupId))->get('id') !== $groupId) {
            return self::appointed(self::OUTCOME_REFUSED);
        }

        ['owner_id' => $pointer, 'living_rows' => $living, 'gone_rows' => $gone] = $owners[$groupId];
        if ($pointer !== null) {
            return self::appointed($pointer === $userId && $living === [$userId] ? self::OUTCOME_DONE : self::OUTCOME_CONFLICT);
        }
        if ($living !== [] && $living !== [$userId]) {
            return self::appointed(self::OUTCOME_CONFLICT);
        }

        $status = \BCC\Core\Repositories\PeepSoGroupRepository::getMembershipStatusOrFail($userId, $groupId);
        $barred = \BCC\Core\Permissions\Permissions::suspensionState($userId, false);
        if ($status === false || $barred === null) {
            return self::appointed(self::OUTCOME_UNAVAILABLE);
        }
        if ($barred || $status === null || !str_starts_with($status, 'member')) {
            return self::appointed(self::OUTCOME_REFUSED);
        }

        // Already the owner row: an earlier call stopped halfway.
        if ($status !== 'member_owner') {
            $promoted = \BCC\Core\Repositories\PeepSoGroupMembershipWriteRepository::promoteToOwner($userId, $groupId, $status);
            if ($promoted === false) {
                self::logWriteFailure('owner appointment', $userId, $groupId);
                return self::appointed(self::OUTCOME_UNAVAILABLE);
            }
            if ($promoted !== 1) {
                return self::appointed(self::OUTCOME_CONFLICT);
            }
        }

        $removed = [];
        foreach ($gone as $goneId) {
            // 0 rows is not good enough either: the row would still say that someone else owns the group.
            if (\BCC\Core\Repositories\PeepSoGroupMembershipWriteRepository::deleteOwnerRowOfGoneAccount($goneId, $groupId) !== 1) {
                self::logWriteFailure('owner appointment', $userId, $groupId);
                return self::appointed(self::OUTCOME_UNAVAILABLE, $removed);
            }
            $removed[] = $goneId;
        }
        (new \PeepSoGroupUsers($groupId))->update_members_count();

        if (self::moveOwnerPointer($groupId, $userId) !== $userId) {
            self::logWriteFailure('owner appointment', $userId, $groupId, 'the owner pointer did not move');
            return self::appointed(self::OUTCOME_UNAVAILABLE, $removed);
        }

        // PeepSo's own role and ban screens take none of these locks: a second
        // owner, or a ban of this one, may have landed since the first read.
        $after = \BCC\Core\Repositories\PeepSoGroupRepository::ownersOrUnknown([$groupId])[$groupId] ?? null;
        if ($after === null || $after['owner_id'] !== $userId || $after['living_rows'] !== [$userId]) {
            self::logWriteFailure('owner appointment', $userId, $groupId, 'the owner could not be confirmed after the writes');
            return self::appointed(self::OUTCOME_UNAVAILABLE, $removed);
        }
        do_action('peepso_action_group_user_role_change_owner', $groupId, $userId);

        return self::appointed(self::OUTCOME_DONE, $removed);
    }

    /**
     * $userId stops being the owner of a group, and nobody owns it until
     * appointOwner() gives it to somebody. They stay in it as an ordinary
     * member: a helper's row of theirs goes too. The group itself, its members, its
     * privacy and its posts are not touched.
     *
     * This is the SANCTIONED WRITE PATH ONLY, like transferOwnership():
     * callers MUST have decided first that this member no longer owns it.
     *
     * Order: the owner row first, the pointer (post_author) last. If it stops
     * in between, the member has already lost the owner's rights, and calling
     * again finishes it.
     *
     * Outcomes:
     *   - DONE         nobody owns the group, also when that was already so
     *   - CONFLICT     somebody else owns it, on either book, or the owner row
     *                  changed at that moment; nothing was written
     *   - REFUSED      no such group; nothing was written
     *   - UNAVAILABLE  PeepSo missing, a busy lock, a read or write that
     *                  failed, or somebody else became the owner at that
     *                  moment (they stay it). Part of it may be written;
     *                  calling again is safe
     *
     * @return self::OUTCOME_*
     */
    public static function releaseOwner(int $groupId, int $userId): string
    {
        if ($groupId <= 0 || $userId <= 0) {
            return self::OUTCOME_REFUSED;
        }

        return self::withOwnerLock($groupId, static fn (): string => self::withMemberLock(
            $groupId,
            $userId,
            static fn (): string => self::releaseOwnerLocked($groupId, $userId),
            self::OUTCOME_UNAVAILABLE
        ), self::OUTCOME_UNAVAILABLE);
    }

    /**
     * releaseOwner() under both locks.
     *
     * @return self::OUTCOME_*
     */
    private static function releaseOwnerLocked(int $groupId, int $userId): string
    {
        if (!class_exists('PeepSoGroup') || !class_exists('PeepSoGroupUsers')) {
            \BCC\Core\Log\Logger::warning('[bcc-core] PeepSo not loaded — degraded path in ' . __METHOD__);
            return self::OUTCOME_UNAVAILABLE;
        }
        $owners = \BCC\Core\Repositories\PeepSoGroupRepository::ownersOrUnknown([$groupId]);
        if ($owners === null) {
            return self::OUTCOME_UNAVAILABLE;
        }
        if (!isset($owners[$groupId]) || (int) (new \PeepSoGroup($groupId))->get('id') !== $groupId) {
            return self::OUTCOME_REFUSED;
        }

        ['owner_id' => $pointer, 'living_rows' => $living] = $owners[$groupId];
        if (!in_array($pointer, [null, $userId], true) || array_diff($living, [$userId]) !== []) {
            return self::OUTCOME_CONFLICT;
        }
        if ($pointer === null && $living === []) {
            return self::OUTCOME_DONE;
        }

        $released = \BCC\Core\Repositories\PeepSoGroupMembershipWriteRepository::releaseOwner($userId, $groupId);
        if ($released === false) {
            self::logWriteFailure('owner release', $userId, $groupId);
            return self::OUTCOME_UNAVAILABLE;
        }
        // No row to change is fine when only the owner field was left.
        if ($released !== 1 && $living !== []) {
            return self::OUTCOME_CONFLICT;
        }
        self::refreshMemberCount($groupId);
        if ($pointer !== null) {
            // Not moveOwnerPointer(): that would also clear the field for an
            // owner whom PeepSo or wp-admin named since the read above.
            $cleared = \BCC\Core\Repositories\PeepSoGroupMembershipWriteRepository::clearOwnerField($userId, $groupId);
            clean_post_cache($groupId);
            if ($cleared !== 1) {
                self::logWriteFailure('owner release', $userId, $groupId, 'the owner field was not cleared');
                return self::OUTCOME_UNAVAILABLE;
            }
        }

        // PeepSo's own screens take none of these locks, see appointOwnerLocked().
        $after = \BCC\Core\Repositories\PeepSoGroupRepository::ownersOrUnknown([$groupId])[$groupId] ?? null;
        if ($after === null || $after['owner_id'] !== null || $after['living_rows'] !== []) {
            self::logWriteFailure('owner release', $userId, $groupId, 'the release could not be confirmed after the writes');
            return self::OUTCOME_UNAVAILABLE;
        }
        do_action('peepso_action_group_user_role_change_member', $groupId, $userId);

        return self::OUTCOME_DONE;
    }

    // ── Staff doors: edit a community, change a role, ban, lift a ban ───
    //
    // ⚠ NONE OF THESE CHECKS WHO IS ASKING. The caller must have checked for a
    // site administrator (`manage_options`) first, and that the person is not a
    // site administrator or the actor.
    //
    // They work on ordinary, member-created communities only, and check that
    // themselves: a community with a kind (a Hall, a holder group, a delegator
    // community, a system group) is REFUSED, one whose kind can't be read is
    // UNAVAILABLE.
    //
    // Every answer says what happened: `outcome`, and `reason` when nothing
    // was changed on purpose. "Nothing to change" is UNCHANGED, never DONE.
    //
    //   DONE         it was written, and the edits were read back
    //   UNCHANGED    it already was so; nothing was written
    //   REFUSED      not allowed, see `reason` (REASON_*); nothing was written
    //   CONFLICT     the person's row changed at that moment; nothing was
    //                written, look again
    //   UNAVAILABLE  PeepSo missing, a busy lock, or a read or write that
    //                failed; nothing was written. One exception: liftBan(),
    //                when a second, active row lay beside the ban and then
    //                deleting the ban failed. That row is banned too by then,
    //                so the person stays banned
    //   UNCONFIRMED  the two doors on the community itself: the write ran, and
    //                part or all of it may be stored. `changed` lists what of
    //                an edit was seen to be stored
    //
    // After the last two, calling again is safe.
    //
    // Those two doors also refuse a SECRET community (it is out of staff's
    // reach), and one whose privacy can't be read is UNAVAILABLE. Both are
    // decided under the lock. The doors on a person leave that to the caller.

    /** It already was so. Not an OUTCOME_*: the doors above never answer it. */
    public const UNCHANGED = 'unchanged';
    /** The write ran, but it could not be confirmed. Not an OUTCOME_*, as UNCHANGED. */
    public const UNCONFIRMED = 'unconfirmed';

    /** The input is empty, unknown or not a possible value. */
    public const REASON_BAD_VALUE = 'bad_value';
    /** There is no such community, or it is in the trash. */
    public const REASON_NO_GROUP = 'no_such_group';
    /** A Hall, a holder group or another community with a kind of its own. */
    public const REASON_NOT_ORDINARY = 'not_ordinary';
    /** The community is secret, so staff can't change it. */
    public const REASON_SECRET = 'is_secret';
    /** The new privacy is more open than the current one. */
    public const REASON_PRIVACY_CANNOT_OPEN = 'privacy_cannot_open';
    /** The person owns the community, on either of PeepSo's books. */
    public const REASON_OWNER = 'is_owner';
    /** No row for this person, or (for a role) only a request or invitation. */
    public const REASON_NOT_A_MEMBER = 'not_a_member';
    /** The person is banned: lift the ban first. */
    public const REASON_BANNED = 'is_banned';
    /** A member who may only read; a new role would lift that. */
    public const REASON_READ_ONLY = 'is_read_only';

    /** The kind marker; an ordinary community has none. Same key as PeepSoGroupRepository::META_KIND. */
    private const META_KIND = '_bcc_group_kind';

    /**
     * Change an ordinary community's name, description or privacy. Its address
     * never changes. Send plain text: the slashes WordPress expects are added
     * here.
     *
     * Privacy only becomes stricter: open (0), closed (1), secret (2). A more
     * open value refuses the whole call, because people wrote under the old
     * promise. The other rules about privacy (a trust minimum, open join
     * requests) and the length limits belong to the caller.
     *
     * PeepSo's rename and privacy notices are not sent: each writes a notice
     * to every member in one go.
     *
     * Only the text itself and the "modified" time are written to the post,
     * never the owner or the status, so a change of either stands.
     *
     * The name and description are stored first, the privacy last and only when
     * the text is confirmed. So after a text that failed the community is as
     * open as it was, and the same call can be made again.
     *
     * `privacy_from` is the privacy read under the lock, before the write: the
     * one to record. Null when nothing was compared (refused or unavailable
     * before that).
     *
     * @param array{name?: string, description?: string, privacy?: int} $changes
     * @return array{outcome: self::OUTCOME_*|self::UNCHANGED|self::UNCONFIRMED, reason: self::REASON_*|null, changed: list<'name'|'description'|'privacy'>, privacy_from: int|null}
     */
    public static function updatePlainGroup(int $groupId, array $changes): array
    {
        if ($groupId <= 0 || $changes === [] || array_diff(array_keys($changes), ['name', 'description', 'privacy']) !== []
            || !in_array($changes['privacy'] ?? 0, [0, 1, 2], true)) {
            return self::edited(self::OUTCOME_REFUSED, self::REASON_BAD_VALUE);
        }

        return self::withOwnerLock($groupId, static fn (): array => self::updatePlainGroupLocked($groupId, $changes), self::edited(self::OUTCOME_UNAVAILABLE));
    }

    /**
     * updatePlainGroup() under the owner lock.
     *
     * @param array{name?: string, description?: string, privacy?: int} $changes
     * @return array{outcome: self::OUTCOME_*|self::UNCHANGED|self::UNCONFIRMED, reason: self::REASON_*|null, changed: list<'name'|'description'|'privacy'>, privacy_from: int|null}
     */
    private static function updatePlainGroupLocked(int $groupId, array $changes): array
    {
        $before = self::storedGroup($groupId);
        $stop   = self::editStop($groupId, $before['privacy'] ?? null);
        if ($stop !== null || $before === null) {
            return self::edited($stop['outcome'] ?? self::OUTCOME_UNAVAILABLE, $stop['reason'] ?? null);
        }

        // $wanted is what will be stored: the text after WordPress's own save
        // filters, as wp_update_post() would store it.
        $wanted = [];
        if (isset($changes['name'])) {
            $wanted['name'] = self::asStored('post_title', $changes['name'], $groupId);
            if (trim($wanted['name']) === '') {
                return self::edited(self::OUTCOME_REFUSED, self::REASON_BAD_VALUE);
            }
        }
        if (isset($changes['description'])) {
            $wanted['description'] = self::asStored('post_content', $changes['description'], $groupId);
        }
        if (isset($changes['privacy'])) {
            if ($changes['privacy'] < $before['privacy']) {
                return self::edited(self::OUTCOME_REFUSED, self::REASON_PRIVACY_CANNOT_OPEN);
            }
            $wanted['privacy'] = $changes['privacy'];
        }

        $todo = array_keys(array_diff_assoc($wanted, $before));
        if ($todo === []) {
            return self::edited(self::UNCHANGED, null, [], $before['privacy']);
        }
        $data = array_intersect_key($wanted, array_flip($todo));

        // The text first, the privacy last. After "secret" staff can't reach the
        // community, so a text that was not stored could not be tried again.
        // A step that can't be confirmed ends the edit.
        $text = $data;
        unset($text['privacy']);
        $steps = $text === [] ? [] : [$text];
        if (isset($data['privacy'])) {
            $steps[] = ['privacy' => $data['privacy']];
        }
        $wrote = false;
        $after = $before;
        foreach ($steps as $step) {
            $wrote = self::writeEdit($groupId, $step) || $wrote;
            $after = self::storedGroup($groupId);
            if ($after === null || array_diff_assoc($step, $after) !== []) {
                break;
            }
        }

        $changed = $after === null ? [] : array_keys(array_intersect_assoc($data, $after));
        if ($changed !== $todo) {
            \BCC\Core\Log\Logger::error('[bcc-core] group edit could not be confirmed', [
                'group_id' => $groupId,
                'fields'   => implode('|', $todo),
                'stored'   => implode('|', $changed),
            ]);
            // It never ran, or all of it is seen to be as before: nothing was written.
            return !$wrote || $after === $before
                ? self::edited(self::OUTCOME_UNAVAILABLE, null, [], $before['privacy'])
                : self::edited(self::UNCONFIRMED, null, $changed, $before['privacy']);
        }

        return self::edited(self::OUTCOME_DONE, null, $changed, $before['privacy']);
    }

    /**
     * One step of an edit. The answer only says whether it ran; what is stored
     * is read afterwards.
     *
     * @param array{name?: string, description?: string, privacy?: int} $data
     */
    private static function writeEdit(int $groupId, array $data): bool
    {
        try {
            return PeepSoAddPostGuard::pinOnly(
                [], // an edit drives nothing through the request
                static function () use ($groupId, $data): bool {
                    if (!class_exists('PeepSoGroup')) {
                        return false;
                    }
                    $group = new \PeepSoGroup($groupId);
                    // PeepSo leaves the id empty when it can't find the group, and
                    // update() would then write to whatever post WordPress has at hand.
                    if ((int) $group->get('id') !== $groupId) {
                        return false;
                    }
                    if (isset($data['privacy'])) {
                        $group->update(['privacy' => $data['privacy']]);
                    }
                    if (isset($data['name']) || isset($data['description'])) {
                        self::storeText($groupId, $data['name'] ?? null, $data['description'] ?? null);
                    }
                    return true;
                }
            );
        } catch (\Throwable $error) {
            \BCC\Core\Log\Logger::error('[bcc-core] group edit threw', ['group_id' => $groupId, 'error' => $error->getMessage()]);
            return true; // a write may have come first
        }
    }

    /**
     * Store the name and/or description (null = leave it), and nothing else of
     * the post. wp_update_post() can't do that: it stores every field again as
     * it read them. The announcements afterwards are those WordPress itself
     * makes when it writes one field (wp_publish_post()); listeners need them,
     * for example to find the new name in the search.
     */
    private static function storeText(int $groupId, ?string $name, ?string $description): void
    {
        $before  = get_post($groupId);
        $written = \BCC\Core\Repositories\PeepSoGroupMembershipWriteRepository::updateGroupText($groupId, $name, $description);
        clean_post_cache($groupId);
        $post = get_post($groupId);
        if ($written !== 1 || !$post instanceof \WP_Post) {
            \BCC\Core\Log\Logger::error('[bcc-core] group text was not stored', ['group_id' => $groupId]);
            return;
        }

        do_action('edit_post_' . $post->post_type, $groupId, $post);
        do_action('edit_post', $groupId, $post);
        do_action('save_post_' . $post->post_type, $groupId, $post, true);
        do_action('save_post', $groupId, $post, true);
        do_action('wp_insert_post', $groupId, $post, true);
        wp_after_insert_post($post, true, $before);
    }

    /**
     * Remove a community's cover picture. The file is deleted for good; DONE
     * means that both the file and its address are gone.
     *
     * ⚠ PeepSo also published a photo post when the cover was set, with its
     * own copy of the picture. This does not touch that post.
     *
     * @return array{outcome: self::OUTCOME_*|self::UNCHANGED|self::UNCONFIRMED, reason: self::REASON_*|null}
     */
    public static function removeGroupCover(int $groupId): array
    {
        if ($groupId <= 0) {
            return ['outcome' => self::OUTCOME_REFUSED, 'reason' => self::REASON_BAD_VALUE];
        }

        return self::withOwnerLock($groupId, static function () use ($groupId): array {
            $stop = self::editStop($groupId, \BCC\Core\Repositories\PeepSoGroupPrivacy::privacyForGroup($groupId));
            if ($stop !== null || !class_exists('PeepSoGroup')) {
                return $stop ?? ['outcome' => self::OUTCOME_UNAVAILABLE, 'reason' => null];
            }
            $group = new \PeepSoGroup($groupId);
            $dir   = (string) $group->get_image_dir();
            $has   = self::hasCover($groupId, $dir);
            if ($has === null) {
                return ['outcome' => self::OUTCOME_UNAVAILABLE, 'reason' => null];
            }
            if (!$has) {
                return ['outcome' => self::UNCHANGED, 'reason' => null];
            }
            try {
                $group->delete_cover_photo();
            } catch (\Throwable $error) {
                \BCC\Core\Log\Logger::error('[bcc-core] group cover removal threw', ['group_id' => $groupId, 'error' => $error->getMessage()]);
            }

            // Its return value only says that there was a file.
            if (self::hasCover($groupId, $dir) !== false) {
                \BCC\Core\Log\Logger::error('[bcc-core] group cover removal could not be confirmed', ['group_id' => $groupId]);
                return ['outcome' => self::UNCONFIRMED, 'reason' => null];
            }

            return ['outcome' => self::OUTCOME_DONE, 'reason' => null];
        }, ['outcome' => self::OUTCOME_UNAVAILABLE, 'reason' => null]);
    }

    /**
     * Make someone a helper (`member_manager`, shown as "Moderator") or an
     * ordinary member (`member`). PeepSo's own `member_moderator` can be set to
     * either, and is never given. No action fires: PeepSo has no listener for a
     * role change.
     *
     * @return array{outcome: self::OUTCOME_*|self::UNCHANGED, reason: self::REASON_*|null, from: string|null, to: string|null}
     *         from = the state before (null = unknown or no row), to = the new state when DONE
     */
    public static function setMemberRole(int $userId, int $groupId, string $role): array
    {
        if (!in_array($role, ['member', 'member_manager'], true)) {
            return self::moved(self::OUTCOME_REFUSED, self::REASON_BAD_VALUE);
        }

        return self::withMemberLock($groupId, $userId, static function () use ($userId, $groupId, $role): array {
            [$stop, $from] = self::staffPrecheck($userId, $groupId, 'role change');
            if ($stop !== null) {
                return $stop;
            }
            if ($from === 'banned') {
                return self::moved(self::OUTCOME_REFUSED, self::REASON_BANNED, $from);
            }
            if ($from === 'member_readonly') {
                return self::moved(self::OUTCOME_REFUSED, self::REASON_READ_ONLY, $from);
            }
            if ($from === null || !str_starts_with($from, 'member')) {
                return self::moved(self::OUTCOME_REFUSED, self::REASON_NOT_A_MEMBER, $from);
            }

            $affected = \BCC\Core\Repositories\PeepSoGroupMembershipWriteRepository::changeRole($userId, $groupId, $role);
            if ($affected === false) {
                self::logWriteFailure('role change', $userId, $groupId);
                return self::moved(self::OUTCOME_UNAVAILABLE, null, $from);
            }
            if ($affected !== 1) {
                return self::moved($from === $role ? self::UNCHANGED : self::OUTCOME_CONFLICT, null, $from);
            }

            return self::moved(self::OUTCOME_DONE, null, $from, $role);
        }, self::moved(self::OUTCOME_UNAVAILABLE));
    }

    /**
     * Ban a member, a helper, or someone with an open request or invitation.
     * The row stays, as `banned`, and join(), leave(), requestJoin() and
     * invite() respect it. Someone without a row can't be banned; they can be
     * as soon as they ask or join (again).
     *
     * @return array{outcome: self::OUTCOME_*|self::UNCHANGED, reason: self::REASON_*|null, from: string|null, to: string|null}
     *         as setMemberRole()
     */
    public static function ban(int $userId, int $groupId): array
    {
        return self::withMemberLock($groupId, $userId, static function () use ($userId, $groupId): array {
            [$stop, $from] = self::staffPrecheck($userId, $groupId, 'ban');
            if ($stop !== null) {
                return $stop;
            }
            if ($from === null || $from === 'block_invites') {
                return self::moved(self::OUTCOME_REFUSED, self::REASON_NOT_A_MEMBER, $from);
            }

            // Also for a `banned` row: a second, active row may lie beside it.
            $affected = \BCC\Core\Repositories\PeepSoGroupMembershipWriteRepository::ban($userId, $groupId);
            if ($affected === false) {
                self::logWriteFailure('ban', $userId, $groupId);
                return self::moved(self::OUTCOME_UNAVAILABLE, null, $from);
            }
            if ($affected !== 1) {
                return self::moved($from === 'banned' ? self::UNCHANGED : self::OUTCOME_CONFLICT, null, $from);
            }

            // As PeepSo's own ban does: refresh the count, then the action,
            // whose listener deletes the "joined" posts.
            self::refreshMemberCount($groupId);
            do_action('peepso_action_group_user_delete', $groupId, $userId);

            return self::moved(self::OUTCOME_DONE, null, $from, 'banned');
        }, self::moved(self::OUTCOME_UNAVAILABLE));
    }

    /**
     * Lift a ban: the ban row is deleted. The person is NOT made a member
     * again (PeepSo's own unban does that); they join or ask like anyone else.
     * UNCHANGED when there is no ban. A ban beside an owner's row is for a
     * person to look at, so the owner is refused here too.
     *
     * @return array{outcome: self::OUTCOME_*|self::UNCHANGED, reason: self::REASON_*|null, from: string|null, to: string|null}
     *         from = the state before; to is always null: no ban, membership or
     *         request is left (a row that only blocks invitations stays)
     */
    public static function liftBan(int $userId, int $groupId): array
    {
        return self::withMemberLock($groupId, $userId, static function () use ($userId, $groupId): array {
            [$stop, $from] = self::staffPrecheck($userId, $groupId, 'lift ban');
            if ($stop !== null) {
                return $stop;
            }
            if ($from !== 'banned') {
                return self::moved(self::UNCHANGED, null, $from);
            }

            // PeepSo has no unique (user, group) index. An active row beside
            // the ban would make the person a member again the moment the ban
            // goes, so it goes with it.
            $beside = \BCC\Core\Repositories\PeepSoGroupMembershipWriteRepository::ban($userId, $groupId);
            $lifted = $beside === false ? false : \BCC\Core\Repositories\PeepSoGroupMembershipWriteRepository::deleteBan($userId, $groupId);
            if ($beside === 1) {
                self::refreshMemberCount($groupId);
            }
            if ($lifted === false) {
                self::logWriteFailure('lift ban', $userId, $groupId);
                return self::moved(self::OUTCOME_UNAVAILABLE, null, $from);
            }

            return self::moved($lifted === 1 ? self::OUTCOME_DONE : self::OUTCOME_CONFLICT, null, $from);
        }, self::moved(self::OUTCOME_UNAVAILABLE));
    }

    /**
     * pendingPrecheck() for doors that handle a ban themselves: a banned row
     * is a state here, not a stop.
     *
     * @return array{0: self::OUTCOME_*|null, 1: string|null}
     */
    private static function bannedPrecheck(int $userId, int $groupId, string $op): array
    {
        [$stop, $status] = self::pendingPrecheck($userId, $groupId, $op);

        return $stop === self::OUTCOME_REFUSED ? [null, 'banned'] : [$stop, $status];
    }

    /**
     * bannedPrecheck(), the community is an ordinary one, and the person is not
     * the owner on either book. Read from both, because a ban outranks an owner
     * row in the status read.
     *
     * @return array{0: array{outcome: self::OUTCOME_*|self::UNCHANGED, reason: self::REASON_*|null, from: string|null, to: string|null}|null, 1: string|null}
     */
    private static function staffPrecheck(int $userId, int $groupId, string $op): array
    {
        if ($userId <= 0 || $groupId <= 0) {
            return [self::moved(self::OUTCOME_REFUSED, self::REASON_BAD_VALUE), null];
        }
        [$stop, $status] = self::bannedPrecheck($userId, $groupId, $op);
        if ($stop !== null) {
            return [self::moved($stop), null];
        }
        $owners = \BCC\Core\Repositories\PeepSoGroupRepository::ownersOrUnknown([$groupId]);
        if ($owners === null) {
            return [self::moved(self::OUTCOME_UNAVAILABLE), null];
        }
        if (!isset($owners[$groupId])) {
            return [self::moved(self::OUTCOME_REFUSED, self::REASON_NO_GROUP), null];
        }
        $kind = self::kindStop($groupId);
        if ($kind !== null) {
            return [self::moved($kind['outcome'], $kind['reason']), null];
        }
        ['owner_id' => $pointer, 'living_rows' => $living, 'gone_rows' => $gone] = $owners[$groupId];
        if (in_array($userId, [$pointer, ...$living, ...$gone], true)) {
            return [self::moved(self::OUTCOME_REFUSED, self::REASON_OWNER, $status), null];
        }

        return [null, $status];
    }

    /**
     * Why this community can't be edited, or null when it can. PeepSo itself
     * must be able to load it: it doesn't find one in the trash.
     *
     * @param int|null $privacy as read under the owner lock; null = it could not be read
     * @return array{outcome: self::OUTCOME_*, reason: self::REASON_*|null}|null
     */
    private static function editStop(int $groupId, ?int $privacy): ?array
    {
        if (!class_exists('PeepSoGroup')) {
            \BCC\Core\Log\Logger::warning('[bcc-core] PeepSo not loaded — degraded path in ' . __METHOD__);
            return ['outcome' => self::OUTCOME_UNAVAILABLE, 'reason' => null];
        }
        $owners = \BCC\Core\Repositories\PeepSoGroupRepository::ownersOrUnknown([$groupId]);
        if ($owners === null) {
            return ['outcome' => self::OUTCOME_UNAVAILABLE, 'reason' => null];
        }
        if (!isset($owners[$groupId]) || (int) (new \PeepSoGroup($groupId))->get('id') !== $groupId) {
            return ['outcome' => self::OUTCOME_REFUSED, 'reason' => self::REASON_NO_GROUP];
        }

        if ($privacy === null) {
            return ['outcome' => self::OUTCOME_UNAVAILABLE, 'reason' => null];
        }

        return $privacy === \BCC\Core\Repositories\PeepSoGroupPrivacy::SECRET
            ? ['outcome' => self::OUTCOME_REFUSED, 'reason' => self::REASON_SECRET]
            : self::kindStop($groupId);
    }

    /**
     * Null for an ordinary community: one without a kind. Any other value
     * stops, known here or not.
     *
     * @return array{outcome: self::OUTCOME_*, reason: self::REASON_*|null}|null
     */
    private static function kindStop(int $groupId): ?array
    {
        $kinds = \BCC\Core\Repositories\PostMetaRepository::valuesOrUnknown([$groupId], [self::META_KIND]);
        if ($kinds === null) {
            return ['outcome' => self::OUTCOME_UNAVAILABLE, 'reason' => null];
        }

        return array_filter($kinds[$groupId][self::META_KIND] ?? [], static fn (string $kind): bool => $kind !== '') === []
            ? null
            : ['outcome' => self::OUTCOME_REFUSED, 'reason' => self::REASON_NOT_ORDINARY];
    }

    /**
     * What is stored now, past the object cache. Null when it can't be read.
     *
     * @phpstan-impure
     * @return array{name: string, description: string, privacy: int}|null
     */
    private static function storedGroup(int $groupId): ?array
    {
        clean_post_cache($groupId);
        $post    = get_post($groupId);
        $privacy = \BCC\Core\Repositories\PeepSoGroupPrivacy::privacyForGroup($groupId);
        if (!$post instanceof \WP_Post || $privacy === null) {
            return null;
        }

        return ['name' => $post->post_title, 'description' => $post->post_content, 'privacy' => $privacy];
    }

    /** What wp_update_post() would store for this text. Its save filters expect slashes. */
    private static function asStored(string $field, string $text, int $groupId): string
    {
        return (string) wp_unslash(sanitize_post_field($field, wp_slash($text), $groupId, 'db'));
    }

    /**
     * Is there a cover address, or a cover file? Null when it can't be read.
     *
     * @phpstan-impure
     */
    private static function hasCover(int $groupId, string $dir): ?bool
    {
        $meta = \BCC\Core\Repositories\PostMetaRepository::valuesOrUnknown([$groupId], ['group_cover_photo', 'peepso_group_cover_hash']);
        if ($meta === null) {
            return null;
        }
        $meta = $meta[$groupId] ?? [];

        return array_filter($meta['group_cover_photo'] ?? [], static fn (string $url): bool => $url !== '') !== []
            || file_exists($dir . ($meta['peepso_group_cover_hash'][0] ?? '') . '-cover.jpg');
    }

    private static function refreshMemberCount(int $groupId): void
    {
        if (class_exists('PeepSoGroupUsers')) {
            (new \PeepSoGroupUsers($groupId))->update_members_count();
        }
    }

    /**
     * @param self::OUTCOME_*|self::UNCHANGED|self::UNCONFIRMED $outcome
     * @param self::REASON_*|null                               $reason
     * @param list<'name'|'description'|'privacy'>              $changed
     * @return array{outcome: self::OUTCOME_*|self::UNCHANGED|self::UNCONFIRMED, reason: self::REASON_*|null, changed: list<'name'|'description'|'privacy'>, privacy_from: int|null}
     */
    private static function edited(string $outcome, ?string $reason = null, array $changed = [], ?int $privacyFrom = null): array
    {
        return ['outcome' => $outcome, 'reason' => $reason, 'changed' => $changed, 'privacy_from' => $privacyFrom];
    }

    /**
     * @param self::OUTCOME_*|self::UNCHANGED $outcome
     * @param self::REASON_*|null             $reason
     * @return array{outcome: self::OUTCOME_*|self::UNCHANGED, reason: self::REASON_*|null, from: string|null, to: string|null}
     */
    private static function moved(string $outcome, ?string $reason = null, ?string $from = null, ?string $to = null): array
    {
        return ['outcome' => $outcome, 'reason' => $reason, 'from' => $from, 'to' => $to];
    }

    /**
     * @param self::OUTCOME_* $outcome
     * @param list<int>       $removed
     * @return array{outcome: self::OUTCOME_*, removed: list<int>}
     */
    private static function appointed(string $outcome, array $removed = []): array
    {
        return ['outcome' => $outcome, 'removed' => $removed];
    }
}
