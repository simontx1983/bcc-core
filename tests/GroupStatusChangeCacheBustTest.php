<?php

declare(strict_types=1);

namespace BCC\Core\Repositories\Tests\GroupStatusBust;

use BCC\Core\Repositories\PeepSoGroupRepository;
use BCC\Core\Repositories\PeepSoHashtagRepository;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * The deny list holds every unpublished group, so a group entering or
 * leaving `publish` (taken offline, brought back; a Hall archived) must drop the cached list and the public trending ranking built on it at
 * once, never after a TTL. Driven through the real listener with the real
 * generation counter and transient doubles.
 */
#[CoversMethod(PeepSoGroupRepository::class, 'bustOnGroupStatusChange')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class GroupStatusChangeCacheBustTest extends TestCase
{
    private string $trendingKey;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/Stubs/object-cache-stubs.php';
        require_once __DIR__ . '/Stubs/public-trending-stubs.php';
        require_once __DIR__ . '/Stubs/wp-post-stub.php';
        \BccTestPersistentCache::reset();

        $this->trendingKey = (string) (new \ReflectionClassConstant(PeepSoHashtagRepository::class, 'PUBLIC_CACHE_KEY'))->getValue();
        $GLOBALS['__pt'] = ['transients' => [$this->trendingKey => ['cached ranking']], 'ttl' => []];
    }

    private static function post(string $type): \WP_Post
    {
        // The stub has no constructor (the argument is ignored); WordPress's
        // own takes the post object, so the call reads the same for both.
        $post            = new \WP_Post((object) ['post_type' => $type]);
        $post->post_type = $type;

        return $post;
    }

    private static function generation(): mixed
    {
        $key   = (string) (new \ReflectionClassConstant(PeepSoGroupRepository::class, 'NONOPEN_CACHE_KEY_GEN'))->getValue();
        $group = (string) (new \ReflectionClassConstant(PeepSoGroupRepository::class, 'NONOPEN_CACHE_GROUP'))->getValue();

        return wp_cache_get($key, $group);
    }

    /** @return array<string, array{string, string}> */
    public static function publishMoves(): array
    {
        return [
            'taken offline by PeepSo (publish → unpublish)' => ['unpublish', 'publish'],
            'published again by PeepSo (unpublish → publish)' => ['publish', 'unpublish'],
            'drafted (publish → draft)' => ['draft', 'publish'],
            'taken out of the trash (trash → publish)' => ['publish', 'trash'],
            'archived (publish → private)' => ['private', 'publish'],
            'brought back (private → publish)' => ['publish', 'private'],
            'trashed (publish → trash)' => ['trash', 'publish'],
            'created (new → publish)' => ['publish', 'new'],
        ];
    }

    /** ⭐ A group entering or leaving publish drops both caches. */
    #[DataProvider('publishMoves')]
    public function testAGroupEnteringOrLeavingPublishDropsBothCaches(string $new, string $old): void
    {
        $before = self::generation();

        PeepSoGroupRepository::bustOnGroupStatusChange($new, $old, self::post('peepso-group'));

        self::assertNotSame($before, self::generation(), 'the deny list generation moved');
        self::assertGreaterThan((int) $before, (int) self::generation(), 'and only goes up');
        self::assertArrayNotHasKey($this->trendingKey, $GLOBALS['__pt']['transients'], 'the trending ranking is dropped');
    }

    /** @return array<string, array{string, string}> */
    public static function samePublishNess(): array
    {
        return [
            'still published (publish → publish)' => ['publish', 'publish'],
            'still unpublished (unpublish → trash)' => ['trash', 'unpublish'],
            'still unpublished (draft → trash)' => ['trash', 'draft'],
            'still unpublished (private → draft)' => ['draft', 'private'],
        ];
    }

    /** A move that keeps the group published, or unpublished, changes nothing. */
    #[DataProvider('samePublishNess')]
    public function testAMoveThatKeepsPublishNessKeepsBothCaches(string $new, string $old): void
    {
        $before = self::generation();

        PeepSoGroupRepository::bustOnGroupStatusChange($new, $old, self::post('peepso-group'));

        self::assertSame($before, self::generation());
        self::assertArrayHasKey($this->trendingKey, $GLOBALS['__pt']['transients']);
    }

    /** Only groups: another post type's status, or no post at all, changes nothing. */
    public function testOnlyAGroupsStatusCounts(): void
    {
        $before = self::generation();

        PeepSoGroupRepository::bustOnGroupStatusChange('private', 'publish', self::post('post'));
        PeepSoGroupRepository::bustOnGroupStatusChange('private', 'publish', null);
        PeepSoGroupRepository::bustOnGroupStatusChange('private', 'publish', (object) ['post_type' => 'peepso-group']);

        self::assertSame($before, self::generation());
        self::assertArrayHasKey($this->trendingKey, $GLOBALS['__pt']['transients']);
    }

    /**
     * End to end: a list cached before the move is not served after it, so
     * a group taken offline joins the deny list on the next read, and leaves
     * it on the next read after it is published again.
     */
    public function testAListCachedBeforeTheMoveIsNotServedAfterIt(): void
    {
        $wpdb            = new CountingWpdb();
        $wpdb->next      = ['5'];
        $GLOBALS['wpdb'] = $wpdb;

        self::assertSame([5], PeepSoGroupRepository::getNonOpenGroupIdsStrict(500));
        $wpdb->next = ['9', '5'];
        self::assertSame([5], PeepSoGroupRepository::getNonOpenGroupIdsStrict(500), 'cached');

        PeepSoGroupRepository::bustOnGroupStatusChange('unpublish', 'publish', self::post('peepso-group'));

        self::assertSame([9, 5], PeepSoGroupRepository::getNonOpenGroupIdsStrict(500), 'read again after the move');
        self::assertSame(2, $wpdb->queryCount);

        $wpdb->next = ['5'];
        self::assertSame([9, 5], PeepSoGroupRepository::getNonOpenGroupIdsStrict(500), 'cached');

        PeepSoGroupRepository::bustOnGroupStatusChange('publish', 'unpublish', self::post('peepso-group'));

        self::assertSame([5], PeepSoGroupRepository::getNonOpenGroupIdsStrict(500), 'read again once it is back');
        self::assertSame(3, $wpdb->queryCount);
    }
}

/** Enough of `$wpdb` for getNonOpenGroupIdsStrict(): every query succeeds. */
final class CountingWpdb
{
    public string $posts      = 'wp_posts';
    public string $postmeta   = 'wp_postmeta';
    public string $last_error = '';
    public int $queryCount    = 0;
    /** @var list<string> */
    public array $next = [];
    /** @var list<string> */
    private array $result = [];

    /** @param mixed ...$args */
    public function prepare(string $query, ...$args): string
    {
        return $query;
    }

    /** @return int */
    public function query(string $sql)
    {
        ++$this->queryCount;
        $this->result = $this->next;

        return count($this->result);
    }

    /** @return list<string> */
    public function get_col(?string $sql = null): array
    {
        return $this->result;
    }
}
