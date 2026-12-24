<?php

declare(strict_types=1);

namespace BCC\Core\Tests;

use BCC\Core\Repositories\PeepSoFollowerRepository;
use BCC\Core\Tests\Stubs\RenderingWpdb;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Stubs/rendering-wpdb.php';

/**
 * getSecondDegreeCandidatesWithSamples($throughIds): only connections made
 * through the named followees count. The statement runs on SQLite; what
 * MySQL receives is pinned beside it. (MySQL's own GROUP_CONCAT order is
 * covered in bcc-trust, whose CI has a MySQL.)
 */
#[CoversClass(PeepSoFollowerRepository::class)]
final class SecondDegreeThroughListTest extends TestCase
{
    private const VIEWER = 1;

    /** @var mixed */
    private $priorWpdb;

    protected function setUp(): void
    {
        $this->priorWpdb = $GLOBALS['wpdb'] ?? null;
        if (!defined('ARRAY_A')) {
            define('ARRAY_A', 'ARRAY_A');
        }
    }

    protected function tearDown(): void
    {
        $GLOBALS['wpdb'] = $this->priorWpdb;
    }

    public function testWithoutTheListEverythingIsAsBefore(): void
    {
        $this->runOnSqlite();

        $expected = [
            51 => ['count' => 1, 'sample_ids' => [12]],
            50 => ['count' => 3, 'sample_ids' => [10, 11, 12]],
        ];
        self::assertSame($expected, $this->candidates(200));
        self::assertSame($expected, $this->candidates(200, null));

        $wpdb = $GLOBALS['wpdb'] = new RenderingWpdb();
        PeepSoFollowerRepository::getSecondDegreeCandidatesWithSamples(self::VIEWER, 7, 30);
        self::assertStringContainsString(
            'WHERE uf_active_user_id = 1 AND uf_follow = 1 ORDER BY uf_id DESC LIMIT 30 ) AS a1',
            $wpdb->lastSql
        );
        self::assertStringNotContainsString(' IN (', $wpdb->lastSql);
    }

    public function testSomebodyNotOnTheListIsOutOfTheCountAndTheSamples(): void
    {
        $this->runOnSqlite();

        self::assertSame([50 => ['count' => 2, 'sample_ids' => [10, 11]]], $this->candidates(200, [10, 11]));
    }

    /** 51 is the newer candidate, through 12 alone. It may not take the one place there is. */
    public function testTheirCandidatesTakeNoPlaceUnderTheLimit(): void
    {
        $this->runOnSqlite();

        self::assertSame([51], array_keys($this->candidates(1)), 'control');
        self::assertSame([50], array_keys($this->candidates(1, [10, 11])));
    }

    /** The order goes by the newest connection that counts, not by one that does not. */
    public function testTheyDoNotMoveACandidateUp(): void
    {
        // 60 is newer through 12, 61 is newer through 10.
        $this->runOnSqlite([[10, 60], [10, 61], [12, 60]]);

        self::assertSame([60, 61], array_keys($this->candidates(200)), 'control');
        self::assertSame([61, 60], array_keys($this->candidates(200, [10])));
    }

    public function testAnEmptyListAnswersNobodyWithoutARead(): void
    {
        $wpdb = $GLOBALS['wpdb'] = new RenderingWpdb();

        self::assertSame([], $this->candidates(200, []));
        self::assertSame([], $this->candidates(200, [0, -3]));
        self::assertSame([], $this->candidates(200, range(1, PeepSoFollowerRepository::VIEWER_FRIEND_IDS_MAX + 1)), 'over the cap');
        self::assertSame(0, $wpdb->queryCount);
    }

    /** Somebody the viewer does not follow is no connection, listed or not. */
    public function testTheListAddsNobody(): void
    {
        $this->runOnSqlite();

        self::assertSame([], $this->candidates(200, [99]));
    }

    public function testTheListIsBoundWhereTheFolloweesAreRead(): void
    {
        $wpdb = $GLOBALS['wpdb'] = new RenderingWpdb();
        PeepSoFollowerRepository::getSecondDegreeCandidatesWithSamples(self::VIEWER, 7, 30, [10, 11, 10]);

        self::assertStringContainsString(
            'WHERE uf_active_user_id = 1 AND uf_follow = 1 AND uf_passive_user_id IN (10,11) ORDER BY uf_id DESC LIMIT 30 ) AS a1',
            $wpdb->lastSql
        );
        self::assertStringContainsString('AND a2.uf_passive_user_id <> 1', $wpdb->lastSql);
        self::assertStringContainsString('ORDER BY MAX(a2.uf_id) DESC LIMIT 7', $wpdb->lastSql);
    }

    /**
     * @param list<int>|null $through
     * @return array<int, array{count: int, sample_ids: list<int>}>
     */
    private function candidates(int $limit, ?array $through = null): array
    {
        $out = PeepSoFollowerRepository::getSecondDegreeCandidatesWithSamples(self::VIEWER, $limit, 200, $through);
        foreach ($out as &$row) {
            sort($row['sample_ids']); // SQLite drops the sample order, see getResults() below
        }

        return $out;
    }

    /**
     * The viewer follows 10, 11 and 12. By default all three follow 50, 12
     * also follows 51, and 99 (whom the viewer does not follow) follows 50.
     *
     * @param list<array{int, int}> $edges follower, followed; oldest first
     */
    private function runOnSqlite(array $edges = [[10, 50], [11, 50], [12, 50], [99, 50], [12, 51]]): void
    {
        $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec('CREATE TABLE wp_peepso_user_followers (uf_id INTEGER PRIMARY KEY, uf_active_user_id INT, uf_passive_user_id INT, uf_follow INT)');
        $insert = $pdo->prepare('INSERT INTO wp_peepso_user_followers (uf_active_user_id, uf_passive_user_id, uf_follow) VALUES (?, ?, 1)');
        foreach ([[self::VIEWER, 10], [self::VIEWER, 11], [self::VIEWER, 12], ...$edges] as $edge) {
            $insert->execute($edge);
        }

        $GLOBALS['wpdb'] = new class ($pdo) {
            public string $prefix = 'wp_';

            public function __construct(private PDO $pdo)
            {
            }

            public function prepare(string $query, int ...$args): string
            {
                TestCase::assertSame(substr_count($query, '%d'), count($args), 'every bound argument must have a placeholder');

                return vsprintf($query, $args);
            }

            /** @return list<array<string, mixed>> */
            public function get_results(string $sql, string $output): array
            {
                TestCase::assertSame(ARRAY_A, $output);
                // SQLite takes neither ORDER BY nor SEPARATOR beside DISTINCT.
                $sql = (string) preg_replace('/ ORDER BY a2\.uf_id DESC SEPARATOR \',\'\)/', ')', $sql, 1, $replaced);
                TestCase::assertSame(1, $replaced);

                return $this->pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
            }
        };
    }
}
