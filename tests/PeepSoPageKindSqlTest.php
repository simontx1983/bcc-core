<?php

declare(strict_types=1);

namespace BCC\Core\Repositories\Tests;

use BCC\Core\Repositories\PeepSoPageRepository;
use BCC\Core\Tests\Stubs\PdoWpdb;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

if (!\defined('ARRAY_A')) {
    // WordPress defines ARRAY_A as the literal string 'ARRAY_A'.
    \define('ARRAY_A', 'ARRAY_A');
}

/**
 * The member badges and the directory's `?type=` filter read a page's kind
 * from its stored `_bcc_page_type`, and both by the same rule. This RUNS
 * both statements:
 *   - SQLite, always (⚠ FAILS, not skips, in GitHub Actions without
 *     pdo_sqlite);
 *   - MySQL or MariaDB, opt-in: BCC_TEST_DB_PORT (with _HOST, _USER, _PASS,
 *     _NAME) and pdo_mysql, on real tables under a random prefix.
 */
#[CoversClass(PeepSoPageRepository::class)]
final class PeepSoPageKindSqlTest extends TestCase
{
    private const OWNER = 7;
    private const OTHER = 8;
    private const PAGE  = 101;

    private const NONE = ['validator' => 0, 'project' => 0, 'nft' => 0, 'dao' => 0];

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
        $this->pdo->exec("CREATE TABLE {$this->prefix}posts (ID INTEGER PRIMARY KEY, post_type TEXT, post_status TEXT)");
        $this->pdo->exec("CREATE TABLE {$this->prefix}postmeta (meta_id INTEGER PRIMARY KEY, post_id INT, meta_key TEXT, meta_value TEXT)");
        $this->pdo->exec("CREATE TABLE {$this->prefix}peepso_page_members (pm_id INTEGER PRIMARY KEY, pm_user_id INT, pm_page_id INT, pm_user_status TEXT)");
    }

    private function openMysql(int $port): void
    {
        if (!extension_loaded('pdo_mysql')) {
            self::markTestSkipped('pdo_mysql is not loaded (run with -d extension=pdo_mysql).');
        }

        $this->prefix = 'pkd_' . bin2hex(random_bytes(4)) . '_';
        $this->pdo    = new PDO(
            sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', getenv('BCC_TEST_DB_HOST') ?: '127.0.0.1', $port, getenv('BCC_TEST_DB_NAME') ?: 'bcc_test'),
            getenv('BCC_TEST_DB_USER') ?: 'root',
            getenv('BCC_TEST_DB_PASS') ?: 'root',
            self::OPTIONS
        );
        // The strictest grouping rule a server can have.
        $this->pdo->exec("SET SESSION sql_mode = 'ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES'");
        $this->pdo->exec("CREATE TABLE {$this->prefix}posts (ID BIGINT UNSIGNED NOT NULL PRIMARY KEY, post_type VARCHAR(20), post_status VARCHAR(20))");
        $this->pdo->exec("CREATE TABLE {$this->prefix}postmeta (meta_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, post_id BIGINT UNSIGNED NOT NULL, meta_key VARCHAR(255), meta_value LONGTEXT, INDEX post_id (post_id), INDEX meta_key (meta_key(191)))");
        $this->pdo->exec("CREATE TABLE {$this->prefix}peepso_page_members (pm_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, pm_user_id BIGINT UNSIGNED NOT NULL, pm_page_id BIGINT UNSIGNED NOT NULL, pm_user_status VARCHAR(32) NOT NULL, INDEX pm_user_id (pm_user_id), INDEX pm_page_id (pm_page_id), INDEX pm_user_status (pm_user_status))");
    }

    protected function tearDown(): void
    {
        if ($this->prefix !== 'wp_') {
            $this->pdo->exec("DROP TABLE {$this->prefix}posts, {$this->prefix}postmeta, {$this->prefix}peepso_page_members");
        }
        if ($this->priorWpdb === null) {
            unset($GLOBALS['wpdb']);
        } else {
            $GLOBALS['wpdb'] = $this->priorWpdb;
        }
        parent::tearDown();
    }

    /** @return iterable<string, array{0: list<string>, 1: string|null}> stored kinds in the order written, the type counted */
    public static function kinds(): iterable
    {
        yield 'validator'                         => [['validator'], 'validator'];
        yield 'builder is a project'              => [['builder'], 'project'];
        yield 'nft'                               => [['nft'], 'nft'];
        yield 'none is a project'                 => [[], 'project'];
        yield 'empty is a project'                => [[''], 'project'];
        yield 'the first of two counts, once'     => [['validator', 'nft'], 'validator'];
        yield 'the first of two, the other way'   => [['nft', 'validator'], 'nft'];
        yield 'an empty first row is a project'   => [['', 'validator'], 'project'];
        yield 'an unknown kind has no badge'      => [['shop'], null];
        yield 'dao is not a stored kind'          => [['dao'], null];
        yield 'another spelling is another kind'  => [['Validator'], null];
    }

    /** @param list<string> $stored */
    #[DataProvider('kinds')]
    public function testBadgeAndFilterFollowTheStoredKind(array $stored, ?string $type): void
    {
        $this->page(self::PAGE, $stored);
        $this->member(self::OWNER, self::PAGE, 'member_owner');
        $this->member(self::OTHER, self::PAGE, 'member');

        $mine = self::NONE;
        if ($type !== null) {
            $mine[$type] = 1;
        }
        self::assertSame(
            [self::OWNER => $mine, self::OTHER => self::NONE],
            PeepSoPageRepository::getOwnedPageTypeCountsForUsers([self::OWNER, self::OTHER])
        );
        foreach (array_keys(self::NONE) as $asked) {
            self::assertSame(
                $asked === $type ? [self::OWNER] : [],
                PeepSoPageRepository::getUserIdsOwningPagesOfType($asked),
                "?type={$asked}"
            );
        }
        self::assertSame('', $GLOBALS['wpdb']->last_error);
    }

    public function testEachPageCountsForItsOwnerAndAnOwnerIsListedOnce(): void
    {
        $this->page(101, ['validator']);
        $this->page(102, ['validator']);
        $this->page(103, ['nft']);
        $this->page(104, ['validator']);
        $this->member(self::OWNER, 101, 'member_owner');
        $this->member(self::OWNER, 102, 'member_owner');
        $this->member(self::OWNER, 103, 'member_owner');
        $this->member(self::OTHER, 104, 'member_owner');
        $this->page(105, ['VALIDATOR']);
        $this->member(self::OWNER, 105, 'member_owner');

        self::assertSame(
            [
                self::OWNER => ['validator' => 2, 'project' => 0, 'nft' => 1, 'dao' => 0],
                self::OTHER => ['validator' => 1, 'project' => 0, 'nft' => 0, 'dao' => 0],
            ],
            PeepSoPageRepository::getOwnedPageTypeCountsForUsers([self::OWNER, self::OTHER])
        );
        $listed = PeepSoPageRepository::getUserIdsOwningPagesOfType('validator');
        sort($listed);
        self::assertSame([self::OWNER, self::OTHER], $listed);
        self::assertSame([self::OWNER], PeepSoPageRepository::getUserIdsOwningPagesOfType('nft'));
    }

    /** Only a published page that is not secret counts, whatever its kind. */
    public function testADraftOrSecretPageHasNoBadge(): void
    {
        $this->page(101, ['validator'], 'draft');
        $this->page(102, ['validator']);
        $this->meta(102, 'peepso_page_privacy', '2');
        $this->member(self::OWNER, 101, 'member_owner');
        $this->member(self::OWNER, 102, 'member_owner');

        self::assertSame([self::OWNER => self::NONE], PeepSoPageRepository::getOwnedPageTypeCountsForUsers([self::OWNER]));
        self::assertSame([], PeepSoPageRepository::getUserIdsOwningPagesOfType('validator'));
    }

    // ── fixture ─────────────────────────────────────────────────────────

    /** @param list<string> $kinds */
    private function page(int $id, array $kinds, string $status = 'publish'): void
    {
        $this->pdo->prepare("INSERT INTO {$this->prefix}posts (ID, post_type, post_status) VALUES (?, 'peepso-page', ?)")->execute([$id, $status]);
        $this->meta($id, '_other_meta', 'nft');
        foreach ($kinds as $kind) {
            $this->meta($id, '_bcc_page_type', $kind);
        }
    }

    private function meta(int $page, string $key, string $value): void
    {
        $this->pdo->prepare("INSERT INTO {$this->prefix}postmeta (post_id, meta_key, meta_value) VALUES (?, ?, ?)")->execute([$page, $key, $value]);
    }

    private function member(int $user, int $page, string $status): void
    {
        $this->pdo->prepare("INSERT INTO {$this->prefix}peepso_page_members (pm_user_id, pm_page_id, pm_user_status) VALUES (?, ?, ?)")->execute([$user, $page, $status]);
    }
}
