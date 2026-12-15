<?php

declare(strict_types=1);

namespace BCC\Core\Tests\PageFeed;

use BCC\Core\Contracts\ActivityReadFailedException;
use BCC\Core\Repositories\PeepSoActivityRepository as R;
use BCC\Core\Repositories\Tests\BlockedSender\CaptureWpdb;
use BCC\Core\Tests\Stubs\RenderingWpdb;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Stubs/rendering-wpdb.php';
require_once __DIR__ . '/Stubs/blocked-sender-capture-wpdb.php';

/** Statement/driver controls; real row parity is required in Trust's two-engine CI. */
final class PageFeedClassificationTest extends TestCase
{
    private mixed $prior;

    protected function setUp(): void
    {
        require_once __DIR__ . '/Stubs/nonopen-groups-seed.php';
        \bcc_test_seed_nonopen_groups([]);
        $this->prior = $GLOBALS['wpdb'] ?? null;
    }

    protected function tearDown(): void { $GLOBALS['wpdb'] = $this->prior; }

    public function testEveryListAndSingleReadHasTheSameClassProofBeforeTheLimit(): void
    {
        $db = new RenderingWpdb();
        $GLOBALS['wpdb'] = $db;
        R::getActivities(limit: 5);
        $list = $db->lastSql;
        R::getById(19);
        $single = $db->lastSql;
        foreach ([$list, $single] as $sql) {
            preg_match_all("/CASE WHEN NOT .*? ELSE 'invalid' END/s", $sql, $classes);
            self::assertCount(2, $classes[0], 'SELECT and pre-limit refusal must carry the same complete fact');
            self::assertSame($classes[0][0], $classes[0][1]);
            self::assertStringContainsString('AS bcc_page_class', $sql);
            self::assertLessThan(strpos($sql, ' LIMIT '), strpos($sql, ") <> 'invalid'"));
        }
        preg_match("/CASE WHEN NOT .*? ELSE 'invalid' END/s", $list, $listClass);
        preg_match("/CASE WHEN NOT .*? ELSE 'invalid' END/s", $single, $singleClass);
        self::assertSame($listClass, $singleClass);
    }

    public function testWrongModuleAffinityAndEveryExactMarkerRowAreChecked(): void
    {
        $db = new RenderingWpdb();
        $GLOBALS['wpdb'] = $db;
        R::getById(19);
        $sql = $db->lastSql;
        self::assertStringContainsString("a.act_module_id IN (207,208) OR p.post_type = 'bcc_page_post'", $sql);
        self::assertStringContainsString("pa_pm.meta_key = '_bcc_activity_module' AND pa_pm.meta_value IN ('page_status','page_announcement')", $sql);
        self::assertStringContainsString("a.act_module_id = 207 AND CAST(p.post_type AS BINARY) = 'bcc_page_post'", $sql);
        self::assertStringContainsString("a.act_module_id = 208 AND CAST(p.post_type AS BINARY) = 'bcc_announcement'", $sql);
        foreach (['page_status', 'page_announcement'] as $module) {
            self::assertStringContainsString("CAST(pv_pm.meta_value AS BINARY) = '{$module}'", $sql);
            self::assertStringContainsString("pc_pm.meta_value IS NULL OR CAST(pc_pm.meta_key AS BINARY) <> '_bcc_activity_module' OR CAST(pc_pm.meta_value AS BINARY) <> '{$module}'", $sql);
        }
        foreach (['act_owner_id = 0', 'act_comment_object_id = 0', 'act_comment_module_id = 0', 'act_repost_id = 0'] as $part) {
            self::assertStringContainsString($part, $sql);
        }
    }

    public function testAuthorFollowingAndAllGroupScopesExcludePageAffinityBeforePagination(): void
    {
        foreach ([['authorIds' => [7]], ['onlyForGroupId' => 9], ['onlyForGroupIds' => [9, 11]]] as $args) {
            $db = new RenderingWpdb();
            $GLOBALS['wpdb'] = $db;
            R::getActivities(...$args);
            $where = substr($db->lastSql, strpos($db->lastSql, ' WHERE p.post_status'));
            self::assertStringContainsString("AND NOT (a.act_module_id IN (207,208) OR p.post_type = 'bcc_page_post'", $where);
            self::assertLessThan(strpos($where, ' LIMIT '), strpos($where, 'AND NOT (a.act_module_id'));
        }
    }

    public function testPersonalSqlExclusionsStillUseThePrivateActualActorAndBoundValues(): void
    {
        $db = new RenderingWpdb();
        $GLOBALS['wpdb'] = $db;
        R::getActivities(excludedAuthorIds: [7, 8], excludedActIds: [99], viewerId: 3, viewerFriendIds: [11], enforcePostVisibility: true);
        self::assertStringContainsString('p.post_author NOT IN (7,8)', $db->lastSql);
        self::assertStringContainsString('a.act_id NOT IN (99)', $db->lastSql);
        self::assertStringContainsString('IF(a.act_module_id IN (207,208), IF(a.act_access IS NULL OR a.act_access <= 0, 10, a.act_access), GREATEST(', $db->lastSql);
        self::assertStringContainsString('CASE WHEN 3 > 0 AND p.post_author = 3', $db->lastSql);
        self::assertStringContainsString('p.post_author IN (11)', $db->lastSql);
        self::assertStringNotContainsString('<<UNBOUND>>', $db->lastSql);
    }

    public function testAllFivePersonalCountStatementsExcludeNumericAndMisclassifiedPageArtifacts(): void
    {
        $db = new CaptureWpdb();
        $db->varToReturn = 5;
        $GLOBALS['wpdb'] = $db;
        self::assertNotNull(R::getNetworkPercentile(7, '2026-01-01 00:00:00'));
        R::aggregateByDay(7, '2026-01-01 00:00:00');
        R::aggregateByModule(7, '2026-01-01 00:00:00');
        self::assertCount(5, $db->prepared);
        foreach ($db->prepared as $prepared) {
            self::assertStringContainsString("AND NOT (a.act_module_id IN (207,208) OR p.post_type = 'bcc_page_post'", $prepared['sql']);
            self::assertStringContainsString("pa_pm.meta_value IN ('page_status','page_announcement')", $prepared['sql']);
        }
        self::assertStringNotContainsString('NOT IN (206', $db->prepared[0]['sql'], 'legacy network treatment remains unchanged');
        self::assertStringContainsString('NOT IN (206,207,208)', $db->prepared[4]['sql']);
    }

    public function testClassificationQueryFailureDoesNotBecomeAMetadataMiss(): void
    {
        $db = new RenderingWpdb();
        $db->bailBeforeFlush = true;
        $db->last_result = [(object) ['bcc_page_class' => 'personal']];
        $GLOBALS['wpdb'] = $db;
        $this->expectException(ActivityReadFailedException::class);
        R::getActivities(throwOnReadFailure: true);
    }
}
