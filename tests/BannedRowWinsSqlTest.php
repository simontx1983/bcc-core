<?php

declare(strict_types=1);

namespace BCC\Core\Repositories\Tests;

use BCC\Core\Repositories\PeepSoGroupRepository;
use BCC\Core\Tests\Stubs\PdoWpdb;
use PDO;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\TestCase;

/**
 * One rule for who is a member of a group: a banned row outranks every other
 * row of the same person and group. findUserMemberships(),
 * getUserMemberGroupIds() and the two reads of one group's status answer by
 * it, as findUserMembershipStatuses() does.
 *
 * Runs the real statements on SQLite, or on MySQL / MariaDB when
 * BCC_TEST_DB_PORT is set (with _HOST, _USER, _PASS and _NAME, as in
 * GroupFactsAllRowSqlTest).
 */
#[CoversMethod(PeepSoGroupRepository::class, 'findUserMemberships')]
#[CoversMethod(PeepSoGroupRepository::class, 'getUserMemberGroupIds')]
#[CoversMethod(PeepSoGroupRepository::class, 'getMembershipStatus')]
#[CoversMethod(PeepSoGroupRepository::class, 'getMembershipStatusOrFail')]
final class BannedRowWinsSqlTest extends TestCase
{
    private const USER  = 7;
    private const OTHER = 8;

    /** Every value of PeepSo's gm_user_status. */
    private const STATUSES = [
        'member_readonly', 'member', 'member_moderator', 'member_manager', 'member_owner',
        'pending_user', 'pending_admin', 'banned', 'block_invites',
    ];

    private const OPTIONS = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_STRINGIFY_FETCHES => true];

    private PDO $pdo;

    private string $prefix = 'wp_';

    /** @var mixed */
    private $priorWpdb;

    protected function setUp(): void
    {
        parent::setUp();
        $this->priorWpdb = $GLOBALS['wpdb'] ?? null;
        require_once __DIR__ . '/Stubs/pdo-wpdb.php';

        $port = (string) getenv('BCC_TEST_DB_PORT');
        $port === '' ? $this->openSqlite() : $this->openMysql((int) $port);
        $GLOBALS['wpdb'] = new PdoWpdb($this->pdo, $this->prefix);
    }

    private function openSqlite(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            if (getenv('GITHUB_ACTIONS') === 'true') {
                self::fail('pdo_sqlite is required in CI.');
            }
            self::markTestSkipped('pdo_sqlite is not loaded (run with -d extension=pdo_sqlite).');
        }

        $this->pdo = new PDO('sqlite::memory:', null, null, self::OPTIONS);
        $this->pdo->sqliteCreateFunction('UNIX_TIMESTAMP', static fn (string $time): int => (int) strtotime($time . ' UTC'));
        $this->pdo->exec("CREATE TABLE {$this->prefix}peepso_group_members (gm_id INTEGER PRIMARY KEY, gm_user_id INT, gm_group_id INT, gm_user_status TEXT, gm_joined TEXT)");
    }

    private function openMysql(int $port): void
    {
        if (!extension_loaded('pdo_mysql')) {
            self::markTestSkipped('pdo_mysql is not loaded (run with -d extension=pdo_mysql).');
        }

        $this->prefix = 'brw_' . bin2hex(random_bytes(4)) . '_';
        $this->pdo    = new PDO(
            sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', getenv('BCC_TEST_DB_HOST') ?: '127.0.0.1', $port, getenv('BCC_TEST_DB_NAME') ?: 'bcc_test'),
            getenv('BCC_TEST_DB_USER') ?: 'root',
            getenv('BCC_TEST_DB_PASS') ?: 'root',
            self::OPTIONS
        );
        $this->pdo->exec("SET time_zone = '+00:00'");
        // PeepSo's own columns and indexes.
        $this->pdo->exec("CREATE TABLE {$this->prefix}peepso_group_members (
            gm_id INT(11) UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            gm_user_id BIGINT(20) UNSIGNED NOT NULL,
            gm_group_id BIGINT(20) UNSIGNED NOT NULL,
            gm_user_status ENUM('" . implode("','", self::STATUSES) . "') NOT NULL,
            gm_joined TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX gm_user_id (gm_user_id), INDEX gm_group_id (gm_group_id), INDEX gm_user_status (gm_user_status)
        ) ENGINE=InnoDB");
    }

    protected function tearDown(): void
    {
        if ($this->prefix !== 'wp_') {
            $this->pdo->exec("DROP TABLE {$this->prefix}peepso_group_members");
        }
        if ($this->priorWpdb === null) {
            unset($GLOBALS['wpdb']);
        } else {
            $GLOBALS['wpdb'] = $this->priorWpdb;
        }
        parent::tearDown();
    }

    private function row(int $user, int $group, string $status, string $joined = '2026-12-01 10:00:00'): void
    {
        $this->pdo->prepare("INSERT INTO {$this->prefix}peepso_group_members (gm_user_id, gm_group_id, gm_user_status, gm_joined) VALUES (?, ?, ?, ?)")
            ->execute([$user, $group, $status, $joined]);
    }

    /**
     * Each group holds one combination of one or two rows, in both orders.
     * Both reads list exactly the groups whose best-ranked status is active.
     */
    public function testBothReadsAgreeWithTheRankedStatusForEveryPairOfRows(): void
    {
        $group = 0;
        foreach (self::STATUSES as $first) {
            $this->row(self::USER, ++$group, $first);
            foreach (self::STATUSES as $second) {
                $this->row(self::USER, ++$group, $first);
                $this->row(self::USER, $group, $second);
            }
        }
        $ids      = range(1, $group);
        $statuses = PeepSoGroupRepository::findUserMembershipStatuses(self::USER, $ids);
        self::assertIsArray($statuses);
        self::assertCount(90, $statuses);
        $expected = array_keys(array_filter($statuses, static fn (string $s): bool => str_starts_with($s, 'member')));
        sort($expected);

        $listed = array_keys(PeepSoGroupRepository::findUserMemberships(self::USER, $ids));
        sort($listed);
        self::assertSame($expected, $listed);

        $own = PeepSoGroupRepository::getUserMemberGroupIds(self::USER, 500);
        sort($own);
        self::assertSame($expected, $own);
    }

    /** Of two active rows the higher-ranked one is answered, then the older one, and a group is listed once. */
    public function testTwoActiveRowsAreOneMembership(): void
    {
        $this->row(self::USER, 1, 'member', '2026-12-01 10:00:00');
        $this->row(self::USER, 1, 'member_owner', '2026-12-05 10:00:00');
        $this->row(self::USER, 2, 'member_readonly', '2026-12-02 10:00:00');
        $this->row(self::USER, 2, 'member', '2026-12-03 10:00:00');

        $rows = PeepSoGroupRepository::findUserMemberships(self::USER, [1, 2]);
        self::assertSame('member_owner', $rows[1]->user_status);
        self::assertSame('member_readonly', $rows[2]->user_status);
        self::assertSame([1, 2], PeepSoGroupRepository::getUserMemberGroupIds(self::USER));
    }

    /** Bans do not use up the 200 memberships one call answers. */
    public function testBansTakeNoPlaceInTheLongestAnswer(): void
    {
        foreach (range(1, 210) as $group) {
            $this->row(self::USER, $group, 'member');
        }
        foreach (range(1, 5) as $group) {
            $this->row(self::USER, $group, 'banned');
        }

        self::assertSame(range(6, 205), array_keys(PeepSoGroupRepository::findUserMemberships(self::USER, range(1, 210))));
        self::assertCount(200, PeepSoGroupRepository::getUserMemberGroupIds(self::USER));
    }

    /**
     * The role a list shows is the role the actions go by: for every one or
     * two rows, in both orders, findUserMemberships() answers the status that
     * the batched read and the write doors' own read pick.
     */
    public function testTheAnsweredRoleIsTheOneTheActionsGoBy(): void
    {
        $group = 0;
        foreach (self::STATUSES as $first) {
            foreach ([null, ...self::STATUSES] as $second) {
                $this->row(self::USER, ++$group, $first);
                if ($second !== null) {
                    $this->row(self::USER, $group, $second);
                }
            }
        }
        $ids     = range(1, $group);
        $listed  = PeepSoGroupRepository::findUserMemberships(self::USER, $ids);
        $batched = PeepSoGroupRepository::findUserMembershipStatuses(self::USER, $ids);

        $compared = 0;
        foreach ($ids as $id) {
            $door = PeepSoGroupRepository::getMembershipStatusOrFail(self::USER, $id);
            self::assertSame($door, $batched[$id] ?? null);
            self::assertSame($door, PeepSoGroupRepository::getMembershipStatus(self::USER, $id));
            if (isset($listed[$id])) {
                self::assertSame($door, $listed[$id]->user_status);
                ++$compared;
            } else {
                self::assertFalse(str_starts_with((string) $door, 'member'), 'only a group without an active role is left out');
            }
        }
        self::assertGreaterThan(50, $compared);
    }

    /**
     * Each read stops after some rows of a pair, so a ban has to come first:
     * here it is newer than two, and than ten, active rows.
     */
    public function testANewerBanIsSeenBehindAnyNumberOfActiveRows(): void
    {
        foreach ([1 => 2, 2 => 10] as $group => $active) {
            for ($i = 0; $i < $active; ++$i) {
                $this->row(self::USER, $group, 'member');
            }
            $this->row(self::USER, $group, 'banned');

            $this->assertEveryReadAnswers('banned', $group);
        }
        self::assertSame([], PeepSoGroupRepository::getUserMemberGroupIds(self::USER));
    }

    /**
     * The same for an owner row behind two and behind ten others: every read
     * answers the owner. Beside a ban it answers the ban, in either order.
     */
    public function testANewerOwnerRowIsSeenAndABanStillOutranksIt(): void
    {
        foreach ([1 => 2, 2 => 10] as $group => $others) {
            for ($i = 0; $i < $others; ++$i) {
                $this->row(self::USER, $group, 'member');
            }
            $this->row(self::USER, $group, 'member_owner');
            $this->assertEveryReadAnswers('member_owner', $group);
        }

        $this->row(self::USER, 3, 'member_owner');
        $this->row(self::USER, 3, 'banned');
        $this->assertEveryReadAnswers('banned', 3);
        $this->row(self::USER, 4, 'banned');
        $this->row(self::USER, 4, 'member_owner');
        $this->assertEveryReadAnswers('banned', 4);

        self::assertEqualsCanonicalizing([1, 2], PeepSoGroupRepository::getUserMemberGroupIds(self::USER));
    }

    private function assertEveryReadAnswers(string $status, int $group): void
    {
        $listed = PeepSoGroupRepository::findUserMemberships(self::USER, [$group]);
        self::assertSame($status === 'banned' ? null : $status, $listed[$group]->user_status ?? null);
        self::assertSame([$group => $status], PeepSoGroupRepository::findUserMembershipStatuses(self::USER, [$group]));
        self::assertSame($status, PeepSoGroupRepository::getMembershipStatus(self::USER, $group));
        self::assertSame($status, PeepSoGroupRepository::getMembershipStatusOrFail(self::USER, $group));
    }

    /**
     * A query that wpdb refuses before it starts leaves the rows of the one
     * before in place. None of the reads may answer with those.
     */
    public function testARefusedQueryNeverAnswersWithTheRowsOfTheOneBefore(): void
    {
        $this->row(self::USER, 1, 'member');
        $wpdb = $GLOBALS['wpdb'];
        self::assertInstanceOf(PdoWpdb::class, $wpdb);

        self::assertSame([1], array_keys(PeepSoGroupRepository::findUserMemberships(self::USER, [1])));
        $wpdb->refuse = true;
        self::assertSame([], PeepSoGroupRepository::findUserMemberships(self::OTHER, [1]));

        $wpdb->refuse = false;
        self::assertSame([1], PeepSoGroupRepository::getUserMemberGroupIds(self::USER));
        $wpdb->refuse = true;
        self::assertSame([], PeepSoGroupRepository::getUserMemberGroupIds(self::OTHER));

        $wpdb->refuse = false;
        self::assertSame('member', PeepSoGroupRepository::getMembershipStatus(self::USER, 1));
        $wpdb->refuse = true;
        self::assertNull(PeepSoGroupRepository::getMembershipStatus(self::OTHER, 1));
        self::assertFalse(PeepSoGroupRepository::getMembershipStatusOrFail(self::OTHER, 1));
    }

    /** Only a ban of the same person in the same group counts. */
    public function testABanElsewhereChangesNothing(): void
    {
        $this->row(self::USER, 1, 'member');
        $this->row(self::OTHER, 1, 'banned');
        $this->row(self::USER, 2, 'banned');

        self::assertSame([1], array_keys(PeepSoGroupRepository::findUserMemberships(self::USER, [1, 2])));
        self::assertSame([1], PeepSoGroupRepository::getUserMemberGroupIds(self::USER));
    }

    /** The rest of both answers is as it was: the fields, the order and the limit. */
    public function testFieldsOrderAndLimitAreUnchanged(): void
    {
        $this->row(self::USER, 1, 'member', '2026-12-01 10:00:00');
        $this->row(self::USER, 2, 'member_owner', '2026-12-03 10:00:00');
        $this->row(self::USER, 3, 'member_readonly', '2026-12-02 10:00:00');
        $this->row(self::USER, 4, 'banned', '2026-12-04 10:00:00');
        $this->row(self::USER, 4, 'member', '2026-12-04 10:00:00');

        self::assertSame([2, 3, 1], PeepSoGroupRepository::getUserMemberGroupIds(self::USER));
        self::assertSame([2, 3], PeepSoGroupRepository::getUserMemberGroupIds(self::USER, 2), 'a banned group takes no place in the limit');

        $rows = PeepSoGroupRepository::findUserMemberships(self::USER, [2]);
        self::assertEquals(
            [2 => (object) ['group_id' => '2', 'joined_at' => '2026-12-03 10:00:00', 'gm_joined_utc' => '1796292000', 'user_status' => 'member_owner']],
            $rows
        );
    }
}
