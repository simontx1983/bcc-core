<?php

declare(strict_types=1);

namespace BCC\Core\Repositories\Tests;

use BCC\Core\Repositories\PeepSoGroupRepository;
use PHPUnit\Framework\TestCase;

/** Strict raw facts for the exact-new-draft adapter; no WordPress/database. */
final class NewGroupStateTest extends TestCase
{
    private object $db;

    protected function setUp(): void
    {
        $this->db = new class {
            public string $prefix = 'wp_';
            public string $posts = 'wp_posts';
            public string $last_error = '';
            public mixed $last_result = [];
            public array $answers = [];
            public array $sql = [];
            public array $parameters = [];
            public int $calls = 0;
            public int $failAt = 0;
            public function prepare(string $sql, mixed ...$args): string { $this->parameters[] = $args; return $sql; }
            public function query(string $sql): int|false
            {
                $this->sql[] = $sql;
                ++$this->calls;
                if ($this->calls === $this->failAt) { return false; }
                $this->last_result = array_key_exists($this->calls - 1, $this->answers) ? $this->answers[$this->calls - 1] : [];
                return is_array($this->last_result) ? count($this->last_result) : 0;
            }
        };
        $this->db->answers = [
            [(object) ['ID' => '101', 'post_author' => '51', 'post_status' => 'draft', 'post_type' => 'peepso-group']],
            [(object) ['gm_group_id' => '101', 'gm_user_id' => '51', 'gm_user_status' => 'member_owner']],
        ];
        $GLOBALS['wpdb'] = $this->db;
    }

    protected function tearDown(): void { unset($GLOBALS['wpdb']); }

    public function testDraftAndPublishedStatesAreNotFilteredOutAndFactsStayBounded(): void
    {
        self::assertSame(['post' => ['owner_id' => 51, 'status' => 'draft', 'type' => 'peepso-group'], 'members' => [51 => 'member_owner']], PeepSoGroupRepository::getNewGroupState(101));
        self::assertSame(2, $this->db->calls);
        self::assertStringContainsString('LIMIT 2', $this->db->sql[0]);
        self::assertStringContainsString('LIMIT 3', $this->db->sql[1]);
        self::assertStringContainsString('ORDER BY gm_id ASC', $this->db->sql[1]);
        self::assertStringNotContainsString("post_status =", $this->db->sql[0]);
        self::assertSame([[101], [101]], $this->db->parameters);
    }

    public function testConfirmedAbsentPostAndMembersIsDifferentFromUnknown(): void
    {
        $this->db->answers = [[], []];
        self::assertSame(['post' => null, 'members' => []], PeepSoGroupRepository::getNewGroupState(101));
    }

    public function testFailureBeforeFlushCannotReuseAFormerSuccessfulState(): void
    {
        $this->db->failAt = 2;
        self::assertNull(PeepSoGroupRepository::getNewGroupState(101));
    }

    public function testNonArraySuccessIsUnknownRatherThanConfirmedAbsent(): void
    {
        $this->db->answers = [null, []];
        self::assertNull(PeepSoGroupRepository::getNewGroupState(101));
    }

    public function testForeignAndMalformedPostsAreRejected(): void
    {
        foreach ([['ID' => '102'], ['post_author' => null], ['post_author' => '51junk'], ['post_status' => null], ['post_type' => '']] as $changes) {
            $this->db->calls = 0;
            $this->db->answers[0] = [(object) ($changes + ['ID' => '101', 'post_author' => '51', 'post_status' => 'draft', 'post_type' => 'peepso-group'])];
            self::assertNull(PeepSoGroupRepository::getNewGroupState(101));
        }
    }

    public function testDuplicateOrOverflowingMembershipCannotProveActorAbsence(): void
    {
        $row = (object) ['gm_group_id' => '101', 'gm_user_id' => '51', 'gm_user_status' => 'member_owner'];
        foreach ([[$row, $row], [$row, (object) ['gm_group_id' => '101', 'gm_user_id' => '52', 'gm_user_status' => 'member'], (object) ['gm_group_id' => '101', 'gm_user_id' => '53', 'gm_user_status' => 'member']]] as $rows) {
            $this->db->calls = 0;
            $this->db->answers[1] = $rows;
            self::assertNull(PeepSoGroupRepository::getNewGroupState(101));
        }
    }

    public function testForeignOrMalformedMembershipCannotProveActorAbsence(): void
    {
        foreach ([['gm_group_id' => '102'], ['gm_user_id' => '51junk'], ['gm_user_status' => null]] as $changes) {
            $this->db->calls = 0;
            $this->db->answers[1] = [(object) ($changes + ['gm_group_id' => '101', 'gm_user_id' => '51', 'gm_user_status' => 'member_owner'])];
            self::assertNull(PeepSoGroupRepository::getNewGroupState(101));
        }
    }

    public function testInvalidIdDoesNotRead(): void
    {
        self::assertNull(PeepSoGroupRepository::getNewGroupState(0));
        self::assertSame(0, $this->db->calls);
    }
}
