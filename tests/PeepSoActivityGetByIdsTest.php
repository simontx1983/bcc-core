<?php

declare(strict_types=1);

namespace BCC\Core\Tests\ActivitiesByIds;

use BCC\Core\Feed\FeedItemNormalizer;
use BCC\Core\Repositories\PeepSoActivityRepository;
use BCC\Core\Tests\Stubs\PdoWpdb;
use BCC\Core\Tests\Stubs\RenderingWpdb;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Stubs/pdo-wpdb.php';
require_once __DIR__ . '/Stubs/rendering-wpdb.php';

/**
 * getByIds() is getById() for several activities: the same row for the same
 * reader, in one statement, and no answer at all when the read failed.
 *
 * The comparison EXECUTES both statements on SQLite. MySQL's `GREATEST()` and
 * `IF()` are given to SQLite as functions; the statement itself is not
 * rewritten for them. ⚠ It FAILS, not skips, in GitHub Actions without
 * pdo_sqlite. bcc-trust runs getByIds() on MySQL and MariaDB.
 */
#[CoversClass(PeepSoActivityRepository::class)]
final class PeepSoActivityGetByIdsTest extends TestCase
{
    private const AUTHOR = 5;
    private const MEMBER = 42;

    /** act id => [module, act_access, post status, is a comment] */
    private const POSTS = [
        101 => [1, 10, 'publish', false],   // everybody
        102 => [1, 20, 'publish', false],   // members
        103 => [1, 30, 'publish', false],   // friends
        104 => [1, 40, 'publish', false],   // its author
        105 => [1, 10, 'draft', false],     // a row still; the caller judges act_status
        106 => [1, 10, 'publish', true],    // a comment
        107 => [6, 10, 'publish', false],   // a module no feed shows
        108 => [204, 0, 'publish', false],  // a blog, stored as 0
        109 => [207, 10, 'publish', false], // says it is page content and is not
    ];

    /** An activity whose post is gone, and one that never was. */
    private const ORPHAN  = 110;
    private const UNKNOWN = 999;

    private mixed $priorWpdb;

    protected function setUp(): void
    {
        $this->priorWpdb = $GLOBALS['wpdb'] ?? null;
    }

    protected function tearDown(): void
    {
        $GLOBALS['wpdb'] = $this->priorWpdb;
    }

    /** @return array<string, array{int, list<int>|null, bool, bool|null, bool}> viewer, friends, enforce, top level only, the feed's modules only */
    public static function readers(): array
    {
        $out = [];
        foreach ([
            'signed out' => [0, null],
            'a member'   => [self::MEMBER, null],
            'a friend'   => [self::MEMBER, [self::AUTHOR]],
            'the author' => [self::AUTHOR, null],
        ] as $who => [$viewer, $friends]) {
            foreach ([true, false] as $enforce) {
                foreach ([null, true, false] as $topLevel) {
                    foreach ([true, false] as $feedOnly) {
                        $name       = sprintf('%s, audience %s, top level %s, %s', $who, var_export($enforce, true), var_export($topLevel, true), $feedOnly ? 'feed modules' : 'every module');
                        $out[$name] = [$viewer, $friends, $enforce, $topLevel, $feedOnly];
                    }
                }
            }
        }

        return $out;
    }

    /** @param list<int>|null $friends */
    #[DataProvider('readers')]
    public function testEveryIdGetsTheRowGetByIdGivesIt(int $viewer, ?array $friends, bool $enforce, ?bool $topLevel, bool $feedOnly): void
    {
        $db              = $this->database();
        $GLOBALS['wpdb'] = $db;
        $modules         = $feedOnly ? FeedItemNormalizer::publicFeedModuleIds() : null;
        $ids             = [...array_keys(self::POSTS), self::ORPHAN, self::UNKNOWN];

        $expected = [];
        foreach ($ids as $id) {
            $row = PeepSoActivityRepository::getById($id, $modules, $friends, $enforce, $viewer, true, $topLevel);
            if ($row !== null) {
                $expected[$id] = (array) $row;
            }
        }
        self::assertArrayHasKey(101, $expected, 'the control: the ordinary post is there for every reader');
        self::assertArrayNotHasKey(109, $expected, 'the control: getById() refuses misfiled page content');

        $db->log = [];
        $rows    = PeepSoActivityRepository::getByIds($ids, $modules, $friends, $enforce, $viewer, $topLevel);

        self::assertNotNull($rows);
        ksort($rows);
        self::assertSame($expected, array_map(static fn (object $row): array => (array) $row, $rows));
        self::assertCount(1, $db->log, 'one statement, however many ids');
    }

    public function testAFailedReadIsNullAndNeverTheRowsOfTheQueryBefore(): void
    {
        $db = new RenderingWpdb();
        $db->resultsToReturn = [(object) ['act_id' => '7']];
        $GLOBALS['wpdb']     = $db;
        self::assertSame([7], array_keys(PeepSoActivityRepository::getByIds([7, 8]) ?? []), 'the control');

        $db->bailBeforeFlush = true; // last_result still holds row 7
        self::assertNull(PeepSoActivityRepository::getByIds([7, 8]), 'refused before it ran');

        $db->bailBeforeFlush = false;
        $db->errorOnQuery    = 'MySQL server has gone away';
        self::assertNull(PeepSoActivityRepository::getByIds([7, 8]), 'a driver error');
    }

    public function testARowNobodyAskedForRefusesTheWholeAnswer(): void
    {
        $db = new RenderingWpdb();
        $db->resultsToReturn = [(object) ['act_id' => '7'], (object) ['act_id' => '9']];
        $GLOBALS['wpdb']     = $db;

        self::assertNull(PeepSoActivityRepository::getByIds([7, 8]));
    }

    public function testTheListIsBoundedAndCleaned(): void
    {
        $db              = new RenderingWpdb();
        $GLOBALS['wpdb'] = $db;

        self::assertSame([], PeepSoActivityRepository::getByIds([]));
        self::assertSame([], PeepSoActivityRepository::getByIds([0, -4]));
        self::assertSame([], PeepSoActivityRepository::getByIds([7], []), 'no module is allowed');
        self::assertNull(PeepSoActivityRepository::getByIds(range(1, PeepSoActivityRepository::BY_IDS_MAX + 1)), 'refused, not cut');
        self::assertSame(0, $db->queryCount, 'none of those is a question for the database');

        PeepSoActivityRepository::getByIds([7, 8, 7, 0]);
        self::assertStringContainsString('a.act_id IN (7,8) AND', $db->lastSql);
        self::assertStringEndsWith('LIMIT 2', trim($db->lastSql));

        self::assertSame([], PeepSoActivityRepository::getByIds(range(1, PeepSoActivityRepository::BY_IDS_MAX)), 'the longest list is read');
    }

    private function database(): PdoWpdb
    {
        if (!extension_loaded('pdo_sqlite')) {
            if (getenv('GITHUB_ACTIONS') === 'true') {
                self::fail('pdo_sqlite must be loaded in CI: this test executes both reads.');
            }
            self::markTestSkipped('pdo_sqlite is not loaded (run with -d extension=pdo_sqlite).');
        }

        $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->sqliteCreateFunction('GREATEST', static fn (mixed $a, mixed $b): mixed => $a === null || $b === null ? null : max($a, $b), 2);
        $pdo->sqliteCreateFunction('IF', static fn (mixed $test, mixed $yes, mixed $no): mixed => $test ? $yes : $no, 3);
        $pdo->exec('CREATE TABLE wp_postmeta (meta_id INTEGER PRIMARY KEY AUTOINCREMENT, post_id BIGINT, meta_key VARCHAR(255), meta_value LONGTEXT)');
        $pdo->exec('CREATE TABLE wp_peepso_users (usr_id BIGINT, usr_profile_acc SMALLINT)');
        $pdo->exec('CREATE TABLE wp_posts (ID BIGINT, post_author BIGINT, post_date_gmt DATETIME, post_status VARCHAR(20), post_type VARCHAR(20))');
        $pdo->exec('CREATE TABLE wp_peepso_activities (act_id BIGINT, act_owner_id BIGINT, act_module_id INT, act_external_id BIGINT,'
            . ' act_access SMALLINT, act_repost_id BIGINT DEFAULT 0, act_comment_object_id BIGINT DEFAULT 0, act_comment_module_id INT DEFAULT 0)');

        $act = $pdo->prepare('INSERT INTO wp_peepso_activities (act_id, act_owner_id, act_module_id, act_external_id, act_access, act_comment_object_id) VALUES (?, ?, ?, ?, ?, ?)');
        foreach (self::POSTS as $id => [$module, $access, $status, $comment]) {
            $act->execute([$id, self::AUTHOR, $module, $id + 1000, $access, $comment ? 1101 : 0]);
            $pdo->prepare('INSERT INTO wp_posts VALUES (?, ?, ?, ?, ?)')
                ->execute([$id + 1000, self::AUTHOR, '2026-02-01 00:00:00', $status, $comment ? 'peepso-comment' : 'peepso-post']);
        }
        $act->execute([self::ORPHAN, self::AUTHOR, 1, 4040, 10, 0]);

        return new PdoWpdb($pdo, 'wp_');
    }
}
