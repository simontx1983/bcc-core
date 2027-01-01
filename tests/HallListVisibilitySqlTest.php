<?php

declare(strict_types=1);

namespace BCC\Core\Repositories\Tests;

use BCC\Core\Repositories\PeepSoGroupPrivacy;
use BCC\Core\Repositories\PeepSoGroupRepository;
use BCC\Core\Tests\Stubs\PdoWpdb;
use PDO;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The Hall list and its total hold the same Halls: published, and not secret
 * ({@see PeepSoGroupPrivacy::notSecretSql()}), unless the caller asks for all.
 * One Hall, by name or by id, is found for a person who may see it.
 *
 * Runs the real statements on SQLite, or on MySQL / MariaDB when
 * BCC_TEST_DB_PORT is set (with _HOST, _USER, _PASS and _NAME, as in
 * BannedRowWinsSqlTest).
 */
#[CoversMethod(PeepSoGroupRepository::class, 'listHallsOrUnknown')]
#[CoversMethod(PeepSoGroupRepository::class, 'countHallsOrUnknown')]
#[CoversMethod(PeepSoGroupRepository::class, 'findHallBySlugOrUnknown')]
#[CoversMethod(PeepSoGroupRepository::class, 'findHallByIdOrUnknown')]
final class HallListVisibilitySqlTest extends TestCase
{
    private const CHAIN   = 7;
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
            $this->prefix = 'hlv_' . bin2hex(random_bytes(4)) . '_';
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
        $GLOBALS['wpdb'] = new PdoWpdb($this->pdo, $this->prefix);

        $this->hall(1, 'Alpha Hall', ['0']);
        $this->hall(2, 'Beta Hall', []);          // no privacy row: open
        $this->hall(3, 'Gamma Hall', ['1']);      // closed: everybody may see that it exists
        $this->hall(4, 'Delta Hall', ['2']);
        $this->hall(5, 'Epsilon Hall', ['0', '2']); // any secret row counts
        $this->hall(6, 'Zeta Hall', ['0'], 'draft');
        $this->pdo->exec("INSERT INTO {$this->prefix}peepso_group_members VALUES (1, 51, 1, 'member'), (2, 52, 1, 'member_owner'), (3, 53, 1, 'banned'), (4, 51, 4, 'member')");
        $this->pdo->exec("INSERT INTO {$this->prefix}peepso_group_members VALUES (5, 52, 4, 'member_owner'), (6, 54, 4, 'pending_user'), (7, 55, 4, 'pending_admin'), (8, 53, 4, 'member'), (9, 53, 4, 'banned'), (10, 0, 4, 'member'), (11, 56, 5, 'member'), (12, 56, 1, 'banned')");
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

    /** @param list<string> $privacy one `peepso_group_privacy` row per value */
    private function hall(int $id, string $title, array $privacy, string $status = 'publish'): void
    {
        $this->pdo->prepare("INSERT INTO {$this->prefix}posts VALUES (?, 'peepso-group', ?, ?, ?)")
            ->execute([$id, $status, strtolower(str_replace(' ', '-', $title)), $title]);
        $meta = $this->pdo->prepare("INSERT INTO {$this->prefix}postmeta VALUES (?, ?, ?)");
        $meta->execute([$id, '_bcc_group_kind', 'hall']);
        $meta->execute([$id, '_bcc_chain_tag', (string) self::CHAIN]);
        foreach ($privacy as $value) {
            $meta->execute([$id, PeepSoGroupPrivacy::META_KEY, $value]);
        }
    }

    /** @return iterable<string, array{0: int|null, 1: string, 2: list<int>}> */
    public static function filters(): iterable
    {
        yield 'every Hall'      => [null, '', [1, 2, 3]];
        yield 'the Halls of a chain' => [self::CHAIN, '', [1, 2, 3]];
        yield 'another chain'   => [self::CHAIN + 1, '', []];
        yield 'by name'         => [null, 'Alpha', [1]];
        yield 'by a hidden name' => [self::CHAIN, 'Delta', []];
    }

    /** @param list<int> $expected */
    #[DataProvider('filters')]
    public function testTheListAndItsTotalHoldPublishedHallsThatAreNotSecret(?int $chainId, string $name, array $expected): void
    {
        $rows = PeepSoGroupRepository::listHallsOrUnknown($chainId, 0, 20, $name);

        self::assertIsArray($rows);
        self::assertSame($expected, array_map(static fn (object $row): int => (int) $row->id, $rows));
        self::assertSame(count($expected), PeepSoGroupRepository::countHallsOrUnknown($chainId, $name));
    }

    /** Left out before the page is cut, so no page comes back short; the member count is as before. */
    public function testPagesAreFullAndMembersCountedOnce(): void
    {
        $titles = static fn (array $rows): array => array_map(static fn (object $row): string => (string) $row->post_title, $rows);

        self::assertSame(['Alpha Hall', 'Beta Hall'], $titles(PeepSoGroupRepository::listHalls(null, 0, 2)));
        self::assertSame(['Gamma Hall'], $titles(PeepSoGroupRepository::listHalls(null, 2, 2)));
        self::assertSame(['2', '0', '0'], array_map(
            static fn (object $row): string => (string) $row->member_count,
            PeepSoGroupRepository::listHalls(null, 0, 20)
        ));
    }

    /** The option adds the secret Halls to the page and to its total, and nothing else. */
    public function testAllPublishedHallsWhenTheCallerAsksForThem(): void
    {
        $ids = static fn (?array $rows): array => array_map(static fn (object $row): int => (int) $row->id, $rows ?? []);

        self::assertSame([1, 2, 4, 5, 3], $ids(PeepSoGroupRepository::listHallsOrUnknown(null, 0, 20, '', null, true)));
        self::assertSame(5, PeepSoGroupRepository::countHallsOrUnknown(null, '', null, true));
        self::assertSame([4], $ids(PeepSoGroupRepository::listHallsOrUnknown(self::CHAIN, 0, 20, 'Delta', null, true)));
        self::assertSame(1, PeepSoGroupRepository::countHallsOrUnknown(self::CHAIN, 'Delta', null, true));
    }

    /** @return iterable<string, array{0: int|null, 1: list<int>}> */
    public static function viewers(): iterable
    {
        yield 'no viewer asked about'       => [null, [1, 2, 3, 4, 5]];
        yield 'signed out'                  => [0, [1, 2, 3]];
        yield 'a member who is in neither'  => [99, [1, 2, 3]];
        yield 'a member of Delta'           => [51, [1, 2, 3, 4]];
        yield 'the owner of Delta'          => [52, [1, 2, 3, 4]];
        yield 'invited to Delta'            => [54, [1, 2, 3, 4]];
        yield 'only asked to join Delta'    => [55, [1, 2, 3]];
        yield 'banned from Delta, with an old member row' => [53, [1, 2, 3]];
        yield 'a member of Epsilon who is banned from Alpha' => [56, [1, 2, 3, 5]];
    }

    /** @param list<int> $found */
    #[DataProvider('viewers')]
    public function testOneHallIsFoundForThePeopleWhoMaySeeIt(?int $viewer, array $found): void
    {
        $names = [1 => 'alpha-hall', 2 => 'beta-hall', 3 => 'gamma-hall', 4 => 'delta-hall', 5 => 'epsilon-hall', 6 => 'zeta-hall', 7 => 'no-such-hall'];

        foreach ($names as $id => $slug) {
            $bySlug = PeepSoGroupRepository::findHallBySlugOrUnknown($slug, $viewer);
            $byId   = PeepSoGroupRepository::findHallByIdOrUnknown($id, $viewer);

            self::assertEquals($bySlug, $byId, $slug);
            if (in_array($id, $found, true)) {
                self::assertIsObject($bySlug, $slug);
                self::assertSame((string) $id, (string) $bySlug->id);
            } else {
                self::assertNull($bySlug, $slug);
            }
        }
    }

    /** The visibility rule must not change what is counted. */
    public function testTheMemberCountIsTheSameForEveryViewer(): void
    {
        foreach ([null, 51, 52, 54] as $viewer) {
            $hall = PeepSoGroupRepository::findHallByIdOrUnknown(4, $viewer);

            self::assertIsObject($hall);
            self::assertSame('4', (string) $hall->member_count);
        }
    }

    /** A failed read is the same answer for every Hall, there or not. */
    public function testAFailedReadIsUnknownForEveryHall(): void
    {
        $GLOBALS['wpdb']->failOn = '/SELECT/';

        foreach ([1, 4, 7] as $id) {
            self::assertFalse(PeepSoGroupRepository::findHallByIdOrUnknown($id, 99));
        }
        foreach (['alpha-hall', 'delta-hall', 'no-such-hall'] as $slug) {
            self::assertFalse(PeepSoGroupRepository::findHallBySlugOrUnknown($slug, 99));
        }
        self::assertNull(PeepSoGroupRepository::listHallsOrUnknown(null, 0, 20, '', null, true));
        self::assertNull(PeepSoGroupRepository::countHallsOrUnknown(null, '', null, true));
    }
}
