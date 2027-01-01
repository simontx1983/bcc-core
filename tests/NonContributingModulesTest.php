<?php

declare(strict_types=1);

namespace BCC\Core\Repositories\Tests\BlockedSender;

use BCC\Core\Feed\FeedItemNormalizer;
use BCC\Core\Repositories\PeepSoActivityRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Stubs/blocked-sender-capture-wpdb.php';

/**
 * F-345 — review replies (module 206) do NOT count toward a member's activity
 * streaks or contribution score (user decision 2026-11-12).
 *
 * The two aggregates that feed ShiftLogService, LivingService and
 * ContributionScoreService had no module filter at all. They now exclude
 * FeedItemNormalizer::NON_CONTRIBUTING_MODULE_IDS, and nothing else: every
 * module written today is outside that list, so existing counts are
 * unchanged by construction (pinned below), and only rows carrying 206 —
 * which no writer emitted before F-345 — are left out.
 */
#[CoversClass(PeepSoActivityRepository::class)]
#[CoversClass(FeedItemNormalizer::class)]
final class NonContributingModulesTest extends TestCase
{
    /** Every act_module_id a writer emits today, besides 206. */
    private const MODULES_WRITTEN_TODAY = [1, 4, 200, 201, 202, 203, 204, 205];

    /** @var mixed */
    private $priorWpdb = null;

    private CaptureWpdb $wpdb;

    protected function setUp(): void
    {
        $this->priorWpdb = $GLOBALS['wpdb'] ?? null;
        $this->wpdb      = new CaptureWpdb();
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

    public function testBothAggregatesExcludeReviewReplies(): void
    {
        PeepSoActivityRepository::aggregateByDay(7, '2026-01-01 00:00:00');
        $this->assertStringContainsString('AND a.act_module_id NOT IN (206,207,208,209)', $this->wpdb->lastSqlFlat());

        PeepSoActivityRepository::aggregateByModule(7, '2026-01-01 00:00:00');
        $this->assertStringContainsString('AND a.act_module_id NOT IN (206,207,208,209)', $this->wpdb->lastSqlFlat());
    }

    /**
     * The rank compares the member with everyone else, so all three of its counts must leave out the
     * same rows. What the condition does to real rows: PeepSoActivityCreditTest.
     */
    public function testAllThreeCountsOfTheRankLeaveOutTheSameRows(): void
    {
        $this->wpdb->varToReturn = 5;

        $this->assertNotNull(PeepSoActivityRepository::getNetworkPercentile(7, '2026-01-01 00:00:00'));

        $this->assertCount(3, $this->wpdb->prepared);
        foreach ($this->wpdb->prepared as $prepared) {
            $this->assertStringContainsString('AND a.act_module_id NOT IN (206,207,208,209)', $prepared['sql']);
            $this->assertStringContainsString('a.act_comment_module_id <> 209', $prepared['sql']);
        }
    }

    public function testTheExclusionSitsInsideTheWhereClauseBeforeTheGrouping(): void
    {
        PeepSoActivityRepository::aggregateByDay(7, '2026-01-01 00:00:00');
        $sql = $this->wpdb->lastSqlFlat();

        $this->assertLessThan(
            strpos($sql, 'GROUP BY'),
            strpos($sql, 'NOT IN (206,207,208,209)'),
            'the exclusion must filter rows, not follow the GROUP BY'
        );
        $this->assertSame([7, '2026-01-01 00:00:00', 400], $this->wpdb->lastArgs(), 'placeholders and arguments unchanged');
    }

    /**
     * "Existing counts unchanged": no module written today is excluded, so
     * for every row that existed before F-345 the aggregates return exactly
     * what they did.
     */
    public function testNoModuleWrittenTodayIsExcluded(): void
    {
        $this->assertSame([], array_values(array_intersect(self::MODULES_WRITTEN_TODAY, FeedItemNormalizer::NON_CONTRIBUTING_MODULE_IDS)));
        $this->assertSame([207, 208], array_values(array_intersect(FeedItemNormalizer::publicFeedModuleIds(), FeedItemNormalizer::NON_CONTRIBUTING_MODULE_IDS)), 'page artifacts are readable without personal contribution credit');
    }

    public function testReviewRepliesAndProfilePostsStayOutOfEveryFeedToo(): void
    {
        foreach ([206, 209] as $id) {
            $this->assertArrayNotHasKey((string) $id, FeedItemNormalizer::MODULE_TO_KIND, "module {$id} must stay off the feed allowlist");
        }
    }
}
