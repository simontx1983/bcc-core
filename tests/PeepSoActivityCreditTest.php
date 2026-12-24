<?php

declare(strict_types=1);

namespace BCC\Core\Tests;

use BCC\Core\Repositories\PeepSoActivityRepository as Repo;
use BCC\Core\Tests\Stubs\PdoWpdb;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Stubs/pdo-wpdb.php';

/**
 * Which rows count for a member's streak, score and rank. The statements really run, on SQLite
 * (⚠ FAILS, not skips, in GitHub Actions without pdo_sqlite).
 *
 * Without credit: a review reply (206), a page's post (207, 208), a post on another member's profile
 * (209), and a comment under such a post.
 */
#[CoversClass(Repo::class)]
final class PeepSoActivityCreditTest extends TestCase
{
    private const SINCE = '2026-01-01 00:00:00';
    private const DAY   = '2026-01-02';

    private mixed $priorWpdb = null;
    private PDO $pdo;
    private int $next = 100;

    protected function setUp(): void
    {
        if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            if (getenv('GITHUB_ACTIONS') === 'true') {
                self::fail('pdo_sqlite is missing in CI: these statements would not run at all.');
            }
            self::markTestSkipped('Needs pdo_sqlite.');
        }
        $this->priorWpdb = $GLOBALS['wpdb'] ?? null;
        $this->pdo       = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->pdo->exec('CREATE TABLE wp_posts (ID INTEGER, post_author INTEGER, post_status TEXT, post_type TEXT, post_date_gmt TEXT)');
        $this->pdo->exec('CREATE TABLE wp_postmeta (post_id INTEGER, meta_key TEXT, meta_value TEXT)');
        $this->pdo->exec('CREATE TABLE wp_peepso_activities (act_id INTEGER, act_external_id INTEGER, act_module_id INTEGER, act_comment_module_id INTEGER NULL)');
        $GLOBALS['wpdb'] = new PdoWpdb($this->pdo, 'wp_');
    }

    protected function tearDown(): void
    {
        if ($this->priorWpdb === null) {
            unset($GLOBALS['wpdb']);
        } else {
            $GLOBALS['wpdb'] = $this->priorWpdb;
        }
    }

    public function testAProfilePostAndACommentUnderItCountForNothing(): void
    {
        $this->row(7, 1);          // An ordinary post.
        $this->row(7, 1, 1);       // A comment under one.
        $this->row(7, 1, null);    // A row from before the column was filled.
        $this->row(7, 204);        // An article.
        $this->row(7, 1, 204);     // A comment under one.
        $this->row(7, 206);
        $this->row(7, 209);
        $this->row(7, 1, 209);

        self::assertSame([1 => 4, 204 => 1], Repo::aggregateByModule(7, self::SINCE));
        self::assertSame([self::DAY => 5], array_map(static fn (array $day): int => $day['count'], Repo::aggregateByDay(7, self::SINCE)));
    }

    /** Four others are active; member 8 has much without credit, and member 9 has nothing else. */
    public function testTheRankIsReckonedFromTheRowsThatCount(): void
    {
        $this->row(7, 1);
        $this->row(7, 1);
        foreach ([8, 10, 11, 12] as $member) {
            $this->row($member, 1);
        }
        foreach ([206, 209, 209] as $module) {
            $this->row(7, $module);
            $this->row(8, $module);
            $this->row(9, $module);
        }
        $this->row(8, 1, 209);
        $this->row(9, 1, 209);

        self::assertSame(['my_count' => 2, 'total_active' => 5, 'percentile_from_top' => 20], Repo::getNetworkPercentile(7, self::SINCE));
        self::assertNull(Repo::getNetworkPercentile(9, self::SINCE), 'nothing that counts, so no rank');
    }

    private function row(int $author, int $module, ?int $under = 0): void
    {
        $id = $this->next++;
        $this->pdo->prepare('INSERT INTO wp_posts VALUES (?, ?, ?, ?, ?)')
            ->execute([$id, $author, 'publish', 'peepso-post', self::DAY . ' 10:00:00']);
        $this->pdo->prepare('INSERT INTO wp_peepso_activities VALUES (?, ?, ?, ?)')->execute([$id, $id, $module, $under]);
    }
}
