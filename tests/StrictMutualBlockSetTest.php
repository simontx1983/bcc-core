<?php

declare(strict_types=1);

namespace BCC\Core\Tests\StrictMutualBlocks;

use BCC\Core\Repositories\PeepSoBlockRepository as Blocks;
use PHPUnit\Framework\TestCase;

/** Real strict producer against a recording driver; no database. */
final class StrictMutualBlockSetTest extends TestCase
{
    private mixed $prior;
    private StrictBlockWpdb $db;

    protected function setUp(): void
    {
        $this->prior = $GLOBALS['wpdb'] ?? null;
        $this->db = new StrictBlockWpdb();
        $GLOBALS['wpdb'] = $this->db;
    }

    protected function tearDown(): void { $GLOBALS['wpdb'] = $this->prior; }

    public function testConfirmedEmptyRowsStillRunTheBoundedExactPairQuery(): void
    {
        self::assertSame([], Blocks::getMutuallyBlockedSetStrictOrUnknown(7, [11, 12]));
        self::assertCount(1, $this->db->queries);
        self::assertStringContainsString('LIMIT 5', $this->db->queries[0]);
        self::assertStringContainsString('(blk_user_id = 7 AND blk_blocked_id IN (11,12))', $this->db->queries[0]);
        self::assertStringContainsString('(blk_blocked_id = 7 AND blk_user_id IN (11,12))', $this->db->queries[0]);
    }

    public function testBothDirectionsAreValidButOneOrderedPairCannotRepeat(): void
    {
        $this->db->answer = [self::pair(7, 11), self::pair(11, 7), self::pair(12, 7)];
        self::assertSame([11 => true, 12 => true], Blocks::getMutuallyBlockedSetStrictOrUnknown(7, [11, 12]));
        $this->db->answer = [self::pair(7, 11), self::pair(7, 11)];
        self::assertNull(Blocks::getMutuallyBlockedSetStrictOrUnknown(7, [11, 12]));
    }

    public function testMaximumInputHasExactlyThe201SentinelAndDoesNotTruncate(): void
    {
        $this->db->answer = array_merge(array_map(static fn(int $id): object => self::pair(7, $id), range(1000, 1099)),
            array_map(static fn(int $id): object => self::pair($id, 7), range(1000, 1099)));
        self::assertCount(100, Blocks::getMutuallyBlockedSetStrictOrUnknown(7, range(1000, 1099)));
        self::assertStringContainsString('LIMIT 201', $this->db->queries[0]);
        $this->db->answer[] = self::pair(7, 1000);
        self::assertNull(Blocks::getMutuallyBlockedSetStrictOrUnknown(7, range(1000, 1099)));
    }

    public function testOversizedRawInputIsRefusedEvenIfItWouldDeduplicate(): void
    {
        self::assertNull(Blocks::getMutuallyBlockedSetStrictOrUnknown(7, array_fill(0, 101, 11)));
        self::assertNull(Blocks::getMutuallyBlockedSetStrictOrUnknown(7, ['11']));
        self::assertNull(Blocks::getMutuallyBlockedSetStrictOrUnknown(0, [11]));
        self::assertSame([], $this->db->queries);
    }

    public function testEmptyAndSelfOnlyInputsNeedNoQuery(): void
    {
        self::assertSame([], Blocks::getMutuallyBlockedSetStrictOrUnknown(7, []));
        self::assertSame([], Blocks::getMutuallyBlockedSetStrictOrUnknown(7, [7, 7]));
        self::assertSame([], $this->db->queries);
    }

    public function testMalformedForeignAndUnboundedSuccessfulRowsAreUnknown(): void
    {
        foreach ([null, false, 'stale', [null], [self::pair(7, 999)], [self::pair(11, 12)], [self::pair(7, 7)],
            [(object) ['blk_user_id' => '7e0', 'blk_blocked_id' => '11']],
            [(object) ['blk_user_id' => '7', 'blk_blocked_id' => 11.0]],
            [(object) ['blk_user_id' => '7', 'blk_blocked_id' => null]],
        ] as $bad) {
            $this->db->answer = $bad;
            self::assertNull(Blocks::getMutuallyBlockedSetStrictOrUnknown(7, [11, 12]));
        }
    }

    public function testPreflushAndDriverErrorsDoNotReusePreviousRows(): void
    {
        $this->db->last_result = [self::pair(7, 11)];
        $this->db->earlyFailure = true;
        self::assertNull(Blocks::getMutuallyBlockedSetStrictOrUnknown(7, [11]));
        $this->db->earlyFailure = false;
        $this->db->error = 'synthetic driver fault';
        self::assertNull(Blocks::getMutuallyBlockedSetStrictOrUnknown(7, [11]));
    }

    public function testLegacyPredicateAndArgumentOrderAreUnchanged(): void
    {
        Blocks::getMutuallyBlockedSetOrUnknown(7, [11, 12]);
        $legacy = $this->db->queries[0];
        Blocks::getMutuallyBlockedSetStrictOrUnknown(7, [11, 12]);
        self::assertSame(preg_replace('/\s+/', ' ', trim($legacy)),
            preg_replace('/\s+/', ' ', trim(str_replace(' LIMIT 5', '', $this->db->queries[1]))));
    }

    private static function pair(int $from, int $to): object
    {
        return (object) ['blk_user_id' => (string) $from, 'blk_blocked_id' => (string) $to];
    }
}

final class StrictBlockWpdb
{
    public string $prefix = 'wp_';
    public string $last_error = '';
    public mixed $last_result = [];
    public mixed $answer = [];
    public bool $earlyFailure = false;
    public string $error = '';
    public array $queries = [];

    public function prepare(string $sql, mixed ...$args): string
    {
        $at = 0;
        return (string) preg_replace_callback('/%d/', static function () use ($args, &$at): string { return (string) $args[$at++]; }, $sql);
    }
    public function query(string $sql): int|false
    {
        $this->queries[] = $sql;
        if ($this->earlyFailure) { return false; }
        $this->last_error = $this->error;
        $this->last_result = $this->answer;
        return $this->error !== '' ? false : (is_array($this->answer) ? count($this->answer) : 0);
    }
}
