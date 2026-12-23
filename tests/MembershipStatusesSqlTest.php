<?php

declare(strict_types=1);

namespace BCC\Core\Repositories\Tests\MembershipStatuses;

use BCC\Core\Repositories\PeepSoGroupRepository;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** `$wpdb` double: renders placeholders, models query() + last_result + last_error. */
final class StatusesWpdb
{
    public string $prefix = 'wp_';

    public string $last_error = '';

    /** @var list<object> */
    public array $last_result = [];

    /** @var list<string> */
    public array $queries = [];

    /** @var list<object> */
    public array $rows = [];

    public bool $fail = false;

    /** @param mixed ...$args */
    public function prepare(string $query, ...$args): string
    {
        $next = 0;
        $sql  = preg_replace_callback(
            '/%[ds]/',
            static function (array $m) use (&$next, $args): string {
                $value = $args[$next++] ?? '<<UNBOUND>>';
                return $m[0] === '%d' ? (string) (int) $value : "'" . (string) $value . "'";
            },
            $query
        );
        TestCase::assertSame(count($args), $next, 'every bound argument must have a placeholder');
        return (string) preg_replace('/\s+/', ' ', (string) $sql);
    }

    public function query(string $sql): int|false
    {
        $this->queries[]   = $sql;
        $this->last_result = [];
        $this->last_error  = '';
        if ($this->fail) {
            $this->last_error = 'simulated failure';
            return false;
        }
        // $this->rows are in gm_id order. Honour an ORDER BY that puts bans
        // and owner rows first, then the statement's LIMIT, as MySQL would.
        $rows = $this->rows;
        if (str_contains($sql, "ORDER BY (gm_user_status = 'banned') DESC, (gm_user_status = 'member_owner') DESC, gm_id ASC")) {
            $first = static fn (object $r): array => [($r->gm_user_status ?? '') === 'banned', ($r->gm_user_status ?? '') === 'member_owner'];
            usort($rows, static fn (object $a, object $b): int => $first($b) <=> $first($a));
        }
        $rows = preg_match('/LIMIT (\d+)/', $sql, $m) === 1 ? array_slice($rows, 0, (int) $m[1]) : $rows;
        $this->last_result = $rows;
        return count($rows);
    }
}

/**
 * F-244: one bounded read of the viewer's raw membership status per group,
 * so list surfaces can give the same join verdict as the group page. Any
 * status comes back (pending and banned included), and a failed read is
 * null — never [] — so no caller can guess a Join from a failure.
 */
#[CoversMethod(PeepSoGroupRepository::class, 'findUserMembershipStatuses')]
final class MembershipStatusesSqlTest extends TestCase
{
    /** @var mixed */
    private $priorWpdb;

    private StatusesWpdb $wpdb;

    protected function setUp(): void
    {
        $this->priorWpdb = $GLOBALS['wpdb'] ?? null;
        $this->wpdb      = new StatusesWpdb();
        $GLOBALS['wpdb'] = $this->wpdb;
    }

    protected function tearDown(): void
    {
        if ($this->priorWpdb === null) {
            unset($GLOBALS['wpdb']);
        } else {
            $GLOBALS['wpdb'] = $this->priorWpdb;
        }
    }

    public function testOneBoundedQueryForTheUserAndTheGroups(): void
    {
        PeepSoGroupRepository::findUserMembershipStatuses(7, [42, 43, 42, 0, -1]);

        self::assertCount(1, $this->wpdb->queries);
        $sql = $this->wpdb->queries[0];
        self::assertStringContainsString('SELECT gm_group_id, gm_user_status FROM wp_peepso_group_members', $sql);
        self::assertStringContainsString('WHERE gm_user_id = 7 AND gm_group_id IN (42,43)', $sql, 'deduplicated, non-positive ids dropped');
        self::assertStringContainsString('LIMIT 4', $sql, '2 × the two ids');
        $where = (string) strstr((string) strstr($sql, 'WHERE'), 'ORDER BY', true);
        self::assertStringNotContainsString('gm_user_status', $where, 'every status, not only active ones (status only ORDERS the rows)');
    }

    public function testEveryStatusComesBackKeyedByGroup(): void
    {
        $this->wpdb->rows = [
            (object) ['gm_group_id' => '42', 'gm_user_status' => 'member_owner'],
            (object) ['gm_group_id' => '43', 'gm_user_status' => 'pending_admin'],
            (object) ['gm_group_id' => '44', 'gm_user_status' => 'pending_user'],
            (object) ['gm_group_id' => '45', 'gm_user_status' => 'banned'],
        ];

        // A map: callers look groups up by id, so key order is not part of it.
        $statuses = (array) PeepSoGroupRepository::findUserMembershipStatuses(7, [42, 43, 44, 45, 46]);
        ksort($statuses);
        self::assertSame(
            [42 => 'member_owner', 43 => 'pending_admin', 44 => 'pending_user', 45 => 'banned'],
            $statuses
        );
    }

    public function testAGroupWithNoRowIsAbsentNotNull(): void
    {
        self::assertSame([], PeepSoGroupRepository::findUserMembershipStatuses(7, [42]));
    }

    public function testAFailedReadIsNullNeverEmpty(): void
    {
        $this->wpdb->fail = true;

        self::assertNull(PeepSoGroupRepository::findUserMembershipStatuses(7, [42]));
    }

    /**
     * F-354: a pair with a duplicate row gets the same answer whichever row
     * is older — banned over active over anything else, the lowest gm_id
     * (the rows' order) breaking a tie. Still one bounded read.
     *
     * @return array<string, array{list<string>, string}>
     */
    public static function duplicatePairs(): array
    {
        return [
            'stale request, then joined'   => [['pending_admin', 'member'], 'member'],
            'joined, then stale request'   => [['member', 'pending_admin'], 'member'],
            'stale invite beside an owner' => [['pending_user', 'member_owner'], 'member_owner'],
            'read-only is still active'    => [['block_invites', 'member_readonly'], 'member_readonly'],
            'ban over membership'          => [['member', 'banned'], 'banned'],
            'ban over membership, older'   => [['banned', 'member'], 'banned'],
            'two active: lowest gm_id'     => [['member_moderator', 'member'], 'member_moderator'],
            'two inactive: lowest gm_id'   => [['pending_user', 'pending_admin'], 'pending_user'],
        ];
    }

    /** @param list<string> $statuses in gm_id order */
    #[DataProvider('duplicatePairs')]
    public function testADuplicatedPairResolvesDeterministically(array $statuses, string $expected): void
    {
        $this->wpdb->rows = array_map(
            static fn (string $s): object => (object) ['gm_group_id' => '42', 'gm_user_status' => $s],
            $statuses
        );

        self::assertSame([42 => $expected], PeepSoGroupRepository::findUserMembershipStatuses(7, [42]));
        self::assertCount(1, $this->wpdb->queries, 'one read, no follow-up per duplicate');
        self::assertStringContainsString("ORDER BY (gm_user_status = 'banned') DESC, (gm_user_status = 'member_owner') DESC, gm_id ASC", $this->wpdb->queries[0]);
    }

    /**
     * The limit (2 × the ids) is shared by every pair, so three rows on ONE
     * pair could push that pair's own newer ban past it: two member rows
     * fill a limit of 2 and the ban, the last row in gm_id order, is never
     * read, so the group reads as "member" (security review, F-416). Bans
     * are read first, so the ban is inside the window whatever its gm_id.
     */
    public function testANewerBanBehindTwoMemberRowsStillWins(): void
    {
        $this->wpdb->rows = [
            (object) ['gm_group_id' => '42', 'gm_user_status' => 'member'],
            (object) ['gm_group_id' => '42', 'gm_user_status' => 'member'],
            (object) ['gm_group_id' => '42', 'gm_user_status' => 'banned'],
        ];

        self::assertSame([42 => 'banned'], PeepSoGroupRepository::findUserMembershipStatuses(7, [42]));
        self::assertStringContainsString('LIMIT 2', $this->wpdb->queries[0], 'the ban lies beyond a gm_id-ordered limit');
    }

    /** Bans first must not reorder anything else: the gm_id tie-break holds within each class. */
    public function testBansFirstKeepsTheGmIdTieBreakForOtherRows(): void
    {
        $this->wpdb->rows = [
            (object) ['gm_group_id' => '42', 'gm_user_status' => 'member_moderator'],
            (object) ['gm_group_id' => '43', 'gm_user_status' => 'banned'],
            (object) ['gm_group_id' => '42', 'gm_user_status' => 'member'],
        ];

        $statuses = (array) PeepSoGroupRepository::findUserMembershipStatuses(7, [42, 43]);
        ksort($statuses);
        self::assertSame([42 => 'member_moderator', 43 => 'banned'], $statuses);
    }

    public function testOneGroupsDuplicateDoesNotChangeAnother(): void
    {
        $this->wpdb->rows = [
            (object) ['gm_group_id' => '42', 'gm_user_status' => 'pending_admin'],
            (object) ['gm_group_id' => '43', 'gm_user_status' => 'pending_admin'],
            (object) ['gm_group_id' => '42', 'gm_user_status' => 'member'],
        ];

        self::assertSame(
            [42 => 'member', 43 => 'pending_admin'],
            PeepSoGroupRepository::findUserMembershipStatuses(7, [42, 43])
        );
    }

    public function testAtMostTwoHundredGroupsAreAskedFor(): void
    {
        PeepSoGroupRepository::findUserMembershipStatuses(7, range(1, 250));

        preg_match('/gm_group_id IN \(([^)]*)\)/', $this->wpdb->queries[0], $in);
        self::assertCount(200, explode(',', $in[1] ?? ''));
        self::assertStringContainsString('LIMIT 400', $this->wpdb->queries[0]);
    }

    /**
     * No unique (user, group) index: a duplicated pair must not crowd a real
     * group out of the result. The limit leaves room for one duplicate per
     * id, so every group still comes back.
     */
    public function testADuplicatedPairDoesNotHideAnotherGroup(): void
    {
        $ids = range(1, 200);
        // Group 1 has a duplicate row; the double honours the SQL LIMIT.
        $rows = [(object) ['gm_group_id' => '1', 'gm_user_status' => 'member']];
        foreach ($ids as $id) {
            $rows[] = (object) ['gm_group_id' => (string) $id, 'gm_user_status' => 'member'];
        }
        $this->wpdb->rows = $rows;

        $statuses = PeepSoGroupRepository::findUserMembershipStatuses(7, $ids);

        preg_match('/LIMIT (\d+)/', $this->wpdb->queries[0], $m);
        $limit = (int) ($m[1] ?? 0);
        self::assertGreaterThanOrEqual(count($rows), $limit, 'room for every row, duplicate included');
        self::assertCount(200, (array) $statuses, 'group 200 is still read, not "no row"');
        self::assertSame('member', $statuses[200] ?? null);
    }

    public function testNoUserOrNoGroupsRunsNoQuery(): void
    {
        self::assertSame([], PeepSoGroupRepository::findUserMembershipStatuses(0, [42]));
        self::assertSame([], PeepSoGroupRepository::findUserMembershipStatuses(7, []));
        self::assertSame([], $this->wpdb->queries);
    }
}
