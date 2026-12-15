<?php

declare(strict_types=1);

namespace BCC\Core\Tests\CountBlogsByAuthor {

    use BCC\Core\Feed\FeedItemNormalizer;
    use BCC\Core\Repositories\PeepSoActivityRepository;
    use PHPUnit\Framework\Attributes\CoversClass;
    use PHPUnit\Framework\TestCase;

    /**
     * `$wpdb` double that FILLS the placeholders the way wpdb does for %d and
     * %s, so a test asserts on the SQL the database would receive, not on the
     * template. It never runs SQL; `get_var()` returns a preset value.
     */
    final class CountBlogsWpdb
    {
        public string $posts  = 'wp_posts';
        public string $prefix = 'wp_';

        /** @var list<string> */
        public array $statements = [];

        public string $varToReturn = '0';

        /**
         * @param mixed ...$args
         */
        public function prepare(string $query, ...$args): string
        {
            $i = 0;
            return (string) preg_replace_callback('/%([ds])/', static function (array $m) use (&$i, $args): string {
                $value = $args[$i++];
                return $m[1] === 'd' ? (string) (int) $value : "'" . addslashes((string) $value) . "'";
            }, $query);
        }

        /** @param string $sql */
        public function get_var($sql): string
        {
            $this->statements[] = $sql;
            return $this->varToReturn;
        }
    }

    /**
     * S-083: countBlogsByAuthor() compared the SMALLINT `act_module_id` to the
     * string 'blog', which MySQL casts to 0, so `blog_posts_written` counted
     * module-0 rows and was wrong on every profile. getActivities() fixed the
     * same defect in F-392 by binding FeedItemNormalizer::moduleIdsFor().
     */
    #[CoversClass(PeepSoActivityRepository::class)]
    final class PeepSoCountBlogsByAuthorTest extends TestCase
    {
        /** @var mixed */
        private $priorWpdb = null;
        private bool $hadWpdb = false;

        protected function setUp(): void
        {
            parent::setUp();
            $this->hadWpdb   = array_key_exists('wpdb', $GLOBALS);
            $this->priorWpdb = $GLOBALS['wpdb'] ?? null;
        }

        protected function tearDown(): void
        {
            if ($this->hadWpdb) {
                $GLOBALS['wpdb'] = $this->priorWpdb;
            } else {
                unset($GLOBALS['wpdb']);
            }
            parent::tearDown();
        }

        private function installWpdb(): CountBlogsWpdb
        {
            $wpdb = new CountBlogsWpdb();
            $GLOBALS['wpdb'] = $wpdb;

            return $wpdb;
        }

        /** ⭐ The module is the numeric blog id the feed maps 'blog' to, never the string. */
        public function testTheModuleIsBoundAsTheNumericBlogId(): void
        {
            $wpdb = $this->installWpdb();
            $ids  = FeedItemNormalizer::moduleIdsFor(['blog']);
            self::assertSame([204], $ids, 'fixture assumption: blog is module 204');

            PeepSoActivityRepository::countBlogsByAuthor(5);

            self::assertCount(1, $wpdb->statements);
            $sql = $wpdb->statements[0];
            self::assertMatchesRegularExpression('/a\.act_module_id\s+IN \(204\)/', $sql);
            self::assertStringNotContainsString("'blog'", $sql, 'a name against a SMALLINT is cast to 0');
            self::assertStringContainsString('p.post_author     = 5', $sql);
            self::assertStringContainsString("p.post_status     = 'publish'", $sql);
        }

        public function testTheCountComesFromTheQueryResult(): void
        {
            $wpdb = $this->installWpdb();
            $wpdb->varToReturn = '7';

            self::assertSame(7, PeepSoActivityRepository::countBlogsByAuthor(5));
        }

        public function testAnInvalidAuthorRunsNoQuery(): void
        {
            $wpdb = $this->installWpdb();

            self::assertSame(0, PeepSoActivityRepository::countBlogsByAuthor(0));
            self::assertSame(0, PeepSoActivityRepository::countBlogsByAuthor(-3));
            self::assertSame([], $wpdb->statements);
        }

        /** An empty module list is "no such module", never "no filter": 0, and no query is run. */
        public function testAnEmptyModuleListCountsNothingAndRunsNoQuery(): void
        {
            $wpdb = $this->installWpdb();
            $wpdb->varToReturn = '9';

            self::assertSame(0, PeepSoActivityRepository::countPublishedPostsByAuthorInModules(5, []));
            self::assertSame([], $wpdb->statements, 'an empty IN () must never reach the database');
        }

        public function testSeveralModulesAreBoundAsNumbers(): void
        {
            $wpdb = $this->installWpdb();

            PeepSoActivityRepository::countPublishedPostsByAuthorInModules(5, [204, 300]);

            self::assertMatchesRegularExpression('/a\.act_module_id\s+IN \(204,300\)/', $wpdb->statements[0]);
        }
    }
}
