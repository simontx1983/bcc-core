<?php

declare(strict_types=1);

namespace BCC\Core\Tests\PostText {

    use BCC\Core\Feed\ActivityFeedService;
    use PHPUnit\Framework\Attributes\CoversClass;
    use PHPUnit\Framework\Attributes\DataProvider;
    use PHPUnit\Framework\Attributes\PreserveGlobalState;
    use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
    use PHPUnit\Framework\TestCase;
    use ReflectionMethod;

    /**
     * A post reads as it was typed, and post_content decides what there is to
     * read: the excerpt only gives back tag-shaped words, never a text that was
     * taken out or changed.
     *
     * The stored columns are what PeepSo and WordPress saved in a private
     * WordPress for an ordinary member and for an administrator.
     */
    #[CoversClass(ActivityFeedService::class)]
    #[RunTestsInSeparateProcesses]
    #[PreserveGlobalState(false)]
    final class PostTextAsTypedTest extends TestCase
    {
        private const LINK = '<a class="ps-media__link ps-media-link" href="https://x.io/p?a=1&amp;b=2" rel="nofollow">https://x.io/p?a=1&amp;b=2</a>';

        protected function setUp(): void
        {
            parent::setUp();
            eval('final class WP_Post { public int $ID = 0; public string $post_content = ""; public string $post_excerpt = ""; }');
            // Declared in this test's own process only: other test files have a get_post() of their own there.
            eval('namespace BCC\Core\Feed; function get_post(int $id) { return $GLOBALS["__post_text"][$id] ?? null; }');
            $GLOBALS['__post_text'] = [];
        }

        private static function shown(string $content, string $excerpt): string
        {
            $post               = new \WP_Post();
            $post->post_content = $content;
            $post->post_excerpt = $excerpt;

            return ActivityFeedService::plainTextOfPost($post);
        }

        /** @return array<string, array{string, string, string}> typed, post_content, post_excerpt */
        public static function savedPosts(): array
        {
            return [
                'a word in brackets, member'        => ['type <validator> here', 'type  here', 'type &lt;validator&gt; here'],
                'a word in brackets, administrator' => ['type <validator> here', 'type <validator> here', 'type &lt;validator&gt; here'],
                'code, member'                      => ['if (a<b && c>d) {}', 'if (a<b>d) {}', 'if (a&lt;b &amp;&amp; c&gt;d) {}'],
                'code, administrator'               => ['if (a<b && c>d) {}', 'if (a<b && c>d) {}', 'if (a&lt;b &amp;&amp; c&gt;d) {}'],
                'a tag somebody typed'              => ['use <b>bold</b> ok', 'use <b>bold</b> ok', 'use &lt;b&gt;bold&lt;/b&gt; ok'],
                'capital letters'                   => ['use <B>bold</B> ok', 'use <B>bold</B> ok', 'use &lt;B&gt;bold&lt;/B&gt; ok'],
                'a script tag, member'              => ['<script>alert(1)</script> hi', 'alert(1) hi', '&lt;script&gt;alert(1)&lt;/script&gt; hi'],
                'a script tag, administrator'       => ['<script>alert(1)</script> hi', '<script>alert(1)</script> hi', '&lt;script&gt;alert(1)&lt;/script&gt; hi'],
                'signs that are no tag'             => ['5 < 6 and 7 > 3', '5 &lt; 6 and 7 &gt; 3', '5 &lt; 6 and 7 &gt; 3'],
                'a heart and an ampersand'          => ['Tom & Jerry <3', 'Tom &amp; Jerry &lt;3', 'Tom &amp; Jerry &lt;3'],
                'an entity somebody typed'          => ['write &lt;b&gt; for bold', 'write <b> for bold', 'write &amp;lt;b&amp;gt; for bold'],
                'quotes and an emoji entity'        => ["it's \"<now>\" \u{1F600}", 'it\'s "" &#x1f600;', 'it&#039;s &quot;&lt;now&gt;&quot; &#x1f600;'],
                'a web address beside it'           => ['<note> https://x.io/p?a=1&b=2', ' ' . self::LINK, '&lt;note&gt; https://x.io/p?a=1&amp;b=2'],
                'two lines'                         => ["one <two>\nthree", "one \nthree", "one &lt;two&gt;\nthree"],
                'a mention beside it'               => ['<note> @peepso_user_42(Dana)', ' @peepso_user_42(Dana)', '&lt;note&gt; @peepso_user_42(Dana)'],
            ];
        }

        #[DataProvider('savedPosts')]
        public function testAPostReadsAsItWasTyped(string $typed, string $content, string $excerpt): void
        {
            self::assertSame($typed, self::shown($content, $excerpt));
        }

        /**
         * ⭐ Whatever was done to post_content alone, the excerpt brings nothing
         * back.
         *
         * @return array<string, array{string, string, string}> post_content, post_excerpt, shown
         */
        public static function changedPosts(): array
        {
            $excerpt = 'my number is 12345 &lt;call me&gt; today';

            return [
                'the text was emptied'                   => ['', $excerpt, ''],
                'only white space is left'               => [" \n", $excerpt, " \n"],
                'only an empty tag is left'              => ['<p></p>', $excerpt, ''],
                'both columns were emptied'              => ['', '', ''],
                'one word was taken out'                 => ['my number is  today', $excerpt, 'my number is  today'],
                'one digit was changed'                  => ['my number is 12346  today', $excerpt, 'my number is 12346  today'],
                'a capital letter was changed'           => ['My number is 12345  today', $excerpt, 'My number is 12345  today'],
                'a number between two signs was changed' => ['5 &lt; 1 and 7 &gt; 3', '5 &lt; 6 and 7 &gt; 3', '5 < 1 and 7 > 3'],
                'the end was cut'                        => ['my number is 12345', $excerpt, 'my number is 12345'],
                'something was added'                    => ['my number is 12345  today, edited', $excerpt, 'my number is 12345  today, edited'],
                'another text altogether'                => ['Removed by staff', $excerpt, 'Removed by staff'],
                'a member was taken out of a mention'    => ['with Deleted member ', 'with @peepso_user_42(Dana) &lt;3 &lt;b&gt;', 'with Deleted member '],
                'a web address was taken out'            => ['look  here', 'look https://x.io &lt;now&gt; here', 'look  here'],
                'the whole post stood between brackets'  => ['', '&lt;validator&gt;', ''],
            ];
        }

        #[DataProvider('changedPosts')]
        public function testTheExcerptNeverBringsBackWhatPostContentNoLongerSays(string $content, string $excerpt, string $expected): void
        {
            self::assertSame($expected, self::shown($content, $excerpt));
        }

        public function testAPostWithoutAnExcerptShowsItsContent(): void
        {
            self::assertSame('2 < 3', self::shown('2 &lt; 3', ''));
        }

        /** Nobody typed a "<": the excerpt isn't asked, so nothing changes for these posts. */
        public function testAPostWithoutASignShowsItsContent(): void
        {
            self::assertSame('see x.io', self::shown('see <a href="https://x.io">x.io</a>', 'see  x.io'));
        }

        public function testATextThatCannotBeReadShowsItsContent(): void
        {
            self::assertSame("\xFF a ", self::shown("\xFF a ", "\xFF a &lt;b&gt;"));
        }

        /** Entities coded over and over, or tags inside tags: no long work, and post_content is shown. */
        public function testATextThatDoesNotSettleShowsItsContent(): void
        {
            $deep = '&' . str_repeat('amp;', 1500) . 'lt;b&gt;';

            self::assertSame(ActivityFeedService::plainTextFromStoredContent('x' . $deep), self::shown('x' . $deep, 'x' . $deep . '&lt;b&gt;'));
        }

        // ── Through the feed ─────────────────────────────────────────────

        private static function feedText(int $postId): string
        {
            $m = new ReflectionMethod(ActivityFeedService::class, 'resolveBody');
            /** @var array{text: string} $body */
            $body = $m->invoke(null, (object) ['act_module_id' => 'status', 'act_external_id' => (string) $postId]);

            return $body['text'];
        }

        private static function save(int $postId, string $content, string $excerpt): void
        {
            $post                            = new \WP_Post();
            $post->post_content              = $content;
            $post->post_excerpt              = $excerpt;
            $GLOBALS['__post_text'][$postId] = $post;
        }

        public function testTheFeedShowsAPostAsItWasTyped(): void
        {
            self::save(7, 'type  here', 'type &lt;validator&gt; here');

            self::assertSame('type <validator> here', self::feedText(7));
        }

        /** An edit saves both columns; the feed shows the new text and nothing of the old one. */
        public function testTheFeedShowsAnEditedPost(): void
        {
            self::save(7, 'now  there', 'now &lt;operator&gt; there');

            self::assertSame('now <operator> there', self::feedText(7));
        }

        public function testTheFeedShowsNothingOfAnEmptiedOrMissingPost(): void
        {
            self::save(7, '', 'type &lt;validator&gt; here');

            self::assertSame('', self::feedText(7), 'emptied');
            self::assertSame('', self::feedText(8), 'the row is gone');
        }
    }
}
