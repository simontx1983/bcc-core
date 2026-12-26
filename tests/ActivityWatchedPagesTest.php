<?php

declare(strict_types=1);

namespace BCC\Core\Feed\Tests\WatchedPages {

    use BCC\Core\Feed\ActivityFeedService;
    use BCC\Core\PeepSo\PeepSoGraphService;
    use BCC\Core\Repositories\PeepSoActivityRepository;
    use PHPUnit\Framework\Attributes\CoversClass;
    use PHPUnit\Framework\Attributes\CoversMethod;
    use PHPUnit\Framework\TestCase;

    require_once __DIR__ . '/Stubs/page-class-sql-snapshot.php';

    /** Renders each statement with its values, and answers the follow read. */
    final class WatchedPagesWpdb
    {
        public string $posts    = 'wp_posts';
        public string $postmeta = 'wp_postmeta';
        public string $prefix   = 'wp_';

        public string $last_error = '';

        /** @var list<object> */
        public array $last_result = [];

        /** @var list<string> */
        public array $activityReads = [];

        /** @var list<string> the people the viewer follows, as the database returns them */
        public array $following = [];

        /** @param mixed ...$args */
        public function prepare(string $query, ...$args): string
        {
            $next = 0;
            $sql  = preg_replace_callback(
                '/%[ds]/',
                static function (array $m) use (&$next, $args): string {
                    $value = $args[$next++] ?? '<<UNBOUND>>';
                    return $m[0] === '%d' ? (string) (int) $value : "'" . (string) $value . "'";
                },
                $query
            );
            TestCase::assertSame(count($args), $next, 'every bound argument must have a placeholder');

            return trim((string) preg_replace('/\s+/', ' ', (string) $sql));
        }

        /** @return list<string> */
        public function get_col(string $sql): array
        {
            return str_contains($sql, 'wp_peepso_user_followers') ? $this->following : [];
        }

        /** @return list<object> */
        public function get_results(string $sql): array
        {
            if (str_contains($sql, 'FROM wp_peepso_activities a')) {
                $this->activityReads[] = $sql;
            }

            return [];
        }
    }

    /**
     * "Following" also takes the own posts of the pages the viewer watches:
     * a page's announcements, and the posts written for it.
     *
     * These assert the statement. Which rows a real database returns is
     * covered by bcc-trust's integration suite.
     */
    #[CoversClass(ActivityFeedService::class)]
    #[CoversMethod(PeepSoActivityRepository::class, 'getActivities')]
    final class ActivityWatchedPagesTest extends TestCase
    {
        /** The end of the condition: the pages' own posts, and nothing after them. */
        private const OF_PAGES_31_32 = "SELECT ID FROM wp_posts WHERE post_type = 'bcc_announcement' AND post_parent IN (31,32)"
            . " UNION ALL SELECT post_id FROM wp_postmeta WHERE meta_key = '_bcc_page_id' AND meta_value IN ('31','32')) src)";

        private const GROUP_GATE = "vis_pm.meta_key = '_bcc_post_visibility'";

        /** @var mixed */
        private $priorWpdb;

        private WatchedPagesWpdb $wpdb;

        protected function setUp(): void
        {
            require_once __DIR__ . '/Stubs/nonopen-groups-seed.php';
            \bcc_test_seed_nonopen_groups([]);
            $this->priorWpdb = $GLOBALS['wpdb'] ?? null;
            $this->wpdb      = new WatchedPagesWpdb();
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

        private function onlyRead(): string
        {
            self::assertCount(1, $this->wpdb->activityReads, 'one feed read, watched pages or not');

            return $this->wpdb->activityReads[0];
        }

        // ── the repository ────────────────────────────────────────────────

        public function testAPostQualifiesByItsAuthorOrByItsPage(): void
        {
            PeepSoActivityRepository::getActivities([11, 12], null, null, null, 10, orWatchedPageIds: [31, 32, 31, 0, -4]);

            self::assertStringContainsString(
                ' AND p.ID IN (SELECT src.ID FROM (SELECT ID FROM wp_posts WHERE post_author IN (11,12) UNION ALL ' . self::OF_PAGES_31_32 . ' AND ',
                $this->onlyRead()
            );
        }

        public function testAViewerWhoFollowsNobodyStillReadsThePages(): void
        {
            PeepSoActivityRepository::getActivities([], null, null, null, 10, orWatchedPageIds: [31, 32]);

            $sql = $this->onlyRead();
            self::assertStringContainsString(' AND p.ID IN (SELECT src.ID FROM (' . self::OF_PAGES_31_32 . ' AND ', $sql);
            self::assertStringNotContainsString('post_author IN', $sql);
        }

        public function testNobodyFollowedAndNoPageWatchedReadsNothing(): void
        {
            self::assertSame([], PeepSoActivityRepository::getActivities([], null, null, null, 10, orWatchedPageIds: []));
            self::assertSame([], PeepSoActivityRepository::getActivities([], null, null, null, 10, orWatchedPageIds: [0, -1]));
            self::assertSame([], PeepSoActivityRepository::getActivities([], null, null, null, 10));
            self::assertSame([], $this->wpdb->activityReads);
        }

        public function testWithoutPagesTheStatementIsTheOldOne(): void
        {
            PeepSoActivityRepository::getActivities([11, 12], null, null, null, 10);
            PeepSoActivityRepository::getActivities([11, 12], null, null, null, 10, orWatchedPageIds: []);

            [$before, $after] = $this->wpdb->activityReads;
            self::assertSame($before, $after);
            self::assertStringContainsString(' AND p.post_author IN (11,12) AND ', $before);
            self::assertStringNotContainsString('UNION', $before);
        }

        /** The public feed has no author filter, so pages must not become one. */
        public function testAReadWithoutAnAuthorFilterIgnoresThePages(): void
        {
            PeepSoActivityRepository::getActivities(null, null, null, null, 10, orWatchedPageIds: [31, 32]);

            self::assertStringNotContainsString('post_parent', $this->onlyRead());
        }

        /** The pages widen who may appear, never what may be shown. */
        public function testEveryExclusionAndGateStillAppliesToAPagesPost(): void
        {
            PeepSoActivityRepository::getActivities(
                [11],
                null,
                '2026-12-26 10:00:00',
                900,
                21,
                [77],
                [88],
                viewerId: 5,
                enforcePostVisibility: true,
                orWatchedPageIds: [31, 32]
            );

            $sql  = $this->onlyRead();
            $rest = explode(self::OF_PAGES_31_32, $sql, 2)[1] ?? '';
            foreach ([
                ' AND p.post_author NOT IN (77)',
                ' AND a.act_id NOT IN (88)',
                ' AND a.act_module_id IN (1,4,200,201,202,203,204,205,207,208)',
                " AND (p.post_date_gmt < '2026-12-26 10:00:00' OR (p.post_date_gmt = '2026-12-26 10:00:00' AND a.act_id < 900))",
                self::GROUP_GATE,
                'usr_profile_acc',
                ' ORDER BY p.post_date_gmt DESC, a.act_id DESC LIMIT 21',
            ] as $clause) {
                self::assertStringContainsString($clause, $rest);
            }
        }

        /** "Only my own rows" is no longer true once pages bring other authors in. */
        public function testWatchedPagesKeepTheGroupGateOnAnOwnRowsRead(): void
        {
            $own = static fn (?array $pages): array => PeepSoActivityRepository::getActivities(
                [5],
                null,
                null,
                null,
                10,
                groupGateMode: PeepSoActivityRepository::GROUP_GATE_AUTHOR_SCOPED,
                viewerId: 5,
                orWatchedPageIds: $pages
            );
            $own(null);
            $own([31]);

            [$alone, $withPages] = $this->wpdb->activityReads;
            self::assertStringNotContainsString(self::GROUP_GATE, $alone, 'precondition: the gate is relaxed for own rows');
            self::assertStringContainsString(self::GROUP_GATE, $withPages);
        }

        // ── the service ───────────────────────────────────────────────────

        public function testFollowingReadsPeopleAndPages(): void
        {
            $this->wpdb->following = ['11', '12'];
            (new ActivityFeedService(new PeepSoGraphService()))->getFeed(5, 'following', watchedPageIds: [31, 32]);

            self::assertStringContainsString('WHERE post_author IN (11,12) UNION ALL ' . self::OF_PAGES_31_32, $this->onlyRead());
        }

        public function testFollowingWithPagesOnly(): void
        {
            (new ActivityFeedService(new PeepSoGraphService()))->getFeed(5, 'following', watchedPageIds: [31, 32]);

            self::assertStringContainsString(self::OF_PAGES_31_32, $this->onlyRead());
        }

        public function testNoOtherScopeAndNoSignedOutReadTakesThem(): void
        {
            $service = new ActivityFeedService(new PeepSoGraphService());
            $service->getFeed(5, 'for_you', watchedPageIds: [31]);
            $service->getFeed(5, 'for_you', onlyForGroupId: 9, watchedPageIds: [31]);
            $service->getFeed(5, 'following', onlyForGroupId: 9, watchedPageIds: [31]);
            $service->getFeed(0, 'following', watchedPageIds: [31]);

            self::assertCount(3, $this->wpdb->activityReads, 'a signed-out viewer reads nothing');
            self::assertStringNotContainsString('post_parent', implode('', $this->wpdb->activityReads));
        }

        public function testOnlyTheNewestWatchesUpToTheCapAreRead(): void
        {
            (new ActivityFeedService(new PeepSoGraphService()))
                ->getFeed(5, 'following', watchedPageIds: range(1, ActivityFeedService::WATCHED_PAGES_MAX + 1));

            $sql = $this->onlyRead();
            self::assertStringContainsString("'" . ActivityFeedService::WATCHED_PAGES_MAX . "'", $sql);
            self::assertStringNotContainsString("'" . (ActivityFeedService::WATCHED_PAGES_MAX + 1) . "'", $sql);
        }
    }
}
