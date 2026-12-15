<?php

declare(strict_types=1);

namespace BCC\Core\Repositories\Tests;

use BCC\Core\Repositories\PeepSoPagePrivacy;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Drives the real privacy producer's batch validation and shared status
 * verdict. Generated SQL is exercised on both database engines by Trust's
 * paired integration test; this double does not claim to execute SQL.
 */
#[CoversClass(PeepSoPagePrivacy::class)]
final class PeepSoPagePrivacyBatchTest extends TestCase
{
    private PagePrivacyBatchWpdb $db;
    private mixed $prior;

    protected function setUp(): void
    {
        $this->prior = $GLOBALS['wpdb'] ?? null;
        $this->db = new PagePrivacyBatchWpdb();
        $GLOBALS['wpdb'] = $this->db;
    }

    protected function tearDown(): void
    {
        if ($this->prior === null) {
            unset($GLOBALS['wpdb']);
        } else {
            $GLOBALS['wpdb'] = $this->prior;
        }
    }

    public function testOpenAndSecretPairsUseTheSameMembershipStatuses(): void
    {
        $this->db->secretRows = [(object) ['page_id' => '40', 'is_secret' => '0'], (object) ['page_id' => '41', 'is_secret' => '1']];
        $this->db->memberRows = [
            (object) ['page_id' => '41', 'user_id' => '1', 'pm_user_status' => 'member_owner'],
            (object) ['page_id' => '41', 'user_id' => '2', 'pm_user_status' => 'pending_user'],
            (object) ['page_id' => '41', 'user_id' => '3', 'pm_user_status' => 'pending_admin'],
            (object) ['page_id' => '41', 'user_id' => '4', 'pm_user_status' => 'banned'],
            (object) ['page_id' => '41', 'user_id' => '4', 'pm_user_status' => 'member'],
        ];
        $pairs = [['page_id' => 40, 'user_id' => 0]];
        foreach ([0, 1, 2, 3, 4, 5] as $userId) {
            $pairs[] = ['page_id' => 41, 'user_id' => $userId];
        }
        self::assertSame(['40:0' => true, '41:0' => false, '41:1' => true, '41:2' => true, '41:3' => false, '41:4' => false, '41:5' => false], PeepSoPagePrivacy::visiblePairs($pairs));
        self::assertCount(2, $this->db->queries);
        self::assertStringContainsString("CAST(bcc_page_priv.meta_value AS UNSIGNED) = 2", $this->db->queries[0]);
        self::assertSame(5, substr_count($this->db->queries[1], "ORDER BY (pm_user_status = 'banned') DESC, pm_id ASC"));
        self::assertSame(5, substr_count($this->db->queries[1], 'LIMIT 10'));
    }

    public function testTheSingleAndBatchStatusVerdictsAgree(): void
    {
        $this->db->secretRows = [(object) ['page_id' => 41, 'is_secret' => 1]];
        $this->db->legacySecret = true;
        foreach ([[], ['member'], ['member_manager'], ['pending_user'], ['pending_admin'], ['member', 'banned'], ['unknown']] as $statuses) {
            $this->db->legacyStatuses = $statuses;
            $this->db->memberRows = array_map(static fn (string $s): object => (object) ['page_id' => 41, 'user_id' => 1, 'pm_user_status' => $s], $statuses);
            self::assertSame(PeepSoPagePrivacy::isVisibleTo(41, 1), PeepSoPagePrivacy::visiblePairs([['page_id' => 41, 'user_id' => 1]])['41:1']);
        }
    }

    public function testAnOpenBatchNeedsOneQueryAndNoMemberRead(): void
    {
        $this->db->secretRows = [(object) ['page_id' => 40, 'is_secret' => 0]];
        $pairs = array_map(static fn (int $id): array => ['page_id' => 40, 'user_id' => $id], range(1, 500));
        $result = PeepSoPagePrivacy::visiblePairs($pairs);
        self::assertNotNull($result);
        self::assertCount(500, $result);
        self::assertNotContains(false, $result);
        self::assertCount(1, $this->db->queries);
    }

    public function testInputAndSqlBoundsRefuseRatherThanTruncate(): void
    {
        $pairs = array_map(static fn (int $id): array => ['page_id' => 40, 'user_id' => $id], range(1, 501));
        self::assertNull(PeepSoPagePrivacy::visiblePairs($pairs));
        self::assertSame([], $this->db->queries);
        $pairs = array_map(static fn (int $id): array => ['page_id' => $id, 'user_id' => 1], range(1, 101));
        self::assertNull(PeepSoPagePrivacy::visiblePairs($pairs));
        self::assertSame([], $this->db->queries);
        $this->db->postmeta = str_repeat('x', 262145);
        self::assertNull(PeepSoPagePrivacy::visiblePairs([['page_id' => 40, 'user_id' => 1]]));
        self::assertSame([], $this->db->queries);
    }

    public function testAQueryFailureNeverUsesPreviousRowsOrReturnsAPartialGrant(): void
    {
        $this->db->last_result = [(object) ['page_id' => 40, 'is_secret' => 0]];
        $this->db->failPrivacy = true;
        self::assertNull(PeepSoPagePrivacy::visiblePairs([['page_id' => 40, 'user_id' => 1]]));
        $this->db->failPrivacy = false;
        $this->db->secretRows = [(object) ['page_id' => 40, 'is_secret' => 0], (object) ['page_id' => 41, 'is_secret' => 1]];
        $this->db->failMembers = true;
        self::assertNull(PeepSoPagePrivacy::visiblePairs([['page_id' => 40, 'user_id' => 1], ['page_id' => 41, 'user_id' => 1]]));
    }

    public function testMissingDuplicateForeignAndMalformedSecretFactsAreUnknown(): void
    {
        foreach ([[], [(object) ['page_id' => 42, 'is_secret' => 0]], [(object) ['page_id' => 40, 'is_secret' => 2]], [(object) ['page_id' => 40, 'is_secret' => 0], (object) ['page_id' => 40, 'is_secret' => 0]]] as $rows) {
            $this->db->secretRows = $rows;
            self::assertNull(PeepSoPagePrivacy::visiblePairs([['page_id' => 40, 'user_id' => 1]]));
        }
    }

    public function testForeignMalformedAndOverflowingMembershipRowsAreUnknown(): void
    {
        $this->db->secretRows = [(object) ['page_id' => 40, 'is_secret' => 1]];
        foreach ([[(object) ['page_id' => 40, 'user_id' => 2, 'pm_user_status' => 'member']], [(object) ['page_id' => 40, 'user_id' => 1, 'pm_user_status' => null]], array_fill(0, 11, (object) ['page_id' => 40, 'user_id' => 1, 'pm_user_status' => 'member'])] as $rows) {
            $this->db->memberRows = $rows;
            self::assertNull(PeepSoPagePrivacy::visiblePairs([['page_id' => 40, 'user_id' => 1]]));
        }
    }

    public function testInvalidPagesAndAnEmptyBatchReadNothing(): void
    {
        self::assertSame([], PeepSoPagePrivacy::visiblePairs([]));
        self::assertSame(['0:1' => false], PeepSoPagePrivacy::visiblePairs([['page_id' => 0, 'user_id' => 1]]));
        self::assertSame([], $this->db->queries);
    }
}

final class PagePrivacyBatchWpdb
{
    public string $prefix = 'wp_';
    public string $postmeta = 'wp_postmeta';
    public string $last_error = '';
    /** @var list<object> */
    public array $last_result = [];
    /** @var list<object> */
    public array $secretRows = [];
    /** @var list<object> */
    public array $memberRows = [];
    /** @var list<string> */
    public array $queries = [];
    public bool $failPrivacy = false;
    public bool $failMembers = false;
    public bool $legacySecret = false;
    /** @var list<string> */
    public array $legacyStatuses = [];

    public function prepare(string $sql, mixed ...$args): string
    {
        $index = 0;
        return (string) preg_replace_callback('/%d/', static function () use (&$index, $args): string { return (string) (int) $args[$index++]; }, $sql);
    }

    public function query(string $sql): int|false
    {
        $this->queries[] = $sql;
        $members = str_contains($sql, 'peepso_page_members');
        if ($members ? $this->failMembers : $this->failPrivacy) {
            return false; // A pre-flush failure leaves last_result untouched.
        }
        $this->last_result = $members
            ? (str_contains($sql, 'bcc_priv_pair') ? $this->memberRows : array_map(static fn (string $s): object => (object) ['pm_user_status' => $s], $this->legacyStatuses))
            : (str_contains($sql, 'is_secret') ? $this->secretRows : ($this->legacySecret ? [(object) ['secret' => 1]] : []));
        return count($this->last_result);
    }

    public function get_var(?string $sql = null): mixed
    {
        return $this->last_result === [] ? null : 1;
    }

    /** @return list<string> */
    public function get_col(?string $sql = null): array
    {
        return array_map(static fn (object $row): string => (string) $row->pm_user_status, $this->last_result);
    }
}
