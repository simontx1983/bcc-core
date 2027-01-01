<?php

declare(strict_types=1);

namespace BCC\Core\Repositories\Tests;

use BCC\Core\Repositories\PeepSoAlbumRepository;
use BCC\Core\Repositories\PeepSoGroupRepository;
use BCC\Core\Tests\Stubs\RenderingWpdb;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Halls, groups, group members, a member's groups and albums: "there are none" and "the read did not
 * run" are two answers.
 *
 * Each `...OrUnknown()` read answers null for a read that did not run, and
 * only then. The two that look up one row answer false, because null is "no
 * such row" there. Each older read keeps its answer: [] or 0 in both cases, the
 * same rows and the same statement on success, so a caller that still uses
 * it sees no change.
 */
#[CoversMethod(PeepSoGroupRepository::class, 'listHalls')]
#[CoversMethod(PeepSoGroupRepository::class, 'listHallsOrUnknown')]
#[CoversMethod(PeepSoGroupRepository::class, 'countHalls')]
#[CoversMethod(PeepSoGroupRepository::class, 'countHallsOrUnknown')]
#[CoversMethod(PeepSoGroupRepository::class, 'findHallBySlug')]
#[CoversMethod(PeepSoGroupRepository::class, 'findHallBySlugOrUnknown')]
#[CoversMethod(PeepSoGroupRepository::class, 'findGroupBySlug')]
#[CoversMethod(PeepSoGroupRepository::class, 'findGroupBySlugOrUnknown')]
#[CoversMethod(PeepSoGroupRepository::class, 'listBrowsableGroupIds')]
#[CoversMethod(PeepSoGroupRepository::class, 'listBrowsableGroupIdsOrUnknown')]
#[CoversMethod(PeepSoGroupRepository::class, 'getUserMemberGroupIds')]
#[CoversMethod(PeepSoGroupRepository::class, 'getUserMemberGroupIdsOrUnknown')]
#[CoversMethod(PeepSoGroupRepository::class, 'findManyByIds')]
#[CoversMethod(PeepSoGroupRepository::class, 'findManyByIdsOrUnknown')]
#[CoversMethod(PeepSoGroupRepository::class, 'listGroupMembers')]
#[CoversMethod(PeepSoGroupRepository::class, 'listGroupMembersOrUnknown')]
#[CoversMethod(PeepSoGroupRepository::class, 'countGroupMembers')]
#[CoversMethod(PeepSoGroupRepository::class, 'countGroupMembersOrUnknown')]
#[CoversMethod(PeepSoAlbumRepository::class, 'getAlbumsByOwner')]
#[CoversMethod(PeepSoAlbumRepository::class, 'getAlbumsByOwnerOrUnknown')]
final class ReadsThatReportAFailureTest extends TestCase
{
    private RenderingWpdb $wpdb;

    /** @var mixed */
    private $priorWpdb;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/Stubs/rendering-wpdb.php';
        require_once __DIR__ . '/Stubs/esc-sql-stub.php';
        $this->priorWpdb = $GLOBALS['wpdb'] ?? null;
        $this->wpdb      = new RenderingWpdb();
        $GLOBALS['wpdb'] = $this->wpdb;
    }

    protected function tearDown(): void
    {
        if ($this->priorWpdb === null) {
            unset($GLOBALS['wpdb']);
        } else {
            $GLOBALS['wpdb'] = $this->priorWpdb;
        }
        parent::tearDown();
    }

    /**
     * The new read, the older read, the rows the database returns, the
     * answer they become, the older read's answer to "none", and the new
     * read's answer to a failure where that isn't null.
     *
     * @return array<string, array{0: callable(): mixed, 1: callable(): mixed, 2: list<object>, 3: mixed, 4: list<object>, 5: mixed, 6?: false}>
     */
    public static function reads(): array
    {
        $hall   = (object) ['id' => '42', 'post_name' => 'cosmos-hall', 'post_title' => 'Cosmos Hall', 'member_count' => '3'];
        $member = ['user_id' => '7', 'role' => 'member_owner', 'joined_at' => '2026-12-01 10:00:00', 'gm_joined_utc' => '1796119200'];
        $album  = (object) ['pho_album_id' => '9', 'pho_owner_id' => '7', 'photo_count' => '2'];

        return [
            'Halls' => [
                static fn () => PeepSoGroupRepository::listHallsOrUnknown(5, 40, 15, 'cos', PeepSoGroupRepository::HALL_KIND_CHAIN),
                static fn () => PeepSoGroupRepository::listHalls(5, 40, 15, 'cos', PeepSoGroupRepository::HALL_KIND_CHAIN),
                [$hall], [$hall], [], [],
            ],
            'number of Halls' => [
                static fn () => PeepSoGroupRepository::countHallsOrUnknown(5, 'cos', PeepSoGroupRepository::HALL_KIND_CHAIN),
                static fn () => PeepSoGroupRepository::countHalls(5, 'cos', PeepSoGroupRepository::HALL_KIND_CHAIN),
                [(object) ['n' => '12']], 12, [(object) ['n' => '0']], 0,
            ],
            'groups by id' => [
                static fn () => PeepSoGroupRepository::findManyByIdsOrUnknown([42, 43]),
                static fn () => PeepSoGroupRepository::findManyByIds([42, 43]),
                [$hall], [42 => $hall], [], [],
            ],
            'one Hall' => [
                static fn () => PeepSoGroupRepository::findHallBySlugOrUnknown('cosmos-hall'),
                static fn () => PeepSoGroupRepository::findHallBySlug('cosmos-hall'),
                [$hall], $hall, [], null, false,
            ],
            'one Hall by id' => [
                static fn () => PeepSoGroupRepository::findHallByIdOrUnknown(42),
                static fn () => PeepSoGroupRepository::findHallById(42),
                [$hall], $hall, [], null, false,
            ],
            'one group' => [
                static fn () => PeepSoGroupRepository::findGroupBySlugOrUnknown('cosmos-hall'),
                static fn () => PeepSoGroupRepository::findGroupBySlug('cosmos-hall'),
                [$hall], $hall, [], null, false,
            ],
            'groups to browse' => [
                static fn () => PeepSoGroupRepository::listBrowsableGroupIdsOrUnknown(50, 'cos'),
                static fn () => PeepSoGroupRepository::listBrowsableGroupIds(50, 'cos'),
                [(object) ['ID' => '43'], (object) ['ID' => '42']], [43, 42], [], [],
            ],
            'groups of a member' => [
                static fn () => PeepSoGroupRepository::getUserMemberGroupIdsOrUnknown(7, 50),
                static fn () => PeepSoGroupRepository::getUserMemberGroupIds(7, 50),
                [(object) ['gm_group_id' => '43'], (object) ['gm_group_id' => '42']], [43, 42], [], [],
            ],
            'members' => [
                static fn () => PeepSoGroupRepository::listGroupMembersOrUnknown(42, 40, 15),
                static fn () => PeepSoGroupRepository::listGroupMembers(42, 40, 15),
                [(object) ($member + ['role_rank' => '1'])], [(object) $member], [], [],
            ],
            'number of members' => [
                static fn () => PeepSoGroupRepository::countGroupMembersOrUnknown(42),
                static fn () => PeepSoGroupRepository::countGroupMembers(42),
                [(object) ['n' => '5']], 5, [(object) ['n' => '0']], 0,
            ],
            'albums' => [
                static fn () => PeepSoAlbumRepository::getAlbumsByOwnerOrUnknown(7, 15),
                static fn () => PeepSoAlbumRepository::getAlbumsByOwner(7, 15),
                [$album], [$album], [], [],
            ],
        ];
    }

    /** @param list<object> $rows @param list<object> $noRows */
    #[DataProvider('reads')]
    public function testAFailedReadIsUnknownAndTheOlderReadStillAnswersNone(callable $new, callable $old, array $rows, mixed $answer, array $noRows, mixed $none, ?bool $unknown = null): void
    {
        $this->wpdb->errorOnQuery = 'Lost connection to MySQL server during query';

        self::assertSame($unknown, $new());
        self::assertSame($none, $old());
    }

    /**
     * wpdb can give up before it clears the previous query's rows, without
     * an error text. Those rows belong to another read and are never answered.
     *
     * @param list<object> $rows
     * @param list<object> $noRows
     */
    #[DataProvider('reads')]
    public function testAReadThatNeverStartedIsUnknownAndServesNoOlderRows(callable $new, callable $old, array $rows, mixed $answer, array $noRows, mixed $none, ?bool $unknown = null): void
    {
        $this->wpdb->last_result     = $rows;
        $this->wpdb->bailBeforeFlush = true;

        self::assertSame($unknown, $new());
        self::assertSame($none, $old());
    }

    /** @param list<object> $rows @param list<object> $noRows */
    #[DataProvider('reads')]
    public function testBothReadsGiveTheSameAnswerFromTheSameStatement(callable $new, callable $old, array $rows, mixed $answer, array $noRows, mixed $none): void
    {
        $this->wpdb->resultsToReturn = $rows;

        self::assertEquals($answer, $new());
        $statement = $this->wpdb->lastSql;
        self::assertEquals($answer, $old());
        self::assertSame($statement, $this->wpdb->lastSql);
        self::assertSame(2, $this->wpdb->queryCount, 'one statement each');
    }

    /** @param list<object> $rows @param list<object> $noRows */
    #[DataProvider('reads')]
    public function testNoneIsAnAnswerNotAFailure(callable $new, callable $old, array $rows, mixed $answer, array $noRows, mixed $none): void
    {
        $this->wpdb->resultsToReturn = $noRows;

        self::assertSame($none, $new());
        self::assertSame($none, $old());
    }

    /**
     * An error left behind by an earlier, unrelated query says nothing about
     * this one.
     *
     * @param list<object> $rows
     * @param list<object> $noRows
     */
    #[DataProvider('reads')]
    public function testAnEarlierErrorDoesNotSpoilThisRead(callable $new, callable $old, array $rows, mixed $answer, array $noRows, mixed $none): void
    {
        $this->wpdb->last_error      = 'an earlier statement failed';
        $this->wpdb->resultsToReturn = $rows;

        self::assertEquals($answer, $new());
    }

    /** A count always returns one row, so no row at all is a failure. */
    public function testACountWithoutARowIsAFailure(): void
    {
        self::assertNull(PeepSoGroupRepository::countHallsOrUnknown(null));
        self::assertNull(PeepSoGroupRepository::countGroupMembersOrUnknown(42));
    }

    /** Nothing to look up is an answer, and costs no statement. */
    public function testAnImpossibleIdIsNoneWithoutAStatement(): void
    {
        $this->wpdb->errorOnQuery = 'must not be reached';

        self::assertSame([], PeepSoGroupRepository::findManyByIdsOrUnknown([]));
        self::assertNull(PeepSoGroupRepository::findHallBySlugOrUnknown(''));
        self::assertNull(PeepSoGroupRepository::findHallByIdOrUnknown(0, 7));
        self::assertNull(PeepSoGroupRepository::findGroupBySlugOrUnknown(''));
        self::assertSame([], PeepSoGroupRepository::getUserMemberGroupIdsOrUnknown(0));
        self::assertSame([], PeepSoGroupRepository::listGroupMembersOrUnknown(0, 0, 20));
        self::assertSame([], PeepSoGroupRepository::listGroupMembersOrUnknown(42, 0, 0));
        self::assertSame(0, PeepSoGroupRepository::countGroupMembersOrUnknown(0));
        self::assertSame([], PeepSoAlbumRepository::getAlbumsByOwnerOrUnknown(0));
        self::assertSame(0, $this->wpdb->queryCount);
    }
}
