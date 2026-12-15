<?php

declare(strict_types=1);

namespace BCC\Core\Feed {
    /** Test double for WordPress's get_post(): resolved from this namespace before the global function. */
    function get_post(int $id)
    {
        return $GLOBALS['__blog_row']['posts'][$id] ?? null;
    }

    function get_user_meta(int $id, string $key = '', bool $single = false)
    {
        $GLOBALS['__blog_row']['meta_reads'] = ($GLOBALS['__blog_row']['meta_reads'] ?? 0) + 1;
        return $GLOBALS['__blog_row']['meta'][$id][$key] ?? '';
    }
}

namespace BCC\Core\Tests\BlogRow {

    use BCC\Core\Feed\ActivityFeedService;
    use PHPUnit\Framework\Attributes\CoversClass;
    use PHPUnit\Framework\Attributes\PreserveGlobalState;
    use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
    use PHPUnit\Framework\TestCase;
    use ReflectionMethod;

    /**
     * S-100: a stored blog row has act_module_id '204' (a SMALLINT), never
     * 'blog'. resolveBody(), the author priming and the post priming all
     * compared to the name, so a real blog row got an empty body, no author
     * prime and no post prime. They share isBlogModule() now.
     */
    #[CoversClass(ActivityFeedService::class)]
    #[RunTestsInSeparateProcesses]
    #[PreserveGlobalState(false)]
    final class ActivityFeedBlogRowTest extends TestCase
    {
        protected function setUp(): void
        {
            parent::setUp();
            eval('final class WP_Post { public int $ID = 0; public int $post_author = 0; public string $post_excerpt = ""; }');
            $post               = new \WP_Post();
            $post->ID           = 77;
            $post->post_author  = 5;
            $post->post_excerpt = 'The set is becoming concentrated.';
            $GLOBALS['__blog_row'] = ['posts' => [77 => $post], 'meta' => [5 => ['bcc_handle' => 'alice']]];
        }

        /** @return array<string, mixed> */
        private static function body(string|int $module, int|string $externalId): array
        {
            $m = new ReflectionMethod(ActivityFeedService::class, 'resolveBody');
            $m->setAccessible(true);
            /** @var array<string, mixed> */
            return $m->invoke(null, (object) ['act_module_id' => $module, 'act_external_id' => $externalId]);
        }

        /**
         * ⭐ The stored shape: the Floor body of §3.3.8, not []. `full_text` is the empty
         * string there (the contract's Floor rule, and what BlogService ships), and
         * `author_handle` is not a documented field, so it is not sent.
         */
        public function testAStoredBlogRowGetsItsBody(): void
        {
            self::assertSame([
                'excerpt'    => 'The set is becoming concentrated.',
                'full_text'  => '',
                'wp_post_id' => 77,
            ], self::body('204', '77'));
        }

        public function testNoAuthorMetaIsReadForABlogBody(): void
        {
            $GLOBALS['__blog_row']['meta_reads'] = 0;
            self::body('204', '77');

            self::assertSame(0, $GLOBALS['__blog_row']['meta_reads'], 'a blog body reads nothing about its author');
        }

        public function testTheLegacyNameStillGetsTheSameBody(): void
        {
            self::assertSame(self::body('204', '77'), self::body('blog', '77'));
        }

        public function testABlogRowWithNoBackingPostHasAnEmptyExcerpt(): void
        {
            self::assertSame(['excerpt' => ''], self::body('204', '0'));
            self::assertSame(['excerpt' => ''], self::body('204', '999'), 'a deleted post');
        }

        public function testANonBlogNumericModuleIsNotGivenABlogBody(): void
        {
            self::assertSame([], self::body('206', '77'));
            self::assertSame([], self::body('2040', '77'));
        }

        /**
         * Source-text coverage only (hydrateRows() needs a database): the author priming no
         * longer collects blog post authors, since a blog body reads none, and nothing compares
         * to the name again.
         */
        public function testNothingComparesToTheNameAndNoBlogAuthorIsPrimed(): void
        {
            $src = (string) file_get_contents(dirname(__DIR__) . '/src/Feed/ActivityFeedService.php');

            // The one allowed comparison is the legacy-name branch inside isBlogModule() itself.
            self::assertSame(1, preg_match_all("/===\\s*'blog'/", $src), "act_module_id is '204'; a comparison to the name never matches a stored row");
            self::assertMatchesRegularExpression("/function isBlogModule\\(string \\\$module\\): bool\\s*\\{\\s*if \\(\\\$module === 'blog'\\)/", $src);
            self::assertStringNotContainsString('collectBlogPostIds', $src);
            self::assertStringNotContainsString('author_handle', $src, 'not a documented blog body field');
        }
    }
}
