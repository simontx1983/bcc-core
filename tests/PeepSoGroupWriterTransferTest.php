<?php

declare(strict_types=1);

namespace BCC\Core\PeepSo\Tests;

use BCC\Core\PeepSo\PeepSoGroupWriter as Writer;
use BCC\Core\Repositories\PeepSoGroupMembershipWriteRepository as MembershipWrites;
use BCC\Core\Tests\Stubs\PdoWpdb;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * Rank Phase 7 (§21.2): handing a community to another member, on the real statements (SQLite).
 *
 * The order of the writes (receiver, owner field, old owner, then both actions), the checks before
 * them, the locks and their order, and what stands when something else changes at that moment.
 * BCC's own rules (capability, limit, waiting time) live in bcc-trust and are tested there.
 */
#[RequiresPhpExtension('pdo_sqlite')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class PeepSoGroupWriterTransferTest extends TestCase
{
    private const GROUP    = 40;
    private const OTHER    = 41;
    private const OWNER    = 70;
    private const RECEIVER = 7;

    private const LOCKS = [
        '+bcc_group_owner_40', '+bcc_group_member_40_7', '+bcc_group_member_40_70',
        '-bcc_group_member_40_70', '-bcc_group_member_40_7', '-bcc_group_owner_40',
    ];

    private PDO $pdo;
    private PdoWpdb $db;

    protected function setUp(): void
    {
        require_once __DIR__ . '/Stubs/group-owner-stubs.php';
        $GLOBALS['__go'] = ['busy' => [], 'locks' => [], 'suspended' => [], 'default_suspension' => false, 'pointer_ok' => true, 'counted' => [], 'cleaned' => [], 'actions' => []];

        $this->pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->pdo->exec('CREATE TABLE t_users (ID INTEGER)');
        $this->pdo->exec('CREATE TABLE t_posts (ID INTEGER, post_author INTEGER, post_type TEXT, post_status TEXT)');
        $this->pdo->exec('CREATE TABLE t_postmeta (meta_id INTEGER PRIMARY KEY, post_id INTEGER, meta_key TEXT, meta_value TEXT)');
        $this->pdo->exec('CREATE TABLE t_peepso_group_members (gm_id INTEGER PRIMARY KEY, gm_user_id INTEGER, gm_group_id INTEGER, gm_user_status TEXT)');
        $this->pdo->exec('INSERT INTO t_users VALUES (7), (8), (70)');
        foreach ([self::GROUP, self::OTHER] as $group) {
            $this->pdo->exec("INSERT INTO t_posts VALUES ({$group}, 70, 'peepso-group', 'publish')");
            $this->row(self::OWNER, 'member_owner', $group);
            $this->row(self::RECEIVER, 'member', $group);
            $this->row(8, 'member', $group);
        }
        $this->db        = new PdoWpdb($this->pdo, 't_');
        $GLOBALS['wpdb'] = $this->db;
    }

    // ── The transfer ─────────────────────────────────────────────────────

    /** @return array<string, array{string}> */
    public static function active(): array
    {
        return ['a member' => ['member'], 'a helper' => ['member_manager'], 'a moderator' => ['member_moderator'], 'a read-only member' => ['member_readonly']];
    }

    #[DataProvider('active')]
    public function testTheReceiverBecomesTheOwnerAndTheOldOwnerAHelper(string $role): void
    {
        $this->state(self::RECEIVER, $role);
        $other = $this->rows(self::OTHER);

        self::assertTrue($this->transfer());

        self::assertSame([70 => ['member_manager'], 7 => ['member_owner'], 8 => ['member']], $this->rows());
        self::assertSame(self::RECEIVER, $this->pointer());
        self::assertSame($other, $this->rows(self::OTHER));
        self::assertSame(self::OWNER, $this->pointer(self::OTHER));

        self::assertSame(['receiver', 'field', 'old owner'], $this->order());
        self::assertSame([self::GROUP], $GLOBALS['__go']['counted']);
        self::assertSame([self::GROUP], $GLOBALS['__go']['cleaned'], 'the owner field is written on a fresh copy of the post');
        self::assertSame([
            ['peepso_action_group_user_role_change_manager', self::GROUP, self::OWNER],
            ['peepso_action_group_user_role_change_owner', self::GROUP, self::RECEIVER],
        ], $GLOBALS['__go']['actions']);
        self::assertSame(self::LOCKS, $GLOBALS['__go']['locks']);

        self::assertFalse($this->transfer(), 'and not a second time');
    }

    /** Only the staff doors stop at a secret community. A member's own handover doesn't look at the privacy. */
    public function testASecretCommunityCanBeHandedOver(): void
    {
        $this->pdo->exec("INSERT INTO t_postmeta (post_id, meta_key, meta_value) VALUES (40, 'peepso_group_privacy', '2')");
        self::assertTrue($this->transfer());
        self::assertSame(self::RECEIVER, $this->pointer());
        self::assertSame([], preg_grep('/peepso_group_privacy/', $this->db->log));
    }

    /** The community first, then the two people, lowest number first, whoever gives and whoever receives. */
    public function testTheLocksHaveOneOrderInBothDirections(): void
    {
        self::assertTrue(Writer::transferOwnership(self::GROUP, self::OWNER, self::RECEIVER));
        $GLOBALS['__go']['locks'] = [];
        self::assertTrue(Writer::transferOwnership(self::GROUP, self::RECEIVER, self::OWNER));
        self::assertSame(self::LOCKS, $GLOBALS['__go']['locks']);
    }

    /** @return array<string, array{string}> */
    public static function lockKeys(): array
    {
        return ['the community' => ['bcc_group_owner_40'], 'the receiver' => ['bcc_group_member_40_7'], 'the owner' => ['bcc_group_member_40_70']];
    }

    #[DataProvider('lockKeys')]
    public function testABusyLockWritesNothing(string $key): void
    {
        $GLOBALS['__go']['busy'] = [$key];
        $this->refused();
        self::assertSame([], $this->db->log, 'not even a read');
        self::assertCount(substr_count(implode($GLOBALS['__go']['locks']), '+'), preg_grep('/^-/', $GLOBALS['__go']['locks']) ?: [], 'what was taken is given back');
    }

    // ── The checks ───────────────────────────────────────────────────────

    /** @return array<string, array{int, int, int}> */
    public static function badIds(): array
    {
        return ['no group' => [0, 70, 7], 'no giver' => [40, -1, 7], 'no receiver' => [40, 70, 0], 'to oneself' => [40, 70, 70]];
    }

    #[DataProvider('badIds')]
    public function testBadNumbersAreRefusedBeforeAnyRead(int $group, int $from, int $to): void
    {
        self::assertFalse(Writer::transferOwnership($group, $from, $to));
        self::assertSame([], $this->db->log);
        self::assertSame([], $GLOBALS['__go']['locks']);
    }

    /** @return array<string, array{string}> */
    public static function preconditions(): array
    {
        return [
            'no such group'                  => ["UPDATE t_posts SET post_type = 'post' WHERE ID = 40"],
            'a group in the trash'           => ["UPDATE t_posts SET post_status = 'trash' WHERE ID = 40"],
            'the field names somebody else'  => ['UPDATE t_posts SET post_author = 8 WHERE ID = 40'],
            'the field names nobody'         => ['UPDATE t_posts SET post_author = 0 WHERE ID = 40'],
            'the giver has no owner row'     => ["UPDATE t_peepso_group_members SET gm_user_status = 'member_manager' WHERE gm_user_id = 70 AND gm_group_id = 40"],
            'the receiver has no row'        => ['DELETE FROM t_peepso_group_members WHERE gm_user_id = 7 AND gm_group_id = 40'],
            'the receiver asked to join'     => ["UPDATE t_peepso_group_members SET gm_user_status = 'pending_admin' WHERE gm_user_id = 7 AND gm_group_id = 40"],
            'the receiver is banned'         => ["UPDATE t_peepso_group_members SET gm_user_status = 'banned' WHERE gm_user_id = 7 AND gm_group_id = 40"],
            'a ban beside the membership'    => ["INSERT INTO t_peepso_group_members (gm_user_id, gm_group_id, gm_user_status) VALUES (7, 40, 'banned')"],
            'the receiver blocks invitations' => ["UPDATE t_peepso_group_members SET gm_user_status = 'block_invites' WHERE gm_user_id = 7 AND gm_group_id = 40"],
            'the receiver has an owner row'  => ["UPDATE t_peepso_group_members SET gm_user_status = 'member_owner' WHERE gm_user_id = 7 AND gm_group_id = 40"],
            'the receiver has no account'    => ['DELETE FROM t_users WHERE ID = 7'],
        ];
    }

    #[DataProvider('preconditions')]
    public function testNothingIsWrittenWhenACheckFails(string $change): void
    {
        $this->pdo->exec($change);
        $this->refused();
    }

    /** @return array<string, array{string}> */
    public static function reads(): array
    {
        return ['the owner field' => ['/^SELECT p\.ID AS id/'], 'the owner rows' => ['/^SELECT DISTINCT/'], 'a status' => ['/^SELECT gm_user_status/'], 'the status of the receiver' => ['/^SELECT gm_user_status .* gm_user_id = 7 /']];
    }

    #[DataProvider('reads')]
    public function testWhatCannotBeReadIsNotTransferred(string $failOn): void
    {
        $this->db->failOn = $failOn;
        $this->refused();
    }

    // ── What changes, or fails, in between ───────────────────────────────

    /** PeepSo's own screens take no lock. A ban that lands there after the check stays. */
    public function testABanBetweenTheCheckAndTheWriteStays(): void
    {
        $this->during('/^UPDATE t_peepso/', fn () => $this->state(self::RECEIVER, 'banned'));

        self::assertFalse($this->transfer());

        self::assertSame([70 => ['member_owner'], 7 => ['banned'], 8 => ['member']], $this->rows());
        self::assertSame(self::OWNER, $this->pointer());
        self::assertSame([], $GLOBALS['__go']['actions']);
    }

    /** The old owner's row that is no owner row any more is left as it is. */
    public function testABanOfTheOldOwnerMeanwhileStays(): void
    {
        $this->during("/SET gm_user_status = 'member_manager'/", fn () => $this->state(self::OWNER, 'banned'));

        self::assertTrue($this->transfer());

        self::assertSame([70 => ['banned'], 7 => ['member_owner'], 8 => ['member']], $this->rows());
    }

    public function testAFailedPromotionStopsBeforeTheOwnerField(): void
    {
        $this->db->failOn = "/SET gm_user_status = 'member_owner'/";
        self::assertFalse($this->transfer());
        self::assertSame(self::OWNER, $this->pointer());
        self::assertSame([70 => ['member_owner'], 7 => ['member'], 8 => ['member']], $this->rows());
    }

    /** PeepSo's update() says nothing about a write that failed; the owner field is read again. */
    public function testAnOwnerFieldThatDidNotMoveStopsBeforeTheOldOwner(): void
    {
        $GLOBALS['__go']['pointer_ok'] = false;

        self::assertFalse($this->transfer());

        self::assertSame([70 => ['member_owner'], 7 => ['member_owner'], 8 => ['member']], $this->rows());
        self::assertSame([], $GLOBALS['__go']['actions']);
        self::assertSame(self::LOCKS, $GLOBALS['__go']['locks']);
    }

    public function testAFailedDemotionIsNotASuccess(): void
    {
        $this->db->failOn = "/SET gm_user_status = 'member_manager'/";
        self::assertFalse($this->transfer());
        self::assertSame(self::RECEIVER, $this->pointer());
        self::assertSame([], $GLOBALS['__go']['actions']);
    }

    public function testOnlyAnOwnerRowIsDemoted(): void
    {
        foreach (['member', 'banned', 'member_readonly', 'pending_admin'] as $state) {
            $this->state(self::RECEIVER, $state);
            self::assertSame(0, MembershipWrites::demoteOwner(self::RECEIVER, self::GROUP));
        }
        self::assertFalse(MembershipWrites::demoteOwner(0, self::GROUP));
    }

    // ── Helpers ──────────────────────────────────────────────────────────

    private function transfer(): bool
    {
        return Writer::transferOwnership(self::GROUP, self::OWNER, self::RECEIVER);
    }

    private function refused(): void
    {
        $before = [$this->rows(), $this->pointer()];
        self::assertFalse($this->transfer());
        // For the account that is gone it is the statement itself that finds nobody.
        self::assertSame($before, [$this->rows(), $this->pointer()]);
        self::assertSame([], $GLOBALS['__go']['actions']);
        self::assertSame([], $GLOBALS['__go']['counted']);
    }

    /** @return list<string> the three writes, in the order the database saw them */
    private function order(): array
    {
        $names = [];
        foreach (preg_grep('/^UPDATE/', $this->db->log) ?: [] as $sql) {
            $names[] = match (true) {
                str_contains($sql, 'post_author')      => 'field',
                str_contains($sql, "= 'member_owner' WHERE") => 'receiver',
                default                                => 'old owner',
            };
        }

        return $names;
    }

    private function during(string $pattern, \Closure $change): void
    {
        $this->db->beforeQuery = function (string $sql) use ($pattern, $change): void {
            if (preg_match($pattern, $sql) === 1) {
                $this->db->beforeQuery = null;
                $change();
            }
        };
    }

    private function row(int $user, string $state, int $group): void
    {
        $this->pdo->exec("INSERT INTO t_peepso_group_members (gm_user_id, gm_group_id, gm_user_status) VALUES ({$user}, {$group}, '{$state}')");
    }

    private function state(int $user, string $state): void
    {
        $this->pdo->exec("UPDATE t_peepso_group_members SET gm_user_status = '{$state}' WHERE gm_user_id = {$user} AND gm_group_id = 40");
    }

    /** @return array<int, list<string>> */
    private function rows(int $group = self::GROUP): array
    {
        $rows = [];
        foreach ($this->pdo->query("SELECT gm_user_id, gm_user_status FROM t_peepso_group_members WHERE gm_group_id = {$group} ORDER BY gm_id") as $row) {
            $rows[(int) $row[0]][] = (string) $row[1];
        }

        return $rows;
    }

    private function pointer(int $group = self::GROUP): int
    {
        return (int) $this->pdo->query("SELECT post_author FROM t_posts WHERE ID = {$group}")->fetchColumn();
    }
}
