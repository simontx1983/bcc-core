<?php

declare(strict_types=1);

namespace BCC\Core\Repositories\Tests;

use BCC\Core\Repositories\PeepSoGroupRepository as Groups;
use BCC\Core\Tests\Stubs\RenderingWpdb;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Stubs/rendering-wpdb.php';

/** The actual repository class with recording DB boundaries; no database. */
final class PublishedGroupIdentityTest extends TestCase
{
    private mixed $priorDb;
    private RenderingWpdb $db;

    protected function setUp(): void
    {
        $this->priorDb = $GLOBALS['wpdb'] ?? null;
        $this->db = new RenderingWpdb();
        $GLOBALS['wpdb'] = $this->db;
    }

    protected function tearDown(): void { $GLOBALS['wpdb'] = $this->priorDb; }

    public function testPublishedIdentityUsesOnlyNamedFieldsAndOneBoundedQuery(): void
    {
        $this->db->resultsToReturn = [self::row(701)];
        self::assertSame([701 => ['id' => 701, 'slug' => 'example-group', 'title' => 'Example group']], Groups::findPublishedIdentitiesOrUnknown([701, 702]));
        self::assertSame(1, $this->db->queryCount);
        self::assertStringContainsString("p.post_type = 'peepso-group'", $this->db->lastSql);
        self::assertStringContainsString("p.post_status = 'publish'", $this->db->lastSql);
        self::assertStringContainsString('LIMIT 3', $this->db->lastSql);
        self::assertStringNotContainsString('post_content', $this->db->lastSql);
        self::assertStringNotContainsString('peepso_group_members', $this->db->lastSql);
    }

    public function testEmptyAndRawInvalidInputsReadNothing(): void
    {
        self::assertSame([], Groups::findPublishedIdentitiesOrUnknown([]));
        foreach ([range(1, 51), array_fill(0, 51, 701), ['701'], [701.0], [true], [false], [0], [-1]] as $ids) {
            self::assertNull(Groups::findPublishedIdentitiesOrUnknown($ids));
        }
        self::assertSame(0, $this->db->queryCount);
    }

    public function testExactlyFiftyRawIdsAreNotSilentlyTruncated(): void
    {
        $this->db->resultsToReturn = array_map(self::row(...), range(1, 50));
        self::assertCount(50, Groups::findPublishedIdentitiesOrUnknown(range(1, 50)));
        self::assertSame(1, $this->db->queryCount);
        self::assertStringContainsString('LIMIT 51', $this->db->lastSql);
    }

    public function testConfirmedAbsentGroupsAreDifferentFromUnreadableRows(): void
    {
        self::assertSame([], Groups::findPublishedIdentitiesOrUnknown([701]));
        $this->db->errorOnQuery = 'synthetic read failure';
        self::assertNull(Groups::findPublishedIdentitiesOrUnknown([701]));
    }

    public function testFailureBeforeFlushCannotReuseAnEarlierIdentity(): void
    {
        $this->db->last_result = [self::row(701)];
        $this->db->bailBeforeFlush = true;
        self::assertNull(Groups::findPublishedIdentitiesOrUnknown([701]));
    }

    public function testForeignDuplicateOverflowAndMalformedRowsDiscardTheWholeBatch(): void
    {
        foreach ([[self::row(702)], [self::row(701), self::row(701)],
            [self::row(701), self::row(702)], [false],
            [self::row(701, ['id' => '7.01e2'])], [self::row(701, ['id' => 701.0])],
            [self::row(701, ['post_type' => 'other'])], [self::row(701, ['post_status' => 'draft'])],
            [self::row(701, ['post_name' => ''])], [self::row(701, ['post_name' => null])],
            [self::row(701, ['post_title' => 1])],
        ] as $rows) {
            $this->db->resultsToReturn = $rows;
            self::assertNull(Groups::findPublishedIdentitiesOrUnknown([701]));
        }
    }

    public function testNonArraySuccessfulDriverResultCannotBecomeConfirmedEmpty(): void
    {
        $GLOBALS['wpdb'] = new class {
            public string $prefix = 'wp_';
            public string $posts = 'wp_posts';
            public string $last_error = '';
            public mixed $last_result = null;
            public function prepare(string $sql, mixed ...$args): string { return $sql; }
            public function query(string $sql): int { $this->last_result = null; return 0; }
        };
        self::assertNull(Groups::findPublishedIdentitiesOrUnknown([701]));
    }

    public function testLegacyGroupReadStillKeepsItsOriginalProjectionAndStatusBehavior(): void
    {
        $this->db->resultsToReturn = [self::row(701)];
        Groups::findManyByIds([701]);
        self::assertStringContainsString('p.post_content', $this->db->lastSql);
        self::assertStringContainsString('peepso_group_members', $this->db->lastSql);
        self::assertStringContainsString('LIMIT 200', $this->db->lastSql);
        self::assertStringNotContainsString('post_status =', $this->db->lastSql);
        self::assertSame("SELECT p.ID AS id, p.post_name, p.post_title, p.post_content, COALESCE(COUNT(gm.gm_id), 0) AS member_count"
            . " FROM wp_posts p LEFT JOIN wp_peepso_group_members gm ON gm.gm_group_id = p.ID AND gm.gm_user_status LIKE 'member%'"
            . " WHERE p.post_type = 'peepso-group' AND p.ID IN (701) GROUP BY p.ID LIMIT 200", $this->db->lastSql,
            'Only whitespace changes in the legacy rendered statement.');
        self::assertSame(1, $this->db->queryCount);
    }

    private static function row(int $id, array $extra = []): object
    {
        return (object) array_replace(['id' => (string) $id, 'post_name' => 'example-group', 'post_title' => 'Example group',
            'post_type' => 'peepso-group', 'post_status' => 'publish', 'private_internal' => 'not forwarded'], $extra);
    }
}
