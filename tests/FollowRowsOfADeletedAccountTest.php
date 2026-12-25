<?php

declare(strict_types=1);

namespace BCC\Core\Tests;

use BCC\Core\PeepSo\PeepSoMemberEraser as Eraser;
use BCC\Core\Repositories\PeepSoFollowerRepository;
use BCC\Core\Repositories\PeepSoMemberErasureRepository as Repo;
use BCC\Core\Tests\Stubs\PdoWpdb;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * When an account is deleted, its follow rows go with it, on both sides, and
 * nobody else's do. The statements run on SQLite.
 */
#[CoversClass(Eraser::class)]
#[CoversClass(Repo::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class FollowRowsOfADeletedAccountTest extends TestCase
{
    /** Deleted: no row in the users table. */
    private const GONE  = 41;
    private const OTHER = 42;
    /** Starts with the same digits as 41. */
    private const THIRD = 410;

    private PDO $pdo;
    private PdoWpdb $db;

    protected function setUp(): void
    {
        if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            if (getenv('GITHUB_ACTIONS') === 'true') {
                self::fail('pdo_sqlite is missing in CI: these statements would not run at all.');
            }
            self::markTestSkipped('Needs pdo_sqlite.');
        }
        require_once __DIR__ . '/Stubs/member-eraser-stubs.php';
        require_once __DIR__ . '/Stubs/throttle-logger-stub.php'; // keeps the lines
        $GLOBALS['__me_lookup_fails'] = false;
        $GLOBALS['__thr']             = ['logged' => [], 'context' => []];

        $this->pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->pdo->exec('CREATE TABLE wp_users (ID INTEGER PRIMARY KEY)');
        $this->pdo->exec('INSERT INTO wp_users (ID) VALUES (42), (410)');
        $this->pdo->exec('CREATE TABLE wp_peepso_user_followers (uf_id INTEGER PRIMARY KEY, uf_active_user_id INT, uf_passive_user_id INT, uf_follow INT)');
        $this->db        = new PdoWpdb($this->pdo, 'wp_');
        $GLOBALS['wpdb'] = $this->db;
    }

    public function testBothSidesGoAndEveryOtherRowStays(): void
    {
        $this->follow(self::GONE, self::OTHER);
        $this->follow(self::OTHER, self::GONE);
        $this->follow(self::THIRD, self::GONE, 0); // not followed any more; it names the member all the same
        $this->follow(self::OTHER, self::THIRD);
        $this->follow(self::THIRD, self::OTHER);

        Eraser::onDeletedUser(self::GONE);

        self::assertSame([[self::OTHER, self::THIRD], [self::THIRD, self::OTHER]], $this->pairs());
        self::assertSame([], $GLOBALS['__thr']['logged']);
    }

    /** What it is for: the number says what the list can show. */
    public function testTheNumbersOfTheOthersNoLongerCountTheMember(): void
    {
        $this->follow(self::GONE, self::OTHER);
        $this->follow(self::THIRD, self::OTHER);
        $this->follow(self::OTHER, self::GONE);
        self::assertCount(2, PeepSoFollowerRepository::getFollowers(self::OTHER), 'control');

        Eraser::onDeletedUser(self::GONE);

        self::assertSame([self::THIRD], PeepSoFollowerRepository::getFollowers(self::OTHER));
        self::assertSame([], PeepSoFollowerRepository::getFollowing(self::OTHER));
    }

    public function testManyRowsGoInSeveralBoundedDeletes(): void
    {
        $this->pdo->beginTransaction();
        for ($i = 0; $i < 2500; $i++) {
            $this->follow(1000 + $i, self::GONE);
        }
        $this->follow(self::THIRD, self::OTHER);
        $this->pdo->commit();

        Eraser::onDeletedUser(self::GONE);

        self::assertSame([[self::THIRD, self::OTHER]], $this->pairs());
        $deletes = array_values(preg_grep('/^DELETE/', $this->db->log) ?: []);
        self::assertCount(3, $deletes);
        self::assertSame([1000, 1000, 500], array_map(static fn (string $sql): int => substr_count($sql, ',') + 1, $deletes));
        self::assertSame([], $GLOBALS['__thr']['logged']);
    }

    /** @return array<string, array{int, bool}> */
    public static function accountsNotProvenGone(): array
    {
        return [
            'the account is still there'   => [self::OTHER, false],
            'the account lookup failed'    => [self::GONE, true],
            'id 0'                         => [0, false],
            'a negative id'                => [-41, false],
        ];
    }

    #[DataProvider('accountsNotProvenGone')]
    public function testNothingGoesUnlessTheAccountIsProvenGone(int $userId, bool $lookupFails): void
    {
        $this->follow(self::GONE, self::OTHER);
        $this->follow(self::OTHER, self::THIRD);
        $this->follow(0, self::THIRD);
        $GLOBALS['__me_lookup_fails'] = $lookupFails;

        Eraser::onDeletedUser($userId);

        self::assertCount(3, $this->pairs());
        self::assertSame([], preg_grep('/^DELETE/', $this->db->log));
        self::assertSame([['answer' => Eraser::REFUSED]], $GLOBALS['__thr']['context']);
    }

    /** @return array<string, array{string}> */
    public static function failures(): array
    {
        return [
            'the look for the table' => ['/^SHOW TABLES/'],
            'the read of the rows'   => ['/^SELECT uf_id/'],
            'the delete'             => ['/^DELETE/'],
        ];
    }

    /** The log says that it failed, not whose rows they are. */
    #[DataProvider('failures')]
    public function testAFailureIsLoggedWithoutANumberAndEndsAtOnce(string $failOn): void
    {
        $this->follow(self::GONE, self::OTHER);
        $this->db->failOn = $failOn;

        Eraser::onDeletedUser(self::GONE);

        self::assertCount(1, $this->pairs());
        self::assertCount(1, $GLOBALS['__thr']['logged']);
        self::assertSame([['answer' => Eraser::FAILED]], $GLOBALS['__thr']['context']);
        self::assertDoesNotMatchRegularExpression('/\d/', $GLOBALS['__thr']['logged'][0]);
        self::assertCount(1, preg_grep($failOn, $this->db->log) ?: []);
    }

    public function testWithoutPeepSosTableThereIsNothingToDo(): void
    {
        $this->pdo->exec('DROP TABLE wp_peepso_user_followers');

        Eraser::onDeletedUser(self::GONE);

        self::assertSame([], $GLOBALS['__thr']['logged']);
    }

    public function testASecondRunFindsNothing(): void
    {
        $this->follow(self::GONE, self::OTHER);
        Eraser::onDeletedUser(self::GONE);
        $this->db->log = [];

        Eraser::onDeletedUser(self::GONE);

        self::assertSame([], preg_grep('/^DELETE/', $this->db->log));
        self::assertSame([], $GLOBALS['__thr']['logged']);
    }

    /** Once, by its name so that it can be taken off, and after the default priority. */
    public function testThePluginHangsItOnTheDeletedAccount(): void
    {
        $plugin = (string) file_get_contents(dirname(__DIR__) . '/bcc-core.php');

        self::assertSame(1, preg_match_all(
            "/^add_action\('deleted_user', \[\\\\BCC\\\\Core\\\\PeepSo\\\\PeepSoMemberEraser::class, 'onDeletedUser'\], (\d+)\);/m",
            $plugin,
            $found
        ));
        self::assertGreaterThan(10, (int) $found[1][0]);
        self::assertSame(1, substr_count($plugin, 'onDeletedUser'));
    }

    private function follow(int $who, int $whom, int $active = 1): void
    {
        $this->pdo->exec("INSERT INTO wp_peepso_user_followers (uf_active_user_id, uf_passive_user_id, uf_follow) VALUES ({$who}, {$whom}, {$active})");
    }

    /** @return list<array{int, int}> */
    private function pairs(): array
    {
        return $this->pdo->query('SELECT uf_active_user_id, uf_passive_user_id FROM wp_peepso_user_followers ORDER BY uf_id')->fetchAll(PDO::FETCH_NUM);
    }
}
