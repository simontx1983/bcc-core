<?php

declare(strict_types=1);

namespace BCC\Core\Feed\Tests\FeedModuleList {

    use BCC\Core\Feed\ActivityFeedService;
    use BCC\Core\Tests\Stubs\RenderingWpdb;
    use PHPUnit\Framework\Attributes\CoversClass;
    use PHPUnit\Framework\Attributes\DataProvider;
    use PHPUnit\Framework\TestCase;
    use ReflectionClass;

    require_once __DIR__ . '/Stubs/rendering-wpdb.php';

    /**
     * The module allowlist on getFeed(), for a feed of one kind (the
     * Articles list).
     *
     * What has to hold is that it can only NARROW. So for each kind of
     * reader the statement with the list is compared with the statement
     * without it: only the module clause may differ. Every visibility and
     * exclusion clause is then still there, and the rows are those of the
     * plain read minus the other kinds.
     *
     * These assert STATEMENTS. Which rows a real database returns belongs to
     * bcc-trust's integration suite.
     */
    #[CoversClass(ActivityFeedService::class)]
    final class ActivityFeedModuleListTest extends TestCase
    {
        private const MODULE_BLOG = 204;

        /** PeepSo's direct messages: never a public feed module. */
        private const MODULE_DM = 6;

        private const DEFAULT_MODULES = 'a.act_module_id IN (1,4,200,201,202,203,204,205,207,208)';

        /** @var mixed */
        private $priorWpdb;

        protected function setUp(): void
        {
            require_once dirname(__DIR__) . '/tests/Stubs/nonopen-groups-seed.php';
            \bcc_test_seed_nonopen_groups([]);
            $this->priorWpdb = $GLOBALS['wpdb'] ?? null;
        }

        protected function tearDown(): void
        {
            if ($this->priorWpdb === null) {
                unset($GLOBALS['wpdb']);
            } else {
                $GLOBALS['wpdb'] = $this->priorWpdb;
            }
        }

        /**
         * One entry per kind of reader the feed serves.
         *
         * @return array<string, array{array<string, mixed>, list<string>}>
         *         getFeed() arguments, and clauses that prove the case is real
         */
        public static function readers(): array
        {
            return [
                'guest, public rules enforced' => [
                    ['viewerId' => 0, 'scope' => 'for_you', 'enforcePostVisibility' => true],
                    ["'public_all'", 'usr_profile_acc'],
                ],
                'signed-in member' => [
                    ['viewerId' => 5, 'scope' => 'for_you', 'enforcePostVisibility' => true, 'viewerFriendIds' => [8]],
                    ["'public_all'", 'usr_profile_acc'],
                ],
                'member with blocked authors and hidden posts' => [
                    ['viewerId' => 5, 'scope' => 'for_you', 'excludedAuthorIds' => [31, 32], 'excludedActIds' => [900], 'enforcePostVisibility' => true],
                    ['p.post_author NOT IN (31,32)', 'a.act_id NOT IN (900)'],
                ],
                'non-member reading one group' => [
                    ['viewerId' => 5, 'scope' => 'for_you', 'onlyForGroupId' => 7, 'groupVisibilityIn' => ['public_group', 'public_all']],
                    ["'public_group'"],
                ],
                'member reading their own groups' => [
                    ['viewerId' => 5, 'scope' => 'groups', 'onlyForGroupIds' => [7, 9], 'softExcludedAuthorIds' => [44]],
                    ["og_pm.meta_value IN ('7','9')", 'p.post_author NOT IN (44)'],
                ],
                'second page' => [
                    ['viewerId' => 0, 'scope' => 'for_you', 'cursor' => self::cursor(), 'enforcePostVisibility' => true],
                    ["'2026-12-01 10:00:00'"],
                ],
            ];
        }

        /**
         * @param array<string, mixed> $args
         * @param list<string> $markers
         */
        #[DataProvider('readers')]
        public function testTheModuleListOnlyShortensTheModuleClause(array $args, array $markers): void
        {
            $plain    = $this->sql($args);
            $filtered = $this->sql($args + ['onlyModuleIds' => [self::MODULE_BLOG]]);

            foreach ($markers as $marker) {
                self::assertStringContainsString($marker, $plain, 'the reader case must really carry its own rule');
            }
            self::assertSame(1, substr_count($plain, self::DEFAULT_MODULES));
            self::assertSame(
                str_replace(self::DEFAULT_MODULES, 'a.act_module_id IN (204)', $plain),
                $filtered,
                'nothing but the module list may differ'
            );
        }

        public function testAModuleOutsideThePublicFeedReadsNothing(): void
        {
            self::assertSame(0, $this->queries(['viewerId' => 0, 'scope' => 'for_you', 'onlyModuleIds' => [self::MODULE_DM]]));
        }

        /**
         * A caller's list narrows the scope's own filter; it never replaces
         * it. Asked of the helper directly: the only scope with a filter of
         * its own (signals) reads a module the public feed does not carry,
         * so getFeed() has no rows there with or without a list.
         */
        public function testTheListCannotWidenAScope(): void
        {
            $narrow = new \ReflectionMethod(ActivityFeedService::class, 'narrowModules');

            self::assertSame([], $narrow->invoke(null, ['review'], [self::MODULE_BLOG]), 'nothing in common: no rows');
            self::assertSame([202], $narrow->invoke(null, ['review'], [self::MODULE_BLOG, 202]), 'only the overlap');
            self::assertSame(['review'], $narrow->invoke(null, ['review'], null), 'no list: the scope as it was');
            self::assertSame([self::MODULE_BLOG], $narrow->invoke(null, null, [self::MODULE_BLOG]));
            self::assertNull($narrow->invoke(null, null, null));
        }

        /** Asked for but unable to match: no rows and no query, never "no filter". */
        public function testAnEmptyListReadsNothing(): void
        {
            self::assertSame(0, $this->queries(['viewerId' => 0, 'scope' => 'for_you', 'onlyModuleIds' => []]));
            self::assertSame(1, $this->queries(['viewerId' => 0, 'scope' => 'for_you']), 'control: without a list it reads');
        }

        /** @param array<string, mixed> $args */
        private function sql(array $args): string
        {
            return trim($this->feed($args)->lastSql);
        }

        /** @param array<string, mixed> $args */
        private function queries(array $args): int
        {
            return $this->feed($args)->queryCount;
        }

        /** @param array<string, mixed> $args */
        private function feed(array $args): RenderingWpdb
        {
            $wpdb            = new RenderingWpdb();
            $GLOBALS['wpdb'] = $wpdb;

            // hydrateRows() returns early on an empty row set, so no
            // constructor dependency is touched on this path.
            /** @var ActivityFeedService $service */
            $service = (new ReflectionClass(ActivityFeedService::class))->newInstanceWithoutConstructor();
            $payload = $service->getFeed(...$args);
            self::assertSame([], $payload['items']);

            return $wpdb;
        }

        private static function cursor(): string
        {
            $encode = new \ReflectionMethod(ActivityFeedService::class, 'encodeCursor');

            return (string) $encode->invoke(null, '2026-12-01 10:00:00', 500);
        }
    }
}
