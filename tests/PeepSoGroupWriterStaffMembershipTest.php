<?php

declare(strict_types=1);

namespace BCC\Core\Tests;

use BCC\Core\PeepSo\PeepSoGroupWriter as Writer;
use BCC\Core\Repositories\PeepSoGroupMembershipWriteRepository as MembershipWrites;
use BCC\Core\Tests\Stubs\PdoWpdb;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * The staff doors on a person's row (role, ban, lift a ban), on their real SQL: SQLite by default,
 * MySQL or MariaDB when BCC_TEST_DB_PORT is set. Same stubs as PeepSoGroupWriterAppointOwnerTest.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class PeepSoGroupWriterStaffMembershipTest extends TestCase
{
    private const GROUP  = 40;
    private const OTHER  = 41;
    private const PERSON = 7;
    private const OWNER  = 70;

    private const LOCKS    = ['+bcc_group_member_40_7', '-bcc_group_member_40_7'];
    private const BAN_HOOK = ['peepso_action_group_user_delete', self::GROUP, self::PERSON];

    private const ACTIVE  = ['member', 'member_readonly', 'member_moderator', 'member_manager'];
    private const PENDING = ['pending_admin', 'pending_user'];

    private ?PDO $pdo = null;
    private PdoWpdb $db;
    private string $prefix = '';

    protected function setUp(): void
    {
        require_once __DIR__ . '/Stubs/group-owner-stubs.php';
        $GLOBALS['__go'] = ['busy' => [], 'locks' => [], 'suspended' => [], 'default_suspension' => false, 'pointer_ok' => true, 'counted' => [], 'cleaned' => [], 'actions' => []];

        $this->pdo    = $this->connect();
        $this->prefix = 'gs' . bin2hex(random_bytes(3)) . '_';
        $this->pdo->exec("CREATE TABLE {$this->prefix}users (ID BIGINT)");
        $this->pdo->exec("CREATE TABLE {$this->prefix}posts (ID BIGINT, post_author BIGINT, post_type VARCHAR(20), post_status VARCHAR(20))");
        $this->pdo->exec("CREATE TABLE {$this->prefix}peepso_group_members (gm_id BIGINT, gm_user_id BIGINT, gm_group_id BIGINT, gm_user_status VARCHAR(20))");
        $this->pdo->exec("CREATE TABLE {$this->prefix}postmeta (meta_id BIGINT, post_id BIGINT, meta_key VARCHAR(255), meta_value TEXT)");
        $this->db        = new PdoWpdb($this->pdo, $this->prefix);
        $GLOBALS['wpdb'] = $this->db;

        $this->pdo->exec("INSERT INTO {$this->prefix}users (ID) VALUES (7), (8), (70)");
        foreach ([self::GROUP, self::OTHER] as $group) {
            $this->pdo->exec("INSERT INTO {$this->prefix}posts (ID, post_author, post_type, post_status) VALUES ({$group}, 70, 'peepso-group', 'publish')");
            $this->row(self::OWNER, 'member_owner', $group);
            $this->row(8, 'member', $group);
            $this->row(8, 'banned', $group);
        }
    }

    protected function tearDown(): void
    {
        foreach (['users', 'posts', 'postmeta', 'peepso_group_members'] as $table) {
            $this->pdo?->exec("DROP TABLE IF EXISTS {$this->prefix}{$table}");
        }
        $this->pdo = null;
    }

    // ── Roles ────────────────────────────────────────────────────────────

    /** @return array<string, array{string, string}> */
    public static function roleChanges(): array
    {
        return [
            'a member becomes a helper'    => ['member', 'member_manager'],
            'a helper becomes a member'    => ['member_manager', 'member'],
            'a moderator becomes a helper' => ['member_moderator', 'member_manager'],
            'a moderator becomes a member' => ['member_moderator', 'member'],
        ];
    }

    #[DataProvider('roleChanges')]
    public function testTheRoleChanges(string $from, string $to): void
    {
        $this->row(self::PERSON, $from);
        $this->row(self::PERSON, $from, self::OTHER);
        $others = $this->others();

        self::assertSame($this->answer('done', null, $from, $to), Writer::setMemberRole(self::PERSON, self::GROUP, $to));

        self::assertSame([$to], $this->person());
        self::assertSame($others, $this->others(), 'nobody else, and no other community');
        self::assertSame([], $GLOBALS['__go']['actions']);
        self::assertSame(self::LOCKS, $GLOBALS['__go']['locks']);

        self::assertSame($this->answer('unchanged', null, $to), Writer::setMemberRole(self::PERSON, self::GROUP, $to));
        self::assertSame([$to], $this->person());
    }

    /** A pair can have two rows. A helper's row left behind would keep its powers. */
    public function testARoleChangeReachesEveryRowOfThePair(): void
    {
        $this->row(self::PERSON, 'member');
        $this->row(self::PERSON, 'member_manager');

        self::assertSame('done', Writer::setMemberRole(self::PERSON, self::GROUP, 'member')['outcome']);
        self::assertSame(['member', 'member'], $this->person());
    }

    /** Whoever may only read keeps that, also in a row beside a helper's. */
    public function testAReadOnlyRowNeverBecomesAnother(): void
    {
        $this->row(self::PERSON, 'member_manager');
        $this->row(self::PERSON, 'member_readonly');

        self::assertSame('done', Writer::setMemberRole(self::PERSON, self::GROUP, 'member')['outcome']);
        self::assertSame(['member', 'member_readonly'], $this->person());
    }

    /** @return array<string, array{string|null, string}> */
    public static function noRole(): array
    {
        return [
            'no row'             => [null, 'not_a_member'],
            'a request'          => ['pending_admin', 'not_a_member'],
            'an invitation'      => ['pending_user', 'not_a_member'],
            'blocks invitations' => ['block_invites', 'not_a_member'],
            'banned'             => ['banned', 'is_banned'],
            'may only read'      => ['member_readonly', 'is_read_only'],
        ];
    }

    #[DataProvider('noRole')]
    public function testOnlyMembersAndHelpersGetARole(?string $state, string $reason): void
    {
        if ($state !== null) {
            $this->row(self::PERSON, $state);
        }
        foreach (['member', 'member_manager'] as $role) {
            $this->nothingWritten($this->answer('refused', $reason, $state), static fn (): array => Writer::setMemberRole(self::PERSON, self::GROUP, $role));
        }
    }

    public function testNoOtherRoleIsGiven(): void
    {
        $this->row(self::PERSON, 'member');
        foreach (['member_owner', 'member_moderator', 'member_readonly', 'banned', 'pending_admin', 'delete', ''] as $role) {
            $this->nothingWritten($this->answer('refused', 'bad_value'), static fn (): array => Writer::setMemberRole(self::PERSON, self::GROUP, $role));
        }
    }

    // ── The ban ──────────────────────────────────────────────────────────

    /** @return array<string, array{string}> */
    public static function bannable(): array
    {
        $states = [...self::ACTIVE, ...self::PENDING];

        return array_combine($states, array_map(static fn (string $state): array => [$state], $states));
    }

    #[DataProvider('bannable')]
    public function testABanReplacesTheRow(string $from): void
    {
        $this->row(self::PERSON, $from);
        $this->row(self::PERSON, $from, self::OTHER);
        $others = $this->others();

        self::assertSame($this->answer('done', null, $from, 'banned'), Writer::ban(self::PERSON, self::GROUP));

        self::assertSame(['banned'], $this->person());
        self::assertSame($others, $this->others());
        self::assertSame([self::GROUP], $GLOBALS['__go']['counted']);
        self::assertSame([self::BAN_HOOK], $GLOBALS['__go']['actions']);
        self::assertSame(self::LOCKS, $GLOBALS['__go']['locks']);
        self::assertSame('refused', Writer::requestJoin(self::PERSON, self::GROUP), 'and the way back is closed');

        self::assertSame($this->answer('unchanged', null, 'banned'), Writer::ban(self::PERSON, self::GROUP));
        self::assertCount(1, $GLOBALS['__go']['counted']);
        self::assertCount(1, $GLOBALS['__go']['actions'], 'a second ban is not announced');
    }

    public function testABanReachesEveryRowOfThePair(): void
    {
        $this->row(self::PERSON, 'member');
        $this->row(self::PERSON, 'member_manager');
        self::assertSame('done', Writer::ban(self::PERSON, self::GROUP)['outcome']);
        self::assertSame(['banned', 'banned'], $this->person());

        $this->row(self::PERSON, 'member');
        self::assertSame($this->answer('done', null, 'banned', 'banned'), Writer::ban(self::PERSON, self::GROUP), 'a membership beside the ban goes too');
        self::assertSame(['banned', 'banned', 'banned'], $this->person());
    }

    /** @return array<string, array{string|null}> */
    public static function notBannable(): array
    {
        return ['no row' => [null], 'blocks invitations' => ['block_invites']];
    }

    #[DataProvider('notBannable')]
    public function testSomeoneOutsideTheCommunityCannotBeBanned(?string $state): void
    {
        if ($state !== null) {
            $this->row(self::PERSON, $state);
        }
        $this->nothingWritten($this->answer('refused', 'not_a_member', $state), static fn (): array => Writer::ban(self::PERSON, self::GROUP));
    }

    // ── The owner ────────────────────────────────────────────────────────

    /** @return array<string, array{list<string>, bool, string|null}> rows, whether the owner field names the person, the state that is read */
    public static function owners(): array
    {
        return [
            'on both books'             => [['member_owner'], true, 'member_owner'],
            'only as a row'             => [['member_owner'], false, 'member_owner'],
            'only in the owner field'   => [['member'], true, 'member'],
            'a member row before it'    => [['member', 'member_owner'], false, 'member_owner'],
            'a ban beside the owner row' => [['banned', 'member_owner'], false, 'banned'],
            'without any row'           => [[], true, null],
        ];
    }

    /** @param list<string> $rows */
    #[DataProvider('owners')]
    public function testTheOwnerIsNeverTouched(array $rows, bool $pointer, ?string $read): void
    {
        foreach ($rows as $state) {
            $this->row(self::PERSON, $state);
        }
        if ($pointer) {
            $this->sql('UPDATE {posts} SET post_author = 7 WHERE ID = 40');
        }
        $refused = $this->answer('refused', 'is_owner', $read);
        $this->nothingWritten($refused, static fn (): array => Writer::ban(self::PERSON, self::GROUP));
        $this->nothingWritten($refused, static fn (): array => Writer::setMemberRole(self::PERSON, self::GROUP, 'member'));
        $this->nothingWritten($refused, static fn (): array => Writer::setMemberRole(self::PERSON, self::GROUP, 'member_manager'));
        $this->nothingWritten($refused, static fn (): array => Writer::liftBan(self::PERSON, self::GROUP));
    }

    // ── Ordinary communities only ────────────────────────────────────────

    /** @return array<string, array{list<string>}> */
    public static function kinds(): array
    {
        return ['a Hall' => [['hall']], 'a holder group' => [['holders']], 'a delegator community' => [['delegators']], 'a system group' => [['system']], 'an empty row before it' => [['', 'hall']]];
    }

    /** @param list<string> $kinds */
    #[DataProvider('kinds')]
    public function testACommunityWithAKindIsRefused(array $kinds): void
    {
        foreach ($kinds as $kind) {
            $this->kind($kind);
        }
        foreach (['role' => 'member', 'ban' => 'member', 'lift' => 'banned'] as $door => $state) {
            $this->sql('DELETE FROM {members} WHERE gm_user_id = 7');
            $this->row(self::PERSON, $state);
            $this->nothingWritten($this->answer('refused', 'not_ordinary'), fn (): array => $this->door($door));
        }
    }

    public function testTheKindOfAnotherCommunityOrAnEmptyOneDoesNotCount(): void
    {
        $this->kind('hall', self::OTHER);
        $this->kind('');
        $this->row(self::PERSON, 'member');
        foreach (['role', 'ban', 'lift'] as $door) {
            self::assertSame('done', $this->door($door)['outcome']);
        }
    }

    /** An owner row whose account is gone is still an owner row. */
    public function testTheRowOfAnOwnerWithoutAnAccountStays(): void
    {
        $this->row(self::PERSON, 'member_owner');
        $this->sql('DELETE FROM {users} WHERE ID = 7');
        $this->nothingWritten($this->answer('refused', 'is_owner', 'member_owner'), static fn (): array => Writer::ban(self::PERSON, self::GROUP));
    }

    // ── Lifting a ban ────────────────────────────────────────────────────

    public function testLiftingABanDeletesTheRowAndMakesNobodyAMember(): void
    {
        $this->row(self::PERSON, 'banned');
        $this->row(self::PERSON, 'banned', self::OTHER);
        $others = $this->others();

        self::assertSame($this->answer('done', null, 'banned'), Writer::liftBan(self::PERSON, self::GROUP));

        self::assertSame([], $this->person());
        self::assertSame($others, $this->others());
        self::assertSame([], $GLOBALS['__go']['actions'], 'nobody joined and nobody left');
        self::assertSame(self::LOCKS, $GLOBALS['__go']['locks']);

        $this->nothingWritten($this->answer('unchanged'), static fn (): array => Writer::liftBan(self::PERSON, self::GROUP));
    }

    /** @return array<string, array{string}> */
    public static function activeStates(): array
    {
        return array_combine(self::ACTIVE, array_map(static fn (string $state): array => [$state], self::ACTIVE));
    }

    /** Without this, the membership beside the ban would count again once the ban is gone. */
    #[DataProvider('activeStates')]
    public function testAMembershipBesideTheBanDoesNotComeBack(string $state): void
    {
        $this->row(self::PERSON, $state);
        $this->row(self::PERSON, 'banned');
        $this->row(self::PERSON, 'banned');

        self::assertSame('done', Writer::liftBan(self::PERSON, self::GROUP)['outcome']);
        self::assertSame([], $this->person());
        self::assertSame([self::GROUP], $GLOBALS['__go']['counted']);
    }

    /** @return array<string, array{string}> */
    public static function notBanned(): array
    {
        $states = [...self::ACTIVE, ...self::PENDING, 'block_invites'];

        return array_combine($states, array_map(static fn (string $state): array => [$state], $states));
    }

    #[DataProvider('notBanned')]
    public function testWithoutABanNothingIsLifted(string $state): void
    {
        $this->row(self::PERSON, $state);
        $this->nothingWritten($this->answer('unchanged', null, $state), static fn (): array => Writer::liftBan(self::PERSON, self::GROUP));
    }

    // ── What changes, or fails, in between ───────────────────────────────

    /** @return array<string, array{string}> */
    public static function changes(): array
    {
        return [
            'made the owner'  => ["UPDATE {members} SET gm_user_status = 'member_owner' WHERE gm_user_id = 7 AND gm_group_id = 40"],
            'banned'          => ["UPDATE {members} SET gm_user_status = 'banned' WHERE gm_user_id = 7 AND gm_group_id = 40"],
            'left'            => ['DELETE FROM {members} WHERE gm_user_id = 7 AND gm_group_id = 40'],
        ];
    }

    /** PeepSo's own screens take no lock. What they did stands, and the answer says so. */
    #[DataProvider('changes')]
    public function testAChangeBetweenTheReadAndTheWriteIsNotOverwritten(string $change): void
    {
        foreach ([
            static fn (): array => Writer::setMemberRole(self::PERSON, self::GROUP, 'member_manager'),
            static fn (): array => Writer::ban(self::PERSON, self::GROUP),
        ] as $door) {
            $this->sql('DELETE FROM {members} WHERE gm_user_id = 7');
            $this->row(self::PERSON, 'member');
            $after = null;
            $this->during('/^UPDATE \S*group_members/', function () use ($change, &$after): void {
                $this->sql($change);
                $after = $this->person();
            });

            self::assertSame($this->answer('conflict', null, 'member'), $door());
            self::assertNotNull($after);
            self::assertSame($after, $this->person());
        }
        self::assertSame([], $GLOBALS['__go']['actions']);
        self::assertSame([], $GLOBALS['__go']['counted']);
    }

    public function testABanLiftedElsewhereIsAConflict(): void
    {
        $this->row(self::PERSON, 'banned');
        $this->during('/^DELETE FROM/', function (): void {
            $this->sql("UPDATE {members} SET gm_user_status = 'member' WHERE gm_user_id = 7 AND gm_group_id = 40");
        });
        self::assertSame($this->answer('conflict', null, 'banned'), Writer::liftBan(self::PERSON, self::GROUP));
        self::assertSame(['member'], $this->person(), 'only a banned row is deleted');
    }

    /** @return array<string, array{'role'|'ban'|'lift', string, string, string|null}> door, state, statement that fails, `from` */
    public static function failures(): array
    {
        return [
            'role: the status'      => ['role', 'member', '/^SELECT gm_user_status/', null],
            'role: the owner'       => ['role', 'member', '/^SELECT p\.ID AS id/', null],
            'role: the owner rows'  => ['role', 'member', '/^SELECT DISTINCT/', null],
            'role: the kind'        => ['role', 'member', '/_bcc_group_kind/', null],
            'role: the write'       => ['role', 'member', '/^UPDATE/', 'member'],
            'ban: the status'       => ['ban', 'member', '/^SELECT gm_user_status/', null],
            'ban: the owner'        => ['ban', 'member', '/^SELECT p\.ID AS id/', null],
            'ban: the kind'         => ['ban', 'member', '/_bcc_group_kind/', null],
            'ban: the write'        => ['ban', 'member', '/^UPDATE/', 'member'],
            'lift: the status'      => ['lift', 'banned', '/^SELECT gm_user_status/', null],
            'lift: the owner'       => ['lift', 'banned', '/^SELECT p\.ID AS id/', null],
            'lift: the kind'        => ['lift', 'banned', '/_bcc_group_kind/', null],
            'lift: the row beside'  => ['lift', 'banned', '/^UPDATE/', 'banned'],
            'lift: the write'       => ['lift', 'banned', '/^DELETE/', 'banned'],
        ];
    }

    #[DataProvider('failures')]
    public function testAFailedStatementIsUnavailableAndAnnouncesNothing(string $door, string $state, string $failOn, ?string $from): void
    {
        $this->row(self::PERSON, $state);
        $this->db->failOn = $failOn;

        self::assertSame($this->answer('unavailable', null, $from), $this->door($door));

        self::assertSame([$state], $this->person());
        self::assertSame([], $GLOBALS['__go']['actions']);
        self::assertSame([], $GLOBALS['__go']['counted']);
        self::assertSame(self::LOCKS, $GLOBALS['__go']['locks'], 'the lock is given back');

        $this->db->failOn = null;
        self::assertSame('done', $this->door($door)['outcome'], 'calling again finishes it');
    }

    public function testABusyLockWritesNothing(): void
    {
        $this->row(self::PERSON, 'member');
        $GLOBALS['__go']['busy'] = ['bcc_group_member_40_7'];
        $this->db->log = [];
        foreach (['role', 'ban', 'lift'] as $door) {
            self::assertSame($this->answer('unavailable'), $this->door($door));
        }
        self::assertSame([], $this->db->log, 'not even a read');
    }

    public function testNoCommunityAndNoPerson(): void
    {
        $this->row(self::PERSON, 'member', 99);
        foreach (['ban', 'role', 'lift'] as $door) {
            self::assertSame($this->answer('refused', 'no_such_group'), $this->door($door, self::PERSON, 99));
        }
        foreach ([[0, self::GROUP], [-7, self::GROUP], [self::PERSON, 0], [self::PERSON, -1]] as [$user, $group]) {
            foreach (['role', 'ban', 'lift'] as $door) {
                self::assertSame($this->answer('refused', 'bad_value'), $this->door($door, $user, $group));
            }
        }
        self::assertSame([], $this->writes());
    }

    public function testTheStatementsRefuseWhatTheyAreNotFor(): void
    {
        foreach (['member_owner', 'member_moderator', 'banned', 'pending_admin', ''] as $role) {
            self::assertFalse(MembershipWrites::changeRole(self::PERSON, self::GROUP, $role));
        }
        foreach ([[0, 40], [7, 0], [-1, 40]] as [$user, $group]) {
            self::assertFalse(MembershipWrites::changeRole($user, $group, 'member'));
            self::assertFalse(MembershipWrites::ban($user, $group));
            self::assertFalse(MembershipWrites::deleteBan($user, $group));
        }
        self::assertSame([], $this->writes());

        // Called without the door's checks, the statements still pass an owner by.
        self::assertSame(0, MembershipWrites::changeRole(self::OWNER, self::GROUP, 'member'));
        self::assertSame(0, MembershipWrites::ban(self::OWNER, self::GROUP));
        self::assertSame(0, MembershipWrites::deleteBan(self::OWNER, self::GROUP));
        self::assertContains([self::GROUP, self::OWNER, 'member_owner'], $this->others());
    }

    // ── Helpers ──────────────────────────────────────────────────────────

    /** @return array{outcome: string, reason: string|null, from: string|null, to: string|null} */
    private function answer(string $outcome, ?string $reason = null, ?string $from = null, ?string $to = null): array
    {
        return ['outcome' => $outcome, 'reason' => $reason, 'from' => $from, 'to' => $to];
    }

    /** @return array{outcome: string, reason: string|null, from: string|null, to: string|null} */
    private function door(string $door, int $user = self::PERSON, int $group = self::GROUP): array
    {
        return match ($door) {
            'role'  => Writer::setMemberRole($user, $group, 'member_manager'),
            'ban'   => Writer::ban($user, $group),
            default => Writer::liftBan($user, $group),
        };
    }

    /**
     * @param array<string, string|null> $answer
     * @param \Closure(): array<string, string|null> $door
     */
    private function nothingWritten(array $answer, \Closure $door): void
    {
        $rows          = [$this->person(), $this->others()];
        $actions       = $GLOBALS['__go']['actions'];
        $counted       = $GLOBALS['__go']['counted'];
        $this->db->log = [];

        self::assertSame($answer, $door());

        self::assertSame([], $this->writes());
        self::assertSame($rows, [$this->person(), $this->others()]);
        self::assertSame($actions, $GLOBALS['__go']['actions']);
        self::assertSame($counted, $GLOBALS['__go']['counted']);
    }

    /** Runs $change once, just before the statement that matches. */
    private function during(string $pattern, \Closure $change): void
    {
        $this->db->beforeQuery = function (string $sql) use ($pattern, $change): void {
            if (preg_match($pattern, $sql) === 1) {
                $this->db->beforeQuery = null;
                $change();
            }
        };
    }

    /** @return list<string> */
    private function writes(): array
    {
        return array_values(preg_grep('/^(UPDATE|DELETE|INSERT)/', $this->db->log) ?: []);
    }

    private int $rowId = 0;

    private function row(int $user, string $state, int $group = self::GROUP): void
    {
        $this->rowId++;
        $this->sql("INSERT INTO {members} (gm_id, gm_user_id, gm_group_id, gm_user_status) VALUES ({$this->rowId}, {$user}, {$group}, '{$state}')");
    }

    private function kind(string $kind, int $group = self::GROUP): void
    {
        $this->rowId++;
        $this->sql("INSERT INTO {postmeta} (meta_id, post_id, meta_key, meta_value) VALUES ({$this->rowId}, {$group}, '_bcc_group_kind', '{$kind}')");
    }

    private function sql(string $sql): void
    {
        $this->pdo?->exec(strtr($sql, ['{members}' => $this->prefix . 'peepso_group_members', '{postmeta}' => $this->prefix . 'postmeta', '{users}' => $this->prefix . 'users', '{posts}' => $this->prefix . 'posts']));
    }

    /** @return list<string> the person's states in the community under test, oldest row first */
    private function person(): array
    {
        return array_map(strval(...), $this->pdo?->query("SELECT gm_user_status FROM {$this->prefix}peepso_group_members WHERE gm_group_id = 40 AND gm_user_id = 7 ORDER BY gm_id")->fetchAll(PDO::FETCH_COLUMN) ?: []);
    }

    /** @return list<array{int, int, string}> every other row */
    private function others(): array
    {
        $rows = $this->pdo?->query("SELECT gm_group_id, gm_user_id, gm_user_status FROM {$this->prefix}peepso_group_members WHERE NOT (gm_group_id = 40 AND gm_user_id = 7) ORDER BY gm_id")->fetchAll(PDO::FETCH_NUM) ?: [];

        return array_map(static fn (array $row): array => [(int) $row[0], (int) $row[1], (string) $row[2]], $rows);
    }

    private function connect(): PDO
    {
        $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION];
        $port    = getenv('BCC_TEST_DB_PORT');
        if (is_string($port) && $port !== '') {
            return new PDO(
                sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', getenv('BCC_TEST_DB_HOST') ?: '127.0.0.1', (int) $port, getenv('BCC_TEST_DB_NAME') ?: 'bcc_test'),
                getenv('BCC_TEST_DB_USER') ?: 'root',
                getenv('BCC_TEST_DB_PASS') ?: '',
                $options
            );
        }
        if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('Needs pdo_sqlite, or BCC_TEST_DB_PORT for MySQL.');
        }

        return new PDO('sqlite::memory:', null, null, $options);
    }
}
