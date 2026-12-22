<?php

declare(strict_types=1);

namespace BCC\Core\Feed\Tests\DeletedGroup;

use BCC\Core\Feed\GroupSyndicationGate as G;
use BCC\Core\Repositories\PeepSoActivityRepository;
use BCC\Core\Tests\Stubs\RenderingWpdb;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Stubs/rendering-wpdb.php';

/**
 * WHICH POSTS THE VIEWER-ACCESS READ RETURNS WHEN A GROUP IS GONE.
 *
 * Executes getActivities()'s own statement (the profile Blog tab's and the
 * photo albums' arguments) over rows. The statement's text is pinned in
 * ActivityRestrictedGroupExclusionTest; bcc-trust runs the two surfaces on
 * MySQL and MariaDB.
 *
 * SQLite. ⚠ FAILS, not skips, in GitHub Actions without pdo_sqlite. One
 * rewrite, counted: `CAST(x AS BINARY)` becomes `x`, because SQLite gives a
 * BINARY cast NUMERIC affinity and already compares strings byte for byte.
 */
#[CoversClass(PeepSoActivityRepository::class)]
final class ActivityDeletedGroupSqlTest extends TestCase
{
    private const AUTHOR = 5;
    private const OPEN   = 70; // published
    private const TRASH  = 71; // in the trash: still a row
    private const GONE   = 72; // no row
    private const PAGE   = 73; // a posts row of another type
    private const BLOG   = 204;

    private PDO $pdo;
    /** @var mixed */
    private $priorWpdb;

    protected function setUp(): void
    {
        $this->priorWpdb = $GLOBALS['wpdb'] ?? null;
        if (!extension_loaded('pdo_sqlite')) {
            if (getenv('GITHUB_ACTIONS') === 'true') {
                self::fail('pdo_sqlite must be loaded in CI: this test executes the viewer-access read.');
            }
            self::markTestSkipped('pdo_sqlite is not loaded (run with -d extension=pdo_sqlite).');
        }

        $this->pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->pdo->exec('CREATE TABLE wp_postmeta (meta_id INTEGER PRIMARY KEY AUTOINCREMENT, post_id BIGINT, meta_key VARCHAR(255), meta_value LONGTEXT)');
        $this->pdo->exec('CREATE TABLE wp_posts (ID BIGINT, post_author BIGINT, post_date_gmt DATETIME, post_status VARCHAR(20), post_type VARCHAR(20))');
        $this->pdo->exec('CREATE TABLE wp_peepso_activities (act_id BIGINT, act_owner_id BIGINT, act_module_id INT, act_external_id BIGINT,'
            . ' act_access SMALLINT, act_repost_id BIGINT, act_comment_object_id BIGINT DEFAULT 0, act_comment_module_id INT DEFAULT 0)');
        foreach ([[self::OPEN, 'publish', 'peepso-group'], [self::TRASH, 'trash', 'peepso-group'], [self::PAGE, 'publish', 'page']] as [$id, $status, $type]) {
            $this->pdo->prepare('INSERT INTO wp_posts VALUES (?, 1, ?, ?, ?)')->execute([$id, '2026-01-01 00:00:00', $status, $type]);
        }
    }

    protected function tearDown(): void
    {
        if ($this->priorWpdb === null) {
            unset($GLOBALS['wpdb']);
        } else {
            $GLOBALS['wpdb'] = $this->priorWpdb;
        }
    }

    public function testAPostOfAMissingGroupIsShownOnlyWhenSharedWithEveryone(): void
    {
        // post id => [group tags, visibility rows, shown to a non-member]
        $cases = [
            101 => [[], [], true],
            102 => [[self::OPEN], ['public_group'], true],
            103 => [[self::OPEN], ['public_all'], true],
            104 => [[self::TRASH], ['public_group'], true], // its row is there: the deny list judges it
            105 => [[self::GONE], ['public_group'], false],
            106 => [[self::GONE], ['public_all'], true],
            107 => [[self::GONE], ['public_all', 'public_all'], true],
            108 => [[self::GONE], ['public_all', 'public_group'], false], // strictest wins
            109 => [[self::GONE], ['public_group', 'public_all'], false],
            110 => [[self::GONE], [], false], // no mark is members_only
            111 => [[self::GONE], ['Public_All'], false], // unknown value
            112 => [[self::OPEN, self::GONE], ['public_group'], false], // one missing group is enough
            113 => [[self::GONE, self::OPEN], ['public_group'], false],
            114 => [[self::PAGE], ['public_group'], false], // that id is no group
            115 => [['0'], ['public_group'], false],
        ];
        foreach ($cases as $postId => [$groups, $visibility]) {
            $this->post($postId, $groups, $visibility);
        }

        self::assertSame(array_keys(array_filter($cases, static fn (array $c): bool => $c[2])), $this->read(viewer: 9));
    }

    /** A membership does not bring back a post that is also tagged with a missing group. */
    public function testAMemberOfOneGroupDoesNotSeeAPostThatIsAlsoInAMissingOne(): void
    {
        $this->post(201, [self::OPEN], ['members_only']);
        $this->post(202, [self::OPEN, self::GONE], ['members_only']);

        self::assertSame([201], $this->read(viewer: 9, memberOf: [self::OPEN]));
    }

    public function testTheAuthorStillReadsTheirOwn(): void
    {
        $this->post(301, [self::GONE], ['members_only']);
        $this->post(302, [self::GONE], ['public_group']);

        self::assertSame([301, 302], $this->read(viewer: self::AUTHOR));
    }

    /**
     * @param list<int|string> $groups
     * @param list<string>     $visibility
     */
    private function post(int $id, array $groups, array $visibility): void
    {
        $this->pdo->prepare('INSERT INTO wp_posts VALUES (?, ?, ?, ?, ?)')->execute([$id, self::AUTHOR, '2026-02-01 00:00:00', 'publish', 'peepso-post']);
        $this->pdo->prepare('INSERT INTO wp_peepso_activities (act_id, act_owner_id, act_module_id, act_external_id, act_access) VALUES (?, ?, ?, ?, 10)')
            ->execute([$id, self::AUTHOR, self::BLOG, $id]);
        $meta = $this->pdo->prepare('INSERT INTO wp_postmeta (post_id, meta_key, meta_value) VALUES (?, ?, ?)');
        foreach ($groups as $group) {
            $meta->execute([$id, 'peepso_group_id', (string) $group]);
        }
        foreach ($visibility as $value) {
            $meta->execute([$id, G::META_VISIBILITY, $value]);
        }
    }

    /**
     * The Blog tab's read, as bcc-trust asks it.
     *
     * @param list<int> $memberOf
     * @return list<int> act ids, ascending
     */
    private function read(int $viewer, array $memberOf = []): array
    {
        $own             = $viewer === self::AUTHOR;
        $wpdb            = new RenderingWpdb();
        $GLOBALS['wpdb'] = $wpdb;
        PeepSoActivityRepository::getActivities(
            [self::AUTHOR],
            [(string) self::BLOG],
            null,
            null,
            50,
            restrictedGroupIds: [],
            groupGateMode: $own
                ? PeepSoActivityRepository::GROUP_GATE_AUTHOR_SCOPED
                : PeepSoActivityRepository::GROUP_GATE_VIEWER_ACCESS,
            viewerMemberGroupIds: $own ? null : $memberOf,
            viewerId: $viewer
        );

        $sql = (string) preg_replace('/CAST\((\w+\.\w+) AS BINARY\)/', '$1', trim($wpdb->lastSql), -1, $casts);
        self::assertGreaterThan(0, $casts, 'expected a byte-exact comparison to rewrite');
        self::assertStringNotContainsString('AS BINARY', $sql);

        $ids = array_map('intval', $this->pdo->query($sql)->fetchAll(PDO::FETCH_COLUMN));
        sort($ids);

        return $ids;
    }
}
