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
 * Appointing an owner where there is none, and the two reads behind it, on their real SQL: SQLite by
 * default, and MySQL or MariaDB when BCC_TEST_DB_PORT is set (tables under a random prefix, dropped
 * afterwards).
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class PeepSoGroupWriterAppointOwnerTest extends TestCase
{
    private const GROUP  = 40;
    private const OTHER  = 41;
    private const MEMBER = 7;
    private const RIVAL  = 8;
    /** No account with these numbers. */
    private const GONE   = 9;
    private const GONE2  = 99;

    private const LOCKS = ['+bcc_group_owner_40', '+bcc_group_member_40_7', '-bcc_group_member_40_7', '-bcc_group_owner_40'];

    private ?PDO $pdo = null;
    private PdoWpdb $db;
    private string $prefix = '';

    protected function setUp(): void
    {
        require_once __DIR__ . '/Stubs/group-owner-stubs.php';
        $GLOBALS['__go'] = ['busy' => [], 'locks' => [], 'suspended' => [], 'default_suspension' => false, 'pointer_ok' => true, 'counted' => [], 'cleaned' => [], 'actions' => []];

        $this->pdo    = $this->connect();
        $this->prefix = 'go' . bin2hex(random_bytes(3)) . '_';
        $this->pdo->exec("CREATE TABLE {$this->prefix}users (ID BIGINT)");
        $this->pdo->exec("CREATE TABLE {$this->prefix}posts (ID BIGINT, post_author BIGINT, post_type VARCHAR(20), post_status VARCHAR(20))");
        $this->pdo->exec("CREATE TABLE {$this->prefix}peepso_group_members (gm_id BIGINT, gm_user_id BIGINT, gm_group_id BIGINT, gm_user_status VARCHAR(20))");
        $this->db        = new PdoWpdb($this->pdo, $this->prefix);
        $GLOBALS['wpdb'] = $this->db;

        $this->pdo->exec("INSERT INTO {$this->prefix}users (ID) VALUES (" . self::MEMBER . '), (' . self::RIVAL . '), (70)');
        // The group under test, and another one in the same state that nobody may touch.
        foreach ([self::GROUP, self::OTHER] as $group) {
            $this->group($group, 0);
            $this->member($group, self::MEMBER);
            $this->member($group, 70, 'member_manager');
        }
        $this->member(self::OTHER, self::GONE, 'member_owner');
    }

    protected function tearDown(): void
    {
        foreach (['users', 'posts', 'peepso_group_members'] as $table) {
            $this->pdo?->exec("DROP TABLE IF EXISTS {$this->prefix}{$table}");
        }
        $this->pdo = null;
    }

    // ── The appointment ──────────────────────────────────────────────────

    /** @return array<string, array{int, list<int>, string}> owner field, owner rows of accounts that are gone, the member's role */
    public static function ownerless(): array
    {
        return [
            'after the eraser'                 => [0, [], 'member'],
            'owner deleted before the eraser'  => [self::GONE, [self::GONE], 'member'],
            'owner row of number 0'            => [0, [0], 'member_manager'],
            'two rows of accounts that are gone' => [self::GONE, [self::GONE, self::GONE2], 'member_moderator'],
            'a member who may only read'       => [0, [], 'member_readonly'],
        ];
    }

    /** @param list<int> $gone */
    #[DataProvider('ownerless')]
    public function testTheMemberBecomesTheOnlyOwner(int $pointer, array $gone, string $role): void
    {
        $this->pointer(self::GROUP, $pointer);
        $this->role(self::MEMBER, $role);
        foreach ($gone as $id) {
            $this->member(self::GROUP, $id, 'member_owner');
        }
        $other = $this->rows(self::OTHER);

        self::assertSame(['outcome' => 'done', 'removed' => $gone], Writer::appointOwner(self::GROUP, self::MEMBER));

        self::assertSame([[self::MEMBER, 'member_owner'], [70, 'member_manager']], $this->rows(self::GROUP));
        self::assertSame(self::MEMBER, $this->pointerOf(self::GROUP));
        self::assertSame($other, $this->rows(self::OTHER));
        self::assertSame(0, $this->pointerOf(self::OTHER));
        self::assertSame([self::GROUP], $GLOBALS['__go']['counted']);
        self::assertSame([['peepso_action_group_user_role_change_owner', self::GROUP, self::MEMBER]], $GLOBALS['__go']['actions']);
        self::assertSame(self::LOCKS, $GLOBALS['__go']['locks'], 'the group first, then the pair, and both given back');

        // Again: already so, and nothing is written or announced twice.
        $this->db->log = [];
        self::assertSame(['outcome' => 'done', 'removed' => []], Writer::appointOwner(self::GROUP, self::MEMBER));
        self::assertSame([], $this->writes());
        self::assertCount(1, $GLOBALS['__go']['actions']);
        self::assertSame('conflict', Writer::appointOwner(self::GROUP, 70)['outcome'], 'and nobody else after that');
    }

    /** @return array<string, array{int, list<int>, int}> owner field, owner rows, who is to be appointed */
    public static function owned(): array
    {
        return [
            'in both places'                       => [self::RIVAL, [self::RIVAL], self::MEMBER],
            'only in the owner field'              => [self::RIVAL, [], self::MEMBER],
            'only in the owner field, beside a row of a gone account' => [self::RIVAL, [self::GONE], self::MEMBER],
            'only as an owner row'                 => [0, [self::RIVAL], self::MEMBER],
            'only as an owner row, the field names a gone account' => [self::GONE, [self::GONE, self::RIVAL], self::MEMBER],
            'another owner row beside the member'  => [0, [self::MEMBER, self::RIVAL], self::MEMBER],
            'the member in the field, another as row' => [self::MEMBER, [self::RIVAL], self::MEMBER],
            'the member in the field, without a row'  => [self::MEMBER, [], self::MEMBER],
            'the member in both, beside a second'  => [self::MEMBER, [self::MEMBER, self::RIVAL], self::MEMBER],
        ];
    }

    /** @param list<int> $owners */
    #[DataProvider('owned')]
    public function testALivingOwnerInEitherPlaceIsAConflict(int $pointer, array $owners, int $appointed): void
    {
        $this->pointer(self::GROUP, $pointer);
        foreach ($owners as $id) {
            $id === self::MEMBER ? $this->role($id, 'member_owner') : $this->member(self::GROUP, $id, 'member_owner');
        }
        $this->refusedWith('conflict', $appointed);
    }

    /** @return array<string, array{?string}> */
    public static function notActive(): array
    {
        return ['no membership' => [null], 'banned' => ['banned'], 'a request' => ['pending_admin'], 'an invitation' => ['pending_user'], 'blocks invitations' => ['block_invites']];
    }

    #[DataProvider('notActive')]
    public function testOnlyAnActiveMemberCanBeAppointed(?string $role): void
    {
        $role === null ? $this->sql('DELETE FROM {members} WHERE gm_user_id = 7 AND gm_group_id = 40') : $this->role(self::MEMBER, $role);
        $this->refusedWith('refused');
    }

    public function testABanBesideAMembershipCounts(): void
    {
        $this->member(self::GROUP, self::MEMBER, 'banned');
        $this->refusedWith('refused');
    }

    public function testASuspendedMemberIsRefusedAndAnUnknownStateStops(): void
    {
        $GLOBALS['__go']['suspended'][self::MEMBER] = true;
        $this->refusedWith('refused');

        unset($GLOBALS['__go']['suspended'][self::MEMBER]);
        $GLOBALS['__go']['default_suspension'] = null;
        $this->refusedWith('unavailable');
    }

    /** The caller has checked the member; the suspension lands before our lock is ours. */
    public function testASuspensionBetweenTheCallersCheckAndTheWriteIsSeen(): void
    {
        $this->during('/^SELECT p\\.ID AS id, u\\.ID AS owner_id/', static function (): void {
            $GLOBALS['__go']['suspended'][self::MEMBER] = true;
        });
        $this->refusedWith('refused');
    }

    /** @return array<string, array{string}> */
    public static function changes(): array
    {
        return [
            'banned'              => ["UPDATE {members} SET gm_user_status = 'banned' WHERE gm_user_id = 7 AND gm_group_id = 40"],
            'left'                => ['DELETE FROM {members} WHERE gm_user_id = 7 AND gm_group_id = 40'],
            'the account is gone' => ['DELETE FROM {users} WHERE ID = 7'],
        ];
    }

    #[DataProvider('changes')]
    public function testAChangeBetweenTheReadAndTheWriteIsNotOverwritten(string $change): void
    {
        $this->pointer(self::GROUP, self::GONE);
        $this->member(self::GROUP, self::GONE, 'member_owner');
        $after = null;
        $this->during('/^UPDATE \\S*group_members/', function () use ($change, &$after): void {
            $this->sql($change);
            $after = $this->rows(self::GROUP);
        });

        self::assertSame(['outcome' => 'conflict', 'removed' => []], Writer::appointOwner(self::GROUP, self::MEMBER));

        self::assertNotNull($after);
        self::assertSame($after, $this->rows(self::GROUP));
        self::assertSame(self::GONE, $this->pointerOf(self::GROUP));
        self::assertSame([], $GLOBALS['__go']['actions']);
    }

    /** An account number is not proof by itself: the row only goes while there is no account with it. */
    public function testAnOwnerRowStaysWhenItsAccountExistsAfterAll(): void
    {
        $this->member(self::GROUP, self::GONE, 'member_owner');
        $this->during('/^DELETE FROM/', function (): void {
            $this->sql('INSERT INTO {users} (ID) VALUES (9)');
        });

        self::assertSame(['outcome' => 'unavailable', 'removed' => []], Writer::appointOwner(self::GROUP, self::MEMBER));
        self::assertContains([self::GONE, 'member_owner'], $this->rows(self::GROUP));
        self::assertSame(0, $this->pointerOf(self::GROUP));
    }

    public function testARowThatIsNoLongerAnOwnerRowStays(): void
    {
        $this->member(self::GROUP, self::GONE, 'member_owner');
        $this->during('/^DELETE FROM/', function (): void {
            $this->sql("UPDATE {members} SET gm_user_status = 'member' WHERE gm_user_id = 9 AND gm_group_id = 40");
        });

        self::assertSame('unavailable', Writer::appointOwner(self::GROUP, self::MEMBER)['outcome']);
        self::assertContains([self::GONE, 'member'], $this->rows(self::GROUP));
        self::assertSame(['outcome' => 'done', 'removed' => []], Writer::appointOwner(self::GROUP, self::MEMBER));
    }

    /** @return array<string, array{string, list<int>}> the statement, and what is removed before it */
    public static function failures(): array
    {
        return [
            'the owner field'     => ['/^SELECT p\\.ID AS id, u\\.ID AS owner_id/', []],
            'the owner rows'      => ['/^SELECT DISTINCT gm\\.gm_group_id/', []],
            'the membership'      => ['/^SELECT gm_user_status/', []],
            'the promotion'       => ['/^UPDATE \\S*group_members/', []],
            'the first removal'   => ['/^DELETE FROM .* gm_user_id = 9 /', []],
            'the second removal'  => ['/^DELETE FROM .* gm_user_id = 99 /', [self::GONE]],
            'the owner field write' => ['/^UPDATE \\S*posts/', [self::GONE, self::GONE2]],
        ];
    }

    /** @param list<int> $removed */
    #[DataProvider('failures')]
    public function testAStepThatFailsIsReportedAndCallingAgainFinishes(string $failOn, array $removed): void
    {
        $this->pointer(self::GROUP, self::GONE);
        $this->member(self::GROUP, self::GONE, 'member_owner');
        $this->member(self::GROUP, self::GONE2, 'member_owner');

        $this->db->failOn = $failOn;
        self::assertSame(['outcome' => 'unavailable', 'removed' => $removed], Writer::appointOwner(self::GROUP, self::MEMBER));
        self::assertSame([], $GLOBALS['__go']['actions'], 'nothing is announced that did not happen');
        $this->db->failOn = null;
        self::assertContains(self::GROUP, (array) Groups::ownerlessGroupIds(0, 9), 'and staff still see it');

        self::assertSame('done', Writer::appointOwner(self::GROUP, self::MEMBER)['outcome']);
        self::assertSame([[self::MEMBER, 'member_owner'], [70, 'member_manager']], $this->rows(self::GROUP));
        self::assertSame(self::MEMBER, $this->pointerOf(self::GROUP));
        self::assertCount(1, $GLOBALS['__go']['actions']);
    }

    public function testAnOwnerFieldThatDidNotChangeIsNotDone(): void
    {
        $GLOBALS['__go']['pointer_ok'] = false;
        self::assertSame('unavailable', Writer::appointOwner(self::GROUP, self::MEMBER)['outcome']);
        self::assertSame('conflict', Writer::appointOwner(self::GROUP, 70)['outcome'], 'a half-done appointment is only finished for the same member');

        $GLOBALS['__go']['pointer_ok'] = true;
        self::assertSame('done', Writer::appointOwner(self::GROUP, self::MEMBER)['outcome']);
    }

    /** @return array<string, array{string, bool}> what PeepSo's own screens do meanwhile, and whether the next call finds it complete */
    public static function duringTheCall(): array
    {
        return [
            'a second owner'                => ["UPDATE {members} SET gm_user_status = 'member_owner' WHERE gm_user_id = 70 AND gm_group_id = 40", false],
            'the new owner is banned'       => ["UPDATE {members} SET gm_user_status = 'banned' WHERE gm_user_id = 7 AND gm_group_id = 40", false],
            'the new owner is a member'     => ["UPDATE {members} SET gm_user_status = 'member' WHERE gm_user_id = 7 AND gm_group_id = 40", false],
            'the new owner leaves'          => ['DELETE FROM {members} WHERE gm_user_id = 7 AND gm_group_id = 40', false],
            'the owner field goes back'     => ['UPDATE {posts} SET post_author = 0 WHERE ID = 40', true],
        ];
    }

    /** "Done" is only said when both books name the member, and nobody else, after the last write. */
    #[DataProvider('duringTheCall')]
    public function testAChangeAfterThePromotionIsNeverDone(string $change, bool $finishable): void
    {
        $this->member(self::GROUP, self::GONE, 'member_owner');
        $after = null;
        $moved = false;
        $this->db->beforeQuery = function (string $sql) use ($change, &$after, &$moved): void {
            $moved = $moved || preg_match('/^UPDATE \S*posts/', $sql) === 1;
            // The confirming read: every write of the call is behind us.
            if ($moved && preg_match('/^SELECT p\.ID AS id, u\.ID AS owner_id/', $sql) === 1) {
                $this->db->beforeQuery = null;
                $this->sql($change);
                $after = [$this->rows(self::GROUP), $this->pointerOf(self::GROUP)];
            }
        };

        self::assertSame(['outcome' => 'unavailable', 'removed' => [self::GONE]], Writer::appointOwner(self::GROUP, self::MEMBER));

        self::assertNotNull($after);
        self::assertSame($after, [$this->rows(self::GROUP), $this->pointerOf(self::GROUP)], 'what the others did stands');
        self::assertSame([], $GLOBALS['__go']['actions'], 'nobody is announced');
        self::assertSame($finishable ? 'done' : 'conflict', Writer::appointOwner(self::GROUP, self::MEMBER)['outcome']);
    }

    public function testAnOwnerThatCannotBeConfirmedIsNotDone(): void
    {
        $this->during('/^UPDATE \S*posts/', function (): void {
            $this->db->failOn = '/^SELECT DISTINCT gm\.gm_group_id/';
        });
        self::assertSame('unavailable', Writer::appointOwner(self::GROUP, self::MEMBER)['outcome']);
        self::assertSame([], $GLOBALS['__go']['actions']);

        $this->db->failOn = null;
        self::assertSame('done', Writer::appointOwner(self::GROUP, self::MEMBER)['outcome']);
    }

    /** @return array<string, array{string, list<string>}> */
    public static function busyLocks(): array
    {
        return [
            'another appointment in this group' => ['bcc_group_owner_40', []],
            'another write for this member'     => ['bcc_group_member_40_7', ['+bcc_group_owner_40', '-bcc_group_owner_40']],
        ];
    }

    /** @param list<string> $locks */
    #[DataProvider('busyLocks')]
    public function testABusyLockWritesNothing(string $key, array $locks): void
    {
        $GLOBALS['__go']['busy'] = [$key];
        $this->refusedWith('unavailable');
        self::assertSame([], $this->db->log, 'not even a read');
        self::assertSame($locks, $GLOBALS['__go']['locks']);
    }

    public function testNoGroupNoAppointment(): void
    {
        $this->pdo?->exec("INSERT INTO {$this->prefix}posts (ID, post_author, post_type, post_status) VALUES (50, 0, 'peepso-page', 'publish'), (51, 0, 'peepso-group', 'trash')");
        $this->member(50, self::MEMBER);
        $this->member(51, self::MEMBER);
        foreach ([[50, 7], [51, 7], [52, 7], [0, 7], [-1, 7], [self::GROUP, 0], [self::GROUP, -7]] as [$group, $user]) {
            self::assertSame(['outcome' => 'refused', 'removed' => []], Writer::appointOwner($group, $user), "{$group}/{$user}");
        }
        self::assertSame([], $this->writes());
    }

    // ── The reads ────────────────────────────────────────────────────────

    public function testTheListHoldsPublishedGroupsWhoseOwnerHasNoAccount(): void
    {
        $this->group(42, self::RIVAL);                 // has an owner
        $this->group(43, self::GONE);                  // the account is gone
        $this->group(44, 0, 'private');                // an archived Hall
        $this->group(45, 0, 'trash');
        $this->group(46, 0, 'publish', 'peepso-page');
        $this->group(47, 0);

        self::assertSame([40, 41, 43, 47], Groups::ownerlessGroupIds(0, 100));
        self::assertSame([40, 41], Groups::ownerlessGroupIds(0, 2));
        self::assertSame([43, 47], Groups::ownerlessGroupIds(41, 2));
        self::assertSame([], Groups::ownerlessGroupIds(47, 2));
        foreach ([[-1, 5], [0, 0], [0, 101]] as [$after, $limit]) {
            self::assertNull(Groups::ownerlessGroupIds($after, $limit));
        }
        $this->db->failOn = '/./';
        self::assertNull(Groups::ownerlessGroupIds(0, 5), 'a failed read is not an empty list');
    }

    public function testOwnersAreReadFromBothPlaces(): void
    {
        $this->group(42, self::RIVAL, 'private');
        $this->member(42, self::RIVAL, 'member_owner');
        $this->member(42, self::RIVAL, 'member_owner'); // PeepSo has no unique index
        $this->group(43, self::GONE);
        $this->member(43, self::MEMBER, 'member_owner');
        $this->member(43, self::GONE, 'member_owner');
        $this->member(43, 0, 'member_owner');
        $this->group(46, self::RIVAL, 'publish', 'peepso-page');
        $this->member(46, self::RIVAL, 'member_owner');

        $owners = Groups::ownersOrUnknown([42, 43, self::GROUP, 46, 999, 42]);
        self::assertIsArray($owners);
        ksort($owners);
        self::assertSame([
            40 => ['owner_id' => null, 'living_rows' => [], 'gone_rows' => []],
            42 => ['owner_id' => self::RIVAL, 'living_rows' => [self::RIVAL], 'gone_rows' => []],
            43 => ['owner_id' => null, 'living_rows' => [self::MEMBER], 'gone_rows' => [0, self::GONE]],
        ], $owners);
    }

    public function testOwnersThatCouldNotBeReadAreUnknown(): void
    {
        self::assertSame([], Groups::ownersOrUnknown([]));
        self::assertNull(Groups::ownersOrUnknown([self::GROUP, 0]));
        self::assertNull(Groups::ownersOrUnknown(range(1, 101)));
        self::assertCount(2, (array) Groups::ownersOrUnknown(range(1, 100)));
        foreach (['/^SELECT p/', '/^SELECT DISTINCT/'] as $failOn) {
            $this->db->failOn = $failOn;
            self::assertNull(Groups::ownersOrUnknown([self::GROUP]), $failOn);
        }
        $this->db->failOn = null;

        $rows = implode(',', array_map(static fn (int $id): string => "({$id}, 40, 'member_owner')", range(1001, 2001)));
        $this->sql("INSERT INTO {members} (gm_user_id, gm_group_id, gm_user_status) VALUES {$rows}");
        self::assertNull(Groups::ownersOrUnknown([self::GROUP]), 'a list that does not fit is refused, not cut');
    }

    public function testTheWritesRefuseWhatTheyAreNotFor(): void
    {
        $this->member(self::GROUP, self::RIVAL, 'banned');
        foreach ([[0, 40, 'member'], [7, 0, 'member'], [7, 40, 'member_owner'], [7, 40, 'banned'], [7, 40, 'pending_admin'], [7, 40, '']] as [$user, $group, $from]) {
            self::assertFalse(MembershipWrites::promoteToOwner($user, $group, $from));
        }
        self::assertSame(0, MembershipWrites::promoteToOwner(self::RIVAL, self::GROUP, 'member'));
        self::assertFalse(MembershipWrites::deleteOwnerRowOfGoneAccount(-1, self::GROUP));
        self::assertFalse(MembershipWrites::deleteOwnerRowOfGoneAccount(self::GONE, 0));
        self::assertSame(0, MembershipWrites::deleteOwnerRowOfGoneAccount(self::GONE, self::GROUP));
        self::assertSame([[self::MEMBER, 'member'], [self::RIVAL, 'banned'], [70, 'member_manager']], $this->rows(self::GROUP));
    }

    // ── Helpers ──────────────────────────────────────────────────────────

    private function refusedWith(string $outcome, int $userId = self::MEMBER): void
    {
        $rows    = $this->rows(self::GROUP);
        $pointer = $this->pointerOf(self::GROUP);
        $this->db->log = [];

        self::assertSame(['outcome' => $outcome, 'removed' => []], Writer::appointOwner(self::GROUP, $userId));

        self::assertSame([], $this->writes());
        self::assertSame($rows, $this->rows(self::GROUP));
        self::assertSame($pointer, $this->pointerOf(self::GROUP));
        self::assertSame([], $GLOBALS['__go']['actions']);
        self::assertSame([], $GLOBALS['__go']['counted']);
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
