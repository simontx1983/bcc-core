<?php

declare(strict_types=1);

namespace BCC\Core\Repositories\Tests;

use BCC\Core\Repositories\PeepSoGroupRepository;
use BCC\Core\Tests\Stubs\PdoWpdb;
use PDO;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The staff list of communities: each has one kind, and the counts are the
 * list's.
 *
 * Runs the real statements on SQLite, or on MySQL / MariaDB when
 * BCC_TEST_DB_PORT is set (with _HOST, _USER, _PASS and _NAME, as in
 * BannedRowWinsSqlTest).
 */
#[CoversMethod(PeepSoGroupRepository::class, 'listCommunitiesOrUnknown')]
#[CoversMethod(PeepSoGroupRepository::class, 'communityCountsOrUnknown')]
final class CommunitiesByKindSqlTest extends TestCase
{
    private const OPTIONS = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_STRINGIFY_FETCHES => true];

    private PDO $pdo;

    private PdoWpdb $wpdb;

    private string $prefix = 'wp_';

    /** @var mixed */
    private $priorWpdb;

    protected function setUp(): void
    {
        parent::setUp();
        $this->priorWpdb = $GLOBALS['wpdb'] ?? null;
        require_once __DIR__ . '/Stubs/pdo-wpdb.php';

        $port   = (string) getenv('BCC_TEST_DB_PORT');
        $driver = $port === '' ? 'pdo_sqlite' : 'pdo_mysql';
        if (!extension_loaded($driver)) {
            if (getenv('GITHUB_ACTIONS') === 'true') {
                self::fail("{$driver} is required in CI.");
            }
            self::markTestSkipped("{$driver} is not loaded (run with -d extension={$driver}).");
        }

        if ($port === '') {
            $this->pdo = new PDO('sqlite::memory:', null, null, self::OPTIONS);
        } else {
            $this->prefix = 'cbk_' . bin2hex(random_bytes(4)) . '_';
            $this->pdo    = new PDO(
                sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', getenv('BCC_TEST_DB_HOST') ?: '127.0.0.1', (int) $port, getenv('BCC_TEST_DB_NAME') ?: 'bcc_test'),
                getenv('BCC_TEST_DB_USER') ?: 'root',
                getenv('BCC_TEST_DB_PASS') ?: 'root',
                self::OPTIONS
            );
        }
        $this->pdo->exec("CREATE TABLE {$this->prefix}posts (ID INT PRIMARY KEY, post_type VARCHAR(20), post_status VARCHAR(20), post_name VARCHAR(200), post_title TEXT)");
        $this->pdo->exec("CREATE TABLE {$this->prefix}postmeta (post_id INT, meta_key VARCHAR(255), meta_value TEXT)");
        $this->pdo->exec("CREATE TABLE {$this->prefix}peepso_group_members (gm_id INT PRIMARY KEY, gm_user_id INT, gm_group_id INT, gm_user_status VARCHAR(20))");
        $GLOBALS['wpdb'] = $this->wpdb = new PdoWpdb($this->pdo, $this->prefix);

        $this->community(1, 'A plain one', []);
        $this->community(2, 'B empty word', ['']);
        $this->community(3, 'C hall', ['hall']);
        $this->community(4, 'D hall twice', ['hall', 'hall']);
        $this->community(5, 'E holders', ['holders'], 'unpublish');
        $this->community(6, 'F delegators', ['delegators']);
        $this->community(7, 'G two', ['hall', 'holders']);
        $this->community(8, 'H empty and holders', ['', 'holders']);
        $this->community(9, 'I unknown', ['project']);
        $this->community(10, 'J big letter', ['Hall']);
        $this->community(11, 'K system', ['system']);
        $this->community(12, 'L archived hall', ['hall'], 'private');
        $this->community(13, 'M in the trash', ['hall'], 'trash');
        $this->community(14, 'N started', [], 'auto-draft');
        $this->community(15, 'O a page', ['hall'], 'publish', 'peepso-page');
        $this->community(17, 'P no value', []);
        $this->pdo->exec("INSERT INTO {$this->prefix}postmeta VALUES (1, 'peepso_group_privacy', '2'), (1, '_other', 'hall'), (17, '_bcc_group_kind', NULL)");
        $this->pdo->exec("INSERT INTO {$this->prefix}peepso_group_members VALUES (1, 51, 3, 'member_owner'), (2, 52, 3, 'member'), (3, 53, 3, 'banned'), (4, 54, 3, 'pending_user'), (5, 51, 4, 'member')");
    }

    protected function tearDown(): void
    {
        if ($this->prefix !== 'wp_') {
            foreach (['posts', 'postmeta', 'peepso_group_members'] as $table) {
                $this->pdo->exec("DROP TABLE {$this->prefix}{$table}");
            }
        }
        if ($this->priorWpdb === null) {
            unset($GLOBALS['wpdb']);
        } else {
            $GLOBALS['wpdb'] = $this->priorWpdb;
        }
        parent::tearDown();
    }

    /** @param list<string> $kinds one kind row per value */
    private function community(int $id, string $title, array $kinds, string $status = 'publish', string $type = 'peepso-group'): void
    {
        $this->pdo->prepare("INSERT INTO {$this->prefix}posts VALUES (?, ?, ?, ?, ?)")
            ->execute([$id, $type, $status, strtolower(str_replace(' ', '-', $title)), $title]);
        $meta = $this->pdo->prepare("INSERT INTO {$this->prefix}postmeta VALUES (?, '_bcc_group_kind', ?)");
        foreach ($kinds as $kind) {
            $meta->execute([$id, $kind]);
        }
    }

    /**
     * @param list<object>|null $rows
     * @return array<int, string> id => kind
     */
    private static function kinds(?array $rows): array
    {
        self::assertIsArray($rows);

        return array_combine(
            array_map(static fn (object $row): int => (int) $row->id, $rows),
            array_map(static fn (object $row): string => (string) $row->kind, $rows)
        );
    }

    public function testEveryCommunityHasOneKind(): void
    {
        $rows = PeepSoGroupRepository::listCommunitiesOrUnknown([], 0, 100);

        self::assertSame([
            1 => 'member', 2 => 'member', 3 => 'hall', 4 => 'hall', 5 => 'holders', 6 => 'delegators',
            7 => 'two_kinds', 8 => 'two_kinds', 9 => 'unknown_kind', 10 => 'unknown_kind', 11 => 'system', 12 => 'hall',
            17 => 'member',
        ], self::kinds($rows));
        self::assertSame(['publish', 'unpublish', 'private'], [$rows[0]->post_status, $rows[4]->post_status, $rows[11]->post_status]);
        self::assertSame(['a-plain-one', 'A plain one'], [$rows[0]->post_name, $rows[0]->post_title]);
    }

    /** @return iterable<string, array{0: list<string>, 1: string, 2: list<int>}> */
    public static function filters(): iterable
    {
        yield 'everything'         => [[], '', [1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 17]];
        yield 'Halls'              => [['hall'], '', [3, 4, 12]];
        yield 'NFT holders'        => [['holders'], '', [5]];
        yield 'validator stakers'  => [['delegators'], '', [6]];
        yield 'made by members'    => [['member'], '', [1, 2, 17]];
        yield 'kind unclear'       => [['two_kinds', 'unknown_kind'], '', [7, 8, 9, 10]];
        yield 'a name'             => [[], 'hall', [3, 4, 12]];
        yield 'a name and a kind'  => [['holders'], 'hall', []];
        yield 'a percent sign'     => [[], '%', []];
    }

    /**
     * @param list<string> $kinds
     * @param list<int>    $expected
     */
    #[DataProvider('filters')]
    public function testTheCountsAreTheLists(array $kinds, string $name, array $expected): void
    {
        self::assertSame($expected, array_keys(self::kinds(PeepSoGroupRepository::listCommunitiesOrUnknown($kinds, 0, 100, $name))));

        $counts = PeepSoGroupRepository::communityCountsOrUnknown($name);
        self::assertIsArray($counts);
        self::assertSame(PeepSoGroupRepository::COMMUNITY_KINDS, array_keys($counts), 'a kind nobody has is there with 0');
        self::assertSame(count($expected), array_sum($kinds === [] ? $counts : array_intersect_key($counts, array_flip($kinds))));
    }

    public function testOneReadForAPageAndMembersCountedForItsRows(): void
    {
        $this->community(16, 'C hall', ['hall']); // the same title: the id decides
        $this->wpdb->log = [];

        $rows = PeepSoGroupRepository::listCommunitiesOrUnknown(['hall'], 0, 3);
        self::assertSame([3, 16, 4], array_keys(self::kinds($rows)));
        self::assertSame(['2', '0', '1'], array_map(static fn (object $row): string => (string) $row->member_count, $rows ?? []), 'no banned and no invited ones');
        self::assertCount(1, $this->wpdb->log);
        self::assertSame([12], array_keys(self::kinds(PeepSoGroupRepository::listCommunitiesOrUnknown(['hall'], 3, 3))));
    }

    public function testAFailedReadIsNotAnEmptyList(): void
    {
        $this->wpdb->failOn = '/SELECT/';
        self::assertNull(PeepSoGroupRepository::listCommunitiesOrUnknown([], 0, 30));
        self::assertNull(PeepSoGroupRepository::communityCountsOrUnknown());
    }

    public function testArgumentsOutOfRangeAreRefusedWithoutARead(): void
    {
        self::assertNull(PeepSoGroupRepository::listCommunitiesOrUnknown([], -1, 30));
        self::assertNull(PeepSoGroupRepository::listCommunitiesOrUnknown([], 0, 0));
        self::assertNull(PeepSoGroupRepository::listCommunitiesOrUnknown([], 0, PeepSoGroupRepository::COMMUNITIES_PAGE_MAX + 1));
        self::assertNull(PeepSoGroupRepository::listCommunitiesOrUnknown(['project'], 0, 30));
        self::assertSame([], $this->wpdb->log);
    }
}
