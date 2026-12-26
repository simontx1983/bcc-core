<?php

declare(strict_types=1);

namespace BCC\Core\Repositories\Tests;

use BCC\Core\Repositories\PeepSoGroupRepository as Groups;
use BCC\Core\Tests\Stubs\PdoWpdb;
use PDO;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Stubs/pdo-wpdb.php';

/**
 * Names and member counts for a list of any length: every group that was
 * asked for is answered, 200 per query, and one portion that can't be read
 * makes the whole answer "not known".
 *
 * Runs the SQL on SQLite. ⚠ FAILS, not skips, in GitHub Actions without
 * pdo_sqlite.
 */
#[CoversMethod(Groups::class, 'findManyByIds')]
#[CoversMethod(Groups::class, 'findManyByIdsOrUnknown')]
final class GroupInfoInPortionsSqlTest extends TestCase
{
    private const FIRST = 1001;

    private PdoWpdb $db;

    /** @var mixed */
    private $priorWpdb;

    protected function setUp(): void
    {
        $this->priorWpdb = $GLOBALS['wpdb'] ?? null;
        if (!extension_loaded('pdo_sqlite')) {
            if (getenv('GITHUB_ACTIONS') === 'true') {
                self::fail('pdo_sqlite must be loaded in CI: this test runs the group read.');
            }
            self::markTestSkipped('pdo_sqlite is not loaded (run with -d extension=pdo_sqlite).');
        }

        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('CREATE TABLE wp_posts (ID INTEGER PRIMARY KEY, post_name TEXT, post_title TEXT, post_content TEXT, post_type TEXT, post_status TEXT)');
        $pdo->exec('CREATE TABLE wp_peepso_group_members (gm_id INTEGER PRIMARY KEY, gm_group_id INTEGER, gm_user_id INTEGER, gm_user_status TEXT)');
        for ($i = 0; $i < 250; $i++) {
            $id = self::FIRST + $i;
            $pdo->exec("INSERT INTO wp_posts VALUES ({$id}, 'group-{$id}', 'Group {$id}', 'About {$id}', 'peepso-group', 'publish')");
            $pdo->exec("INSERT INTO wp_peepso_group_members (gm_group_id, gm_user_id, gm_user_status) VALUES ({$id}, 1, 'member_owner'), ({$id}, 2, 'member'), ({$id}, 3, 'banned')");
        }
        $this->db        = new PdoWpdb($pdo, 'wp_');
        $GLOBALS['wpdb'] = $this->db;
    }

    protected function tearDown(): void
    {
        if ($this->priorWpdb === null) {
            unset($GLOBALS['wpdb']);
        } else {
            $GLOBALS['wpdb'] = $this->priorWpdb;
        }
    }

    /** @return array<string, array{int, int}> groups asked for, queries */
    public static function lengths(): array
    {
        return [
            'one page of a list' => [37, 1],
            'one full portion'   => [200, 1],
            'one more than that' => [201, 2],
            'a long list'        => [250, 2],
        ];
    }

    #[DataProvider('lengths')]
    public function testEveryGroupIsAnsweredWithItsNameAndMembers(int $count, int $queries): void
    {
        $ids = range(self::FIRST, self::FIRST + $count - 1);

        $groups = Groups::findManyByIdsOrUnknown($ids);

        self::assertNotNull($groups);
        self::assertSame($ids, array_keys($groups), 'every group that was asked for');
        foreach ($groups as $id => $group) {
            self::assertSame(
                [(string) $id, "group-{$id}", "Group {$id}", "About {$id}", '2'],
                [(string) $group->id, $group->post_name, $group->post_title, $group->post_content, (string) $group->member_count]
            );
        }
        self::assertCount($queries, $this->db->log, 'one query per 200 groups');
        self::assertEquals($groups, Groups::findManyByIds($ids), 'the older read answers the same');
    }

    public function testAGroupThatDoesNotExistIsMissingAndTheOthersStay(): void
    {
        $ids = [...range(self::FIRST, self::FIRST + 249), 99];

        $groups = Groups::findManyByIdsOrUnknown($ids);

        self::assertNotNull($groups);
        self::assertCount(250, $groups);
        self::assertArrayNotHasKey(99, $groups);
    }

    /** @return array<string, array{int}> a group in the portion that fails */
    public static function portions(): array
    {
        return ['the first portion' => [self::FIRST], 'the last portion' => [self::FIRST + 249]];
    }

    #[DataProvider('portions')]
    public function testOnePortionThatCannotBeReadMakesTheWholeAnswerUnknown(int $groupInIt): void
    {
        $this->db->failOn = "/\\b{$groupInIt}\\b/";
        $ids              = range(self::FIRST, self::FIRST + 249);

        self::assertNull(Groups::findManyByIdsOrUnknown($ids), 'never a shorter list');
        self::assertSame([], Groups::findManyByIds($ids), 'the older read answers none, as for every failed read');
    }

    /** The read never starts, no error is set, and the rows of the portion before are still there. */
    public function testAPortionThatNeverStartedIsUnknownToo(): void
    {
        $this->db->beforeQuery = function (): void {
            $this->db->refuse = true;
        };

        self::assertNull(Groups::findManyByIdsOrUnknown(range(self::FIRST, self::FIRST + 249)));
        self::assertCount(1, $this->db->log, 'the first portion was read');
    }
}
