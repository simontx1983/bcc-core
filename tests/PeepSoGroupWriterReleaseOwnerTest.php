<?php

declare(strict_types=1);

namespace BCC\Core\Tests;

use BCC\Core\PeepSo\PeepSoGroupWriter as Writer;
use BCC\Core\Repositories\PeepSoGroupMembershipWriteRepository as MembershipWrites;
use BCC\Core\Repositories\PeepSoGroupRepository as Groups;
use BCC\Core\Tests\Stubs\PdoWpdb;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * An owner lets go of a group and nobody owns it, on the real SQL: SQLite by default, and MySQL or
 * MariaDB when BCC_TEST_DB_PORT is set (tables under a random prefix, dropped afterwards).
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class PeepSoGroupWriterReleaseOwnerTest extends TestCase
{
    private const GROUP  = 40;
    private const OTHER  = 41;
    private const OWNER  = 7;
    private const RIVAL  = 8;
    private const HELPER = 70;
    /** No account with this number. */
    private const GONE   = 9;

    private const LOCKS = ['+bcc_group_owner_40', '+bcc_group_member_40_7', '-bcc_group_member_40_7', '-bcc_group_owner_40'];

    private const RELEASED = [[self::OWNER, 'member'], [self::RIVAL, 'member'], [self::HELPER, 'member_manager']];

    private ?PDO $pdo = null;
    private PdoWpdb $db;
    private string $prefix = '';

    protected function setUp(): void
    {
        require_once __DIR__ . '/Stubs/group-owner-stubs.php';
        $GLOBALS['__go'] = ['busy' => [], 'locks' => [], 'suspended' => [], 'default_suspension' => false, 'pointer_ok' => true, 'counted' => [], 'cleaned' => [], 'actions' => []];

        $this->pdo    = $this->connect();
        $this->prefix = 'gr' . bin2hex(random_bytes(3)) . '_';
        $this->pdo->exec("CREATE TABLE {$this->prefix}users (ID BIGINT)");
        $this->pdo->exec("CREATE TABLE {$this->prefix}posts (ID BIGINT, post_author BIGINT, post_type VARCHAR(20), post_status VARCHAR(20))");
        $this->pdo->exec("CREATE TABLE {$this->prefix}peepso_group_members (gm_id BIGINT, gm_user_id BIGINT, gm_group_id BIGINT, gm_user_status VARCHAR(20))");
        $this->db        = new PdoWpdb($this->pdo, $this->prefix);
        $GLOBALS['wpdb'] = $this->db;

        $this->pdo->exec("INSERT INTO {$this->prefix}users (ID) VALUES (" . self::OWNER . '), (' . self::RIVAL . '), (' . self::HELPER . ')');
        // The group under test, and another one of the same owner that nobody may touch.
        foreach ([self::GROUP, self::OTHER] as $group) {
            $this->group($group, self::OWNER);
            $this->member($group, self::OWNER, 'member_owner');
            $this->member($group, self::RIVAL);
            $this->member($group, self::HELPER, 'member_manager');
        }
    }

    protected function tearDown(): void
    {
        foreach (['users', 'posts', 'peepso_group_members'] as $table) {
            $this->pdo?->exec("DROP TABLE IF EXISTS {$this->prefix}{$table}");
        }
        $this->pdo = null;
    }

    public function testTheOwnerBecomesAnOrdinaryMemberAndNobodyOwnsTheGroup(): void
    {
        $other = $this->rows(self::OTHER);

        self::assertSame('done', Writer::releaseOwner(self::GROUP, self::OWNER));

        self::assertSame(self::RELEASED, $this->rows(self::GROUP), 'not a helper, and nobody else changes');
        self::assertSame(0, $this->pointerOf(self::GROUP));
        self::assertSame([self::GROUP => ['owner_id' => null, 'living_rows' => [], 'gone_rows' => []]], Groups::ownersOrUnknown([self::GROUP]));
        self::assertSame($other, $this->rows(self::OTHER));
        self::assertSame(self::OWNER, $this->pointerOf(self::OTHER));
        self::assertSame([['peepso_action_group_user_role_change_member', self::GROUP, self::OWNER]], $GLOBALS['__go']['actions']);
        self::assertSame(self::LOCKS, $GLOBALS['__go']['locks'], 'the group first, then the pair, and both given back');

        // Again: already so, and nothing is written or announced twice.
        $this->db->log = [];
        self::assertSame('done', Writer::releaseOwner(self::GROUP, self::OWNER));
        self::assertSame([], $this->writes());
        self::assertCount(1, $GLOBALS['__go']['actions']);
    }

    public function testTheNextOwnerGetsItAndTheFormerOneCannotTakeItAway(): void
    {
        Writer::releaseOwner(self::GROUP, self::OWNER);

        self::assertSame('done', Writer::appointOwner(self::GROUP, self::RIVAL)['outcome']);
        self::assertSame([[self::OWNER, 'member'], [self::RIVAL, 'member_owner'], [self::HELPER, 'member_manager']], $this->rows(self::GROUP));
        self::assertSame(self::RIVAL, $this->pointerOf(self::GROUP));

        $this->nothingWith('conflict');
    }

    /** @return array<string, array{int, array<int, string>}> owner field, roles that differ from the start */
    public static function somebodyElses(): array
    {
        return [
            'in both places'                          => [self::RIVAL, [self::OWNER => 'member', self::RIVAL => 'member_owner']],
            'only in the owner field'                 => [self::RIVAL, [self::OWNER => 'member']],
            'only as an owner row'                    => [0, [self::OWNER => 'member', self::RIVAL => 'member_owner']],
            'in the field, beside this member\'s row' => [self::RIVAL, []],
            'a second owner row beside this member'   => [self::OWNER, [self::RIVAL => 'member_owner']],
        ];
    }

    /** @param array<int, string> $roles */
    #[DataProvider('somebodyElses')]
    public function testAGroupThatIsSomebodyElsesStaysAsItIs(int $pointer, array $roles): void
    {
        $this->pointer(self::GROUP, $pointer);
        foreach ($roles as $user => $role) {
            $this->role($user, $role);
        }
        $this->nothingWith('conflict');
    }

    /** @return array<string, array{int, ?string}> owner field, the role of an account that is gone */
    public static function nobodys(): array
    {
        return [
            'nobody in both places'  => [0, null],
            'the account is gone'    => [self::GONE, 'member_owner'],
            'only its owner row'     => [0, 'member_owner'],
        ];
    }

    #[DataProvider('nobodys')]
    public function testAGroupWithoutAnOwnerStaysAsItIs(int $pointer, ?string $gone): void
    {
        $this->pointer(self::GROUP, $pointer);
        $this->role(self::OWNER, 'member');
        if ($gone !== null) {
            $this->member(self::GROUP, self::GONE, $gone);
        }
        $this->nothingWith('done');
    }

    /** @return array<string, array{int, string}> owner field, the member's role */
    public static function halfDone(): array
    {
        return [
            'only the owner row is left'               => [0, 'member_owner'],
            'only the owner field is left'             => [self::OWNER, 'member'],
            'the owner field names somebody banned'    => [self::OWNER, 'banned'],
        ];
    }

    #[DataProvider('halfDone')]
    public function testWhatIsLeftOfAnOwnershipGoes(int $pointer, string $role): void
    {
        $this->pointer(self::GROUP, $pointer);
        $this->role(self::OWNER, $role);

        self::assertSame('done', Writer::releaseOwner(self::GROUP, self::OWNER));

        self::assertSame([self::OWNER, $role === 'banned' ? 'banned' : 'member'], $this->rows(self::GROUP)[0], 'a ban is not lifted');
        self::assertSame(0, $this->pointerOf(self::GROUP));
    }

    /** @return array<string, array{int, list<string>, list<string>}> owner field, the member's rows before and after */
    public static function rowsOfTheMember(): array
    {
        return [
            'two owner rows'                       => [self::OWNER, ['member_owner', 'member_owner'], ['member', 'member']],
            'a manager row beside the owner row'   => [self::OWNER, ['member_manager', 'member_owner'], ['member', 'member']],
            'a moderator row, and no owner field'  => [0, ['member_moderator', 'member_owner'], ['member', 'member']],
            'the owner field names a manager'      => [self::OWNER, ['member_manager'], ['member']],
            'the owner field names a moderator'    => [self::OWNER, ['member_moderator'], ['member']],
            'a ban, read-only and a request stay'  => [self::OWNER, ['banned', 'member_owner', 'member_readonly', 'pending_admin'], ['banned', 'member', 'member_readonly', 'pending_admin']],
            'no row at all'                        => [self::OWNER, [], []],
        ];
    }

    /**
     * PeepSo has no unique index: any row left with powers would keep them.
     *
     * @param list<string> $before
     * @param list<string> $after
     */
    #[DataProvider('rowsOfTheMember')]
    public function testNoRowOfTheMemberKeepsPowers(int $pointer, array $before, array $after): void
    {
        $this->pointer(self::GROUP, $pointer);
        $this->sql('DELETE FROM {members} WHERE gm_user_id = 7 AND gm_group_id = 40');
        foreach ($before as $role) {
            $this->member(self::GROUP, self::OWNER, $role);
        }

        self::assertSame('done', Writer::releaseOwner(self::GROUP, self::OWNER));

        $own = array_values(array_filter($this->rows(self::GROUP), static fn (array $row): bool => $row[0] === self::OWNER));
        self::assertSame($after, array_column($own, 1));
        self::assertSame(0, $this->pointerOf(self::GROUP));
        self::assertContains([self::HELPER, 'member_manager'], $this->rows(self::GROUP), 'somebody else\'s helper row stays');
        self::assertSame([self::GROUP], $GLOBALS['__go']['counted']);
    }

    /** @return array<string, array{string}> */
    public static function changes(): array
    {
        return [
            'banned' => ["UPDATE {members} SET gm_user_status = 'banned' WHERE gm_user_id = 7 AND gm_group_id = 40"],
            'left'   => ['DELETE FROM {members} WHERE gm_user_id = 7 AND gm_group_id = 40'],
        ];
    }

    #[DataProvider('changes')]
    public function testAChangeBetweenTheReadAndTheWriteIsNotOverwritten(string $change): void
    {
        $after = null;
        $this->during('/^UPDATE \\S*group_members/', function () use ($change, &$after): void {
            $this->sql($change);
            $after = $this->rows(self::GROUP);
        });

        self::assertSame('conflict', Writer::releaseOwner(self::GROUP, self::OWNER));

        self::assertNotNull($after);
        self::assertSame($after, $this->rows(self::GROUP));
        self::assertSame(self::OWNER, $this->pointerOf(self::GROUP));
        self::assertSame([], $GLOBALS['__go']['actions']);
        self::assertSame('done', Writer::releaseOwner(self::GROUP, self::OWNER), 'the next call finishes it');
    }

    /** @return array<string, array{string, string}> the statement, and the member's role afterwards */
    public static function failures(): array
    {
        return [
            'the owner field'       => ['/^SELECT p\\.ID AS id, u\\.ID AS owner_id/', 'member_owner'],
            'the owner rows'        => ['/^SELECT DISTINCT gm\\.gm_group_id/', 'member_owner'],
            'the owner row write'   => ['/^UPDATE \\S*group_members/', 'member_owner'],
            'the owner field write' => ['/^UPDATE \\S*posts/', 'member'],
        ];
    }

    #[DataProvider('failures')]
    public function testAStepThatFailsIsReportedAndCallingAgainFinishes(string $failOn, string $role): void
    {
        $this->db->failOn = $failOn;
        self::assertSame('unavailable', Writer::releaseOwner(self::GROUP, self::OWNER));
        self::assertSame([], $GLOBALS['__go']['actions'], 'nothing is announced that did not happen');
        self::assertSame([self::OWNER, $role], $this->rows(self::GROUP)[0], 'the owner\'s rights go first');
        $this->db->failOn = null;

        self::assertSame('done', Writer::releaseOwner(self::GROUP, self::OWNER));
        self::assertSame(self::RELEASED, $this->rows(self::GROUP));
        self::assertSame(0, $this->pointerOf(self::GROUP));
        self::assertCount(1, $GLOBALS['__go']['actions']);
    }

    /** @return array<string, array{string, string, string}> the statement the transfer comes just before, the member's role at the start, the answer */
    public static function transfers(): array
    {
        return [
            'before the owner row write'        => ['/^UPDATE \\S*group_members/', 'member_owner', 'conflict'],
            'between the two writes'            => ['/^UPDATE \\S*posts/', 'member_owner', 'unavailable'],
            'when only the owner field is left' => ['/^UPDATE \\S*posts/', 'member', 'unavailable'],
        ];
    }

    /** PeepSo's own "make owner" and wp-admin take no lock: whom they name at that moment stays the owner. */
    #[DataProvider('transfers')]
    public function testANewOwnerNamedAtThatMomentKeepsTheGroup(string $before, string $role, string $outcome): void
    {
        $this->role(self::OWNER, $role);
        $moved = false;
        $this->during($before, function () use (&$moved): void {
            $moved = true;
            $this->role(self::OWNER, 'member_manager'); // what PeepSo makes of the owner before
            $this->role(self::RIVAL, 'member_owner');
            $this->pointer(self::GROUP, self::RIVAL);
        });

        self::assertSame($outcome, Writer::releaseOwner(self::GROUP, self::OWNER));

        self::assertTrue($moved);
        self::assertSame(self::RIVAL, $this->pointerOf(self::GROUP));
        self::assertSame([[self::OWNER, 'member_manager'], [self::RIVAL, 'member_owner'], [self::HELPER, 'member_manager']], $this->rows(self::GROUP));
        self::assertSame([], $GLOBALS['__go']['actions']);
        self::assertSame('conflict', Writer::releaseOwner(self::GROUP, self::OWNER), 'and it stays theirs');
    }

    /** What was loaded before would still name the owner. */
    public function testThePostIsForgottenAfterTheFieldWrite(): void
    {
        $early = null;
        $this->during('/^UPDATE \S*posts/', static function () use (&$early): void {
            $early = count($GLOBALS['__go']['cleaned']);
        });
        Writer::releaseOwner(self::GROUP, self::OWNER);

        self::assertSame([self::GROUP], array_slice($GLOBALS['__go']['cleaned'], (int) $early));
    }

    /** @return array<string, array{bool, bool}> whether the owner row, and the owner field, name somebody new */
    public static function setMeanwhile(): array
    {
        return ['in both places' => [true, true], 'only the owner row' => [true, false], 'only the owner field' => [false, true]];
    }

    /** PeepSo's own screens take no lock: "done" is only said when both books name nobody after the last write. */
    #[DataProvider('setMeanwhile')]
    public function testAnOwnerSomebodySetMeanwhileIsNotDone(bool $row, bool $field): void
    {
        $moved = false;
        $this->db->beforeQuery = function (string $sql) use (&$moved, $row, $field): void {
            $moved = $moved || preg_match('/^UPDATE \S*posts/', $sql) === 1;
            // The confirming read: every write of the call is behind us.
            if ($moved && preg_match('/^SELECT p\.ID AS id, u\.ID AS owner_id/', $sql) === 1) {
                $this->db->beforeQuery = null;
                $this->role(self::RIVAL, $row ? 'member_owner' : 'member');
                $this->pointer(self::GROUP, $field ? self::RIVAL : 0);
            }
        };

        self::assertSame('unavailable', Writer::releaseOwner(self::GROUP, self::OWNER));
        self::assertSame($field ? self::RIVAL : 0, $this->pointerOf(self::GROUP), 'what the others did stands');
        self::assertSame([], $GLOBALS['__go']['actions']);
        self::assertSame('conflict', Writer::releaseOwner(self::GROUP, self::OWNER));
    }

    public function testAReleaseThatCannotBeConfirmedIsNotDone(): void
    {
        $this->during('/^UPDATE \S*posts/', function (): void {
            $this->db->failOn = '/^SELECT DISTINCT gm\.gm_group_id/';
        });
        self::assertSame('unavailable', Writer::releaseOwner(self::GROUP, self::OWNER));
        self::assertSame([], $GLOBALS['__go']['actions']);
    }

    /** @return array<string, array{string, list<string>}> */
    public static function busyLocks(): array
    {
        return [
            'another owner change in this group' => ['bcc_group_owner_40', []],
            'another write for this member'      => ['bcc_group_member_40_7', ['+bcc_group_owner_40', '-bcc_group_owner_40']],
        ];
    }

    /** @param list<string> $locks */
    #[DataProvider('busyLocks')]
    public function testABusyLockWritesNothing(string $key, array $locks): void
    {
        $GLOBALS['__go']['busy'] = [$key];
        $this->nothingWith('unavailable');
        self::assertSame($locks, $GLOBALS['__go']['locks']);
    }

    public function testNoGroupNoRelease(): void
    {
        $this->group(50, self::OWNER, 'publish', 'peepso-page');
        $this->group(51, self::OWNER, 'trash');
        $this->member(50, self::OWNER, 'member_owner');
        $this->member(51, self::OWNER, 'member_owner');
        foreach ([[50, 7], [51, 7], [52, 7], [0, 7], [-1, 7], [self::GROUP, 0], [self::GROUP, -7]] as [$group, $user]) {
            self::assertSame('refused', Writer::releaseOwner($group, $user), "{$group}/{$user}");
        }
        self::assertSame([], $this->writes());
    }

    public function testTheWritesOnlyChangeWhatTheMemberOwns(): void
    {
        self::assertSame(0, MembershipWrites::releaseOwner(self::HELPER, self::GROUP), 'the group is somebody else\'s');
        self::assertSame(0, MembershipWrites::releaseOwner(self::GONE, self::GROUP));
        self::assertFalse(MembershipWrites::releaseOwner(0, self::GROUP));
        self::assertFalse(MembershipWrites::releaseOwner(self::OWNER, 0));
        self::assertSame(self::OWNER, $this->pointerOf(self::GROUP));
        self::assertContains([self::OWNER, 'member_owner'], $this->rows(self::GROUP));

        // The owner field: only while it names this member, and only a group's.
        $this->group(50, self::OWNER, 'publish', 'peepso-page');
        self::assertSame(0, MembershipWrites::clearOwnerField(self::RIVAL, self::GROUP));
        self::assertSame(0, MembershipWrites::clearOwnerField(self::OWNER, 50));
        self::assertFalse(MembershipWrites::clearOwnerField(0, self::GROUP));
        self::assertFalse(MembershipWrites::clearOwnerField(self::OWNER, 0));
        self::assertSame([self::OWNER, self::OWNER, self::OWNER], array_map($this->pointerOf(...), [self::GROUP, self::OTHER, 50]));
    }

    // ── Helpers ──────────────────────────────────────────────────────────

    private function nothingWith(string $outcome): void
    {
        $rows    = $this->rows(self::GROUP);
        $pointer = $this->pointerOf(self::GROUP);
        $actions = $GLOBALS['__go']['actions'];
        $this->db->log = [];

        self::assertSame($outcome, Writer::releaseOwner(self::GROUP, self::OWNER));

        self::assertSame([], $this->writes());
        self::assertSame($rows, $this->rows(self::GROUP));
        self::assertSame($pointer, $this->pointerOf(self::GROUP));
        self::assertSame($actions, $GLOBALS['__go']['actions']);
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

    private function group(int $id, int $owner, string $status = 'publish', string $type = 'peepso-group'): void
    {
        $this->pdo?->exec("INSERT INTO {$this->prefix}posts (ID, post_author, post_type, post_status) VALUES ({$id}, {$owner}, '{$type}', '{$status}')");
    }

    private function member(int $group, int $user, string $role = 'member'): void
    {
        $this->sql("INSERT INTO {members} (gm_user_id, gm_group_id, gm_user_status) VALUES ({$user}, {$group}, '{$role}')");
    }

    private function role(int $user, string $role): void
    {
        $this->sql("UPDATE {members} SET gm_user_status = '{$role}' WHERE gm_user_id = {$user} AND gm_group_id = " . self::GROUP);
    }

    private function pointer(int $group, int $owner): void
    {
        $this->pdo?->exec("UPDATE {$this->prefix}posts SET post_author = {$owner} WHERE ID = {$group}");
    }

    private function pointerOf(int $group): int
    {
        return (int) $this->pdo?->query("SELECT post_author FROM {$this->prefix}posts WHERE ID = {$group}")->fetchColumn();
    }

    private function sql(string $sql): void
    {
        $this->pdo?->exec(strtr($sql, ['{members}' => $this->prefix . 'peepso_group_members', '{users}' => $this->prefix . 'users', '{posts}' => $this->prefix . 'posts']));
    }

    /** @return list<array{int, string}> */
    private function rows(int $group): array
    {
        $rows = $this->pdo?->query("SELECT gm_user_id, gm_user_status FROM {$this->prefix}peepso_group_members WHERE gm_group_id = {$group} ORDER BY gm_user_id, gm_user_status")->fetchAll(PDO::FETCH_NUM) ?: [];

        return array_map(static fn (array $row): array => [(int) $row[0], (string) $row[1]], $rows);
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
