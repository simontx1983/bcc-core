<?php

declare(strict_types=1);

namespace BCC\Core\Repositories\Tests\ClosedGroupAtOnce;

use BCC\Core\Repositories\CacheNumberClock;
use BCC\Core\Repositories\PeepSoGroupRepository;
use LiteSpeedLikeCache as Cache;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * A group that was just closed is on the list of the next request, and one
 * that was just opened is off it, whatever other requests did meanwhile. The
 * object cache here is one whose incr goes on from the copy a request took
 * earlier.
 */
#[CoversMethod(PeepSoGroupRepository::class, 'bustNonOpenGroupIdsCache')]
#[CoversMethod(PeepSoGroupRepository::class, 'getNonOpenGroupIdsStrict')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ClosedGroupIsListedAtOnceTest extends TestCase
{
    private const GROUP  = 'bcc_core:groups';
    private const NUMBER = 'non_open_gen';

    private ListWpdb $db;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/Stubs/litespeed-object-cache-stubs.php';
        require_once __DIR__ . '/Stubs/cache-number-clock-stub.php';
        Cache::reset(1_800_000_000);
        CacheNumberClock::$us   = 1_800_000_000_000_000;
        CacheNumberClock::$step = 1;
        $GLOBALS['wpdb'] = $this->db = new ListWpdb();
    }

    /** @return list<int>|null what a new request is told */
    private function read(): ?array
    {
        Cache::newRequest();

        return PeepSoGroupRepository::getNonOpenGroupIdsStrict();
    }

    private function close(int $group): void
    {
        $this->db->closed[] = $group;
        PeepSoGroupRepository::bustNonOpenGroupIdsCache();
    }

    private function closeInANewRequest(int $group): void
    {
        Cache::newRequest();
        $this->close($group);
    }

    /** A request that has read the list and is still running. */
    private function slowRequest(): int
    {
        $request = Cache::newRequest();
        PeepSoGroupRepository::getNonOpenGroupIdsStrict();

        return $request;
    }

    private function number(): int
    {
        Cache::newRequest();
        PeepSoGroupRepository::getNonOpenGroupIdsStrict();

        return (int) wp_cache_get(self::NUMBER, self::GROUP);
    }

    public function testTheListIsServedFromTheCacheUntilAGroupChanges(): void
    {
        self::assertSame([], $this->read());
        self::assertSame([], $this->read());
        self::assertSame(1, $this->db->reads);

        $this->closeInANewRequest(7);

        self::assertSame([7], $this->read());
        self::assertSame([7], $this->read());
        self::assertSame(2, $this->db->reads);
    }

    /** @return array<string, array{int}> */
    public static function closedInBetween(): array
    {
        return ['none' => [0], 'one' => [1], 'three' => [3]];
    }

    #[DataProvider('closedInBetween')]
    public function testAGroupClosedByASlowRequestIsListed(int $others): void
    {
        $this->read();
        $slow = $this->slowRequest();
        for ($i = 1; $i <= $others; $i++) {
            $this->closeInANewRequest($i);
            self::assertSame(range(1, $i), $this->read());
        }

        Cache::resume($slow);
        $this->close(50);

        self::assertSame([...array_slice([1, 2, 3], 0, $others), 50], $this->read());
    }

    public function testAGroupOpenedByASlowRequestIsOffTheList(): void
    {
        $this->db->closed = [7];
        $this->read();
        $slow = $this->slowRequest();
        $this->closeInANewRequest(8);
        self::assertSame([7, 8], $this->read());

        Cache::resume($slow);
        $this->db->closed = [8];
        PeepSoGroupRepository::bustNonOpenGroupIdsCache();

        self::assertSame([8], $this->read());
    }

    /** The cache may drop the number and keep the lists. */
    public function testALostNumberBringsNoEarlierListBack(): void
    {
        self::assertSame([], $this->read());
        $this->closeInANewRequest(7);
        self::assertSame([7], $this->read());

        Cache::evict(self::NUMBER, self::GROUP);
        self::assertSame([7], $this->read());

        Cache::evict(self::NUMBER, self::GROUP);
        $this->closeInANewRequest(8);
        self::assertSame([7, 8], $this->read());
    }

    /** @return array<string, array{int}> */
    public static function clockSteps(): array
    {
        return ['a microsecond apart' => [1], 'in the same microsecond' => [0]];
    }

    /** A second request closes a group while the first is between its clock and its store. */
    #[DataProvider('clockSteps')]
    public function testTwoGroupsClosedAtTheSameMomentAreBothListed(int $step): void
    {
        $this->read();
        CacheNumberClock::$us  += 1000;
        CacheNumberClock::$step = $step;

        $first = Cache::newRequest();
        $this->db->closed[] = 7;
        CacheNumberClock::$meanwhile = function () use ($first): void {
            $this->closeInANewRequest(8);
            self::assertSame([7, 8], $this->read());
            Cache::resume($first);
        };
        PeepSoGroupRepository::bustNonOpenGroupIdsCache();
        self::assertSame([7, 8], $this->read());

        CacheNumberClock::$step = 1;
        $this->closeInANewRequest(9);
        self::assertSame([7, 8, 9], $this->read());
    }

    /** The clock is set back while the number is there: the next numbers go on from the stored one. */
    public function testAClockThatIsSetBackRepeatsNothing(): void
    {
        $this->closeInANewRequest(1);
        $before = $this->number();
        CacheNumberClock::$us -= 5_000_000;

        $slow = $this->slowRequest();
        $this->closeInANewRequest(2);
        self::assertSame([1, 2], $this->read());
        Cache::resume($slow);
        $this->close(3);

        self::assertSame([1, 2, 3], $this->read());
        self::assertSame($before + 2, $this->number());
    }

    /** A number from before this rule, as int or string, is replaced on the first read, and the list is cached again. */
    #[DataProvider('smallNumbers')]
    public function testASmallNumberIsReplacedAndItsListNotServed(int|string $small): void
    {
        Cache::newRequest();
        wp_cache_set(self::NUMBER, $small, self::GROUP);
        wp_cache_set("non_open_group_ids:500:{$small}:strict:unpublished", [99], self::GROUP, 600);
        $this->db->closed = [7];

        self::assertSame([7], $this->read());
        self::assertSame([7], $this->read());
        self::assertSame(1, $this->db->reads);
        self::assertGreaterThan(1_000_000_000_000_000, $this->number());
    }

    /** @return array<string, array{int|string}> */
    public static function smallNumbers(): array
    {
        return ['zero' => [0], 'zero as text' => ['0'], 'five' => [5], 'five as text' => ['5']];
    }
}

/** The database: which groups are not open. */
final class ListWpdb
{
    public string $posts      = 'wp_posts';
    public string $postmeta   = 'wp_postmeta';
    public string $last_error = '';
    /** @var list<int> */
    public array $closed = [];
    public int $reads    = 0;
    /** @var list<string> */
    private array $result = [];

    public function prepare(string $query, mixed ...$args): string
    {
        return $query;
    }

    public function query(string $sql): int
    {
        ++$this->reads;
        $this->result = array_map('strval', $this->closed);

        return count($this->result);
    }

    /** @return list<string> */
    public function get_col(?string $sql = null): array
    {
        return $this->result;
    }
}
