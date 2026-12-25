<?php

declare(strict_types=1);

namespace BCC\Core\Tests;

use BCC\Core\Wallet\ChallengeRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * ChallengeRepository's in-transaction primitives (design §4.4, A2):
 *   - transactionState(): the shared probe (DB\TransactionState, tested in
 *     TransactionStateTest), answered here and counted as wallet_challenge;
 *   - consumeInTransaction(): the use-once step inside the caller's
 *     transaction, refused outside one;
 *   - update(): a compare-and-set in its own transaction, refused inside
 *     one.
 * Over an in-memory wp_options table with transaction semantics
 * (tests/Stubs/challenge-tx-wpdb.php).
 */
#[CoversClass(ChallengeRepository::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ChallengeRepositoryTransactionTest extends TestCase
{
    private \BccTxOptionsWpdb $db;

    protected function setUp(): void
    {
        require_once __DIR__ . '/Stubs/challenge-tx-wpdb.php';
        $this->db                    = new \BccTxOptionsWpdb();
        $GLOBALS['wpdb']             = $this->db;
        $GLOBALS['__bcc_transients'] = [];
        unset($GLOBALS['__bcc_errno'], $GLOBALS['__bcc_clock']);
    }

    private function seed(string $key, int $expiresIn = 600): void
    {
        $this->db->rows['_transient_' . $key]         = serialize(['nonce' => 'n-' . $key, 'expires_at' => time() + $expiresIn]);
        $this->db->rows['_transient_timeout_' . $key] = (string) (time() + $expiresIn);
    }

    // ── transactionState(): the shared probe, kept here ─────────────────
    //
    // The probe itself (DB\TransactionState::current()) is tested in
    // TransactionStateTest; these pin that this entry point answers the
    // same, with the same constant values, and counts its own UNKNOWNs.

    public function testTransactionStateAnswersWhatTheSharedProbeAnswers(): void
    {
        self::assertSame(
            [\BCC\Core\DB\TransactionState::INSIDE, \BCC\Core\DB\TransactionState::OUTSIDE, \BCC\Core\DB\TransactionState::UNKNOWN],
            [ChallengeRepository::TX_INSIDE, ChallengeRepository::TX_OUTSIDE, ChallengeRepository::TX_UNKNOWN]
        );
        self::assertSame(['inside', 'outside', 'unknown'], [ChallengeRepository::TX_INSIDE, ChallengeRepository::TX_OUTSIDE, ChallengeRepository::TX_UNKNOWN], 'the values callers compare against');

        self::assertSame(ChallengeRepository::TX_OUTSIDE, ChallengeRepository::transactionState());
        $this->db->query('START TRANSACTION');
        self::assertSame(ChallengeRepository::TX_INSIDE, ChallengeRepository::transactionState());
        $this->db->query('ROLLBACK');
        $this->db->faults = ['savepoint_fails' => true];
        self::assertSame(ChallengeRepository::TX_UNKNOWN, ChallengeRepository::transactionState());
    }

    // ── store(): the expiry row first, and a truthful answer ────────────

    public function testStoreWritesTheExpiryRowBeforeTheValueRow(): void
    {
        $order                 = [];
        $this->db->afterInsert = static function (string $name) use (&$order): void {
            $order[] = $name;
        };

        self::assertTrue(ChallengeRepository::store('k', ['nonce' => 'n', 'expires_at' => time() + 300], 300));
        self::assertSame(['_transient_timeout_k', '_transient_k'], $order);
        self::assertSame('n', ChallengeRepository::peek('k')['nonce'] ?? null);
    }

    public function testStoreSaysWhenAWriteFailed(): void
    {
        $payload          = ['nonce' => 'n', 'expires_at' => time() + 300];
        $this->db->faults = ['insert_fails:_transient_timeout_' => true];
        self::assertFalse(ChallengeRepository::store('k', $payload, 300));
        self::assertSame([], $this->db->rows, 'no value row without its expiry row: nothing would ever clean it up');

        $this->db->faults = ['insert_fails:_transient_k' => true];
        self::assertFalse(ChallengeRepository::store('k', $payload, 300));
        self::assertNull(ChallengeRepository::peek('k'));
    }

    /**
     * A stop between the two writes leaves the new expiry row beside the old
     * value row. Every reader asks the payload's own expires_at, so the old
     * challenge stays expired.
     */
    public function testAStopBetweenTheTwoWritesDoesNotReviveAnExpiredChallenge(): void
    {
        $this->seed('k', -5);
        $this->db->faults = ['insert_fails:_transient_k' => true];
        self::assertFalse(ChallengeRepository::store('k', ['nonce' => 'new', 'expires_at' => time() + 300], 300));
        self::assertGreaterThan(time(), (int) $this->db->rows['_transient_timeout_k'], 'the new expiry row landed');

        self::assertNull(ChallengeRepository::peek('k'));
        self::assertNull(ChallengeRepository::update('k', static fn (array $c): array => $c));
        $this->db->query('START TRANSACTION');
        self::assertNull(ChallengeRepository::consumeInTransaction('k'));
        $this->db->query('ROLLBACK');
        self::assertNull(ChallengeRepository::consume('k'));
    }

    /**
     * The clean-up runs while a fresh challenge is being stored under the key
     * of one that expired long ago, at each point between the writes.
     */
    public function testTheCleanUpNeverTakesAFreshChallengeStoredUnderAnOldKey(): void
    {
        foreach (['_transient_timeout_bcc_wc_k', '_transient_bcc_wc_k'] as $after) {
            $this->db->rows = [];
            $this->seed('bcc_wc_k', -7200);
            $this->db->afterInsert = static function (string $name) use ($after): void {
                if ($name === $after) {
                    \BCC\Core\Repositories\OptionCleanupRepository::deleteExpiredTransientPairs('bcc_wc_', 3600);
                }
            };
            self::assertTrue(ChallengeRepository::store('bcc_wc_k', ['nonce' => 'fresh', 'expires_at' => time() + 300], 300));

            self::assertSame('fresh', ChallengeRepository::consume('bcc_wc_k')['nonce'] ?? null, 'clean-up after ' . $after);
        }
    }

    public function testTheCleanUpTakesOnlyPairsLongExpiredWithAReadableExpiry(): void
    {
        $this->seed('bcc_wc_old', -3700);
        $this->seed('bcc_wc_just', -60);
        $this->seed('bcc_wc_live', 300);
        $this->seed('someone_else', -3700);
        foreach (['unreadable' => 'soon', 'empty' => '', 'zero' => '0'] as $key => $expiry) {
            $this->seed('bcc_wc_' . $key, -3700);
            $this->db->rows['_transient_timeout_bcc_wc_' . $key] = $expiry;
        }
        $this->seed('bcc_wc_missing', -3700);
        unset($this->db->rows['_transient_timeout_bcc_wc_missing']);
        $before = array_keys($this->db->rows);

        self::assertSame(2, \BCC\Core\Repositories\OptionCleanupRepository::deleteExpiredTransientPairs('bcc_wc_', 3600));

        self::assertSame(['_transient_bcc_wc_old', '_transient_timeout_bcc_wc_old'], array_values(array_diff($before, array_keys($this->db->rows))));
    }

    // ── a COMMIT that fails is not a success ────────────────────────────

    public function testAChallengeWhoseDeleteDidNotCommitIsNotHandedOut(): void
    {
        $this->seed('k');
        $this->db->faults = ['commit_fails' => true];

        self::assertNull(ChallengeRepository::consume('k'));
        self::assertArrayHasKey('_transient_k', $this->db->rows, 'it is still there, so it was not used up');
    }

    public function testAChangeThatDidNotCommitIsNotReportedAsMade(): void
    {
        $this->seed('k');
        $this->db->faults = ['commit_fails' => true];

        self::assertNull(ChallengeRepository::update('k', static fn (array $c): array => $c + ['tries' => 1]));
        self::assertArrayNotHasKey('tries', unserialize($this->db->rows['_transient_k']));
    }

    // ── consume(): owns its transaction ─────────────────────────────────

    public function testConsumeTakesTheChallengeInItsOwnTransaction(): void
    {
        $this->seed('k');

        self::assertSame('n-k', ChallengeRepository::consume('k')['nonce'] ?? null);
        self::assertArrayNotHasKey('_transient_k', $this->db->rows);
        self::assertContains('START TRANSACTION', $this->db->log);
        self::assertContains('COMMIT', $this->db->log);
        self::assertFalse($this->db->inTransaction);
    }

    /**
     * The MySQL 8 regression: right after START TRANSACTION, before any
     * statement, INFORMATION_SCHEMA.INNODB_TRX lists nothing, so the old
     * guard let consume() run inside the caller's transaction (where its
     * START TRANSACTION commits the caller's work). The probe sees it.
     */
    public function testConsumeIsRefusedInsideATransactionEvenBeforeItsFirstStatement(): void
    {
        $this->seed('k');
        $this->db->query('START TRANSACTION');
        $logFrom = count($this->db->log);

        try {
            ChallengeRepository::consume('k');
            self::fail('consumed inside the caller\'s transaction');
        } catch (\LogicException $e) {
            self::assertArrayHasKey('_transient_k', $this->db->rows, 'nothing taken');
            self::assertTrue($this->db->inTransaction, 'the caller\'s transaction is untouched');
            self::assertNotContains('START TRANSACTION', array_slice($this->db->log, $logFrom));
        }
    }

    /** A probe that cannot tell refuses: no transaction is opened and the challenge stays. */
    public function testConsumeRefusesWhenTheProbeCannotTell(): void
    {
        $this->seed('k');
        $this->db->faults = ['release_other_error' => true];

        self::assertNull(ChallengeRepository::consume('k'));
        self::assertArrayHasKey('_transient_k', $this->db->rows);
        self::assertNotContains('START TRANSACTION', $this->db->log);
    }

    // ── the probe reads the error NUMBER (security L2) ──────────────────

    private function withConnection(int $errno): void
    {
        $this->db->dbh       = (new \ReflectionClass(\mysqli::class))->newInstanceWithoutConstructor();
        $GLOBALS['__bcc_errno'] = $errno;
    }

    /** A server answering in another language (lc_messages) is still "outside" on error 1305. */
    public function testOutsideIsRecognisedByErrorNumberInAnyLanguage(): void
    {
        $this->db->localisedMessages = true;
        $this->withConnection(1305);

        self::assertSame(ChallengeRepository::TX_OUTSIDE, ChallengeRepository::transactionState());
        $this->seed('k');
        self::assertSame('n-k', ChallengeRepository::update('k', static fn (array $c): array => $c)['nonce'] ?? null, 'so update() still works');
    }

    public function testEveryUnknownProbeIsCounted(): void
    {
        $count = static fn (): int => \BCC\Core\Observability\DegradationMetrics::readEvent('wallet_challenge', 'tx_probe_unknown', time());

        ChallengeRepository::transactionState();
        $this->db->query('START TRANSACTION');
        ChallengeRepository::transactionState();
        $this->db->query('ROLLBACK');
        self::assertSame(0, $count(), 'inside and outside are not counted');

        $this->db->faults = ['release_other_error' => true];
        ChallengeRepository::transactionState();
        $this->db->faults = ['savepoint_fails' => true];
        ChallengeRepository::transactionState();
        self::assertSame(2, $count());
    }

    /** Security L2's outage case: a server answering in German still lets consume() take a challenge. */
    public function testConsumeWorksOnAServerWithLocalisedMessages(): void
    {
        $this->db->localisedMessages = true;
        $this->withConnection(1305);
        $this->seed('k');

        self::assertSame('n-k', ChallengeRepository::consume('k')['nonce'] ?? null);
    }

    // ── consumeInTransaction() ──────────────────────────────────────────

    /** Security L1: the row is checked under its lock BEFORE the delete. */
    public function testARefusedAcceptDeletesNothingEvenIfTheCallerCommits(): void
    {
        $this->seed('k');
        $this->db->query('START TRANSACTION');
        $logFrom = count($this->db->log);

        self::assertNull(ChallengeRepository::consumeInTransaction('k', static fn (array $c): bool => false));
        self::assertArrayHasKey('_transient_k', $this->db->rows, 'not deleted inside the transaction');
        self::assertSame([], array_values(array_filter(
            array_slice($this->db->log, $logFrom),
            static fn (string $q): bool => str_starts_with($q, 'DELETE')
        )), 'not even a DELETE is sent');
        $this->db->query('COMMIT');
        self::assertArrayHasKey('_transient_k', $this->db->rows, 'still there after the caller commits');

        $this->db->query('START TRANSACTION');
        $seen = null;
        $got  = ChallengeRepository::consumeInTransaction('k', static function (array $c) use (&$seen): bool {
            $seen = $c['nonce'] ?? null;
            return true;
        });
        self::assertSame('n-k', $seen, 'the check sees the stored challenge');
        self::assertSame('n-k', $got['nonce'] ?? null);
        self::assertArrayNotHasKey('_transient_k', $this->db->rows);
        $this->db->query('COMMIT');
    }

    public function testConsumeInTransactionIsRefusedOutsideATransaction(): void
    {
        $this->seed('k');
        try {
            ChallengeRepository::consumeInTransaction('k');
            self::fail('consumed outside a transaction');
        } catch (\LogicException $e) {
            self::assertArrayHasKey('_transient_k', $this->db->rows, 'nothing was deleted');
        }
    }

    public function testConsumeInTransactionIsRefusedWhenTheProbeCannotTell(): void
    {
        $this->seed('k');
        $this->db->query('START TRANSACTION');
        $this->db->faults = ['release_other_error' => true];

        $this->expectException(\LogicException::class);
        ChallengeRepository::consumeInTransaction('k');
    }

    public function testInsideATransactionItTakesTheChallengeAndLeavesTheCommitToTheCaller(): void
    {
        $this->seed('k');
        $this->db->query('START TRANSACTION');
        $logFrom = count($this->db->log);

        $challenge = ChallengeRepository::consumeInTransaction('k');

        self::assertSame('n-k', $challenge['nonce'] ?? null);
        self::assertArrayNotHasKey('_transient_k', $this->db->rows);
        self::assertArrayNotHasKey('_transient_timeout_k', $this->db->rows);
        self::assertTrue($this->db->inTransaction, 'not committed here');
        $mine = array_slice($this->db->log, $logFrom);
        self::assertNotContains('COMMIT', $mine);
        self::assertNotContains('ROLLBACK', $mine);

        $this->db->query('ROLLBACK');
        self::assertArrayHasKey('_transient_k', $this->db->rows, 'the caller\'s rollback restores it');
    }

    public function testAMissingOrExpiredChallengeIsNullAndNothingIsDeleted(): void
    {
        $this->seed('old', -5);
        $this->db->query('START TRANSACTION');

        self::assertNull(ChallengeRepository::consumeInTransaction('missing'));
        self::assertNull(ChallengeRepository::consumeInTransaction('old'));
        self::assertArrayHasKey('_transient_old', $this->db->rows);
    }

    public function testAFailedReadThrowsRatherThanReadingAsMissing(): void
    {
        $this->seed('k');
        $this->db->query('START TRANSACTION');
        $this->db->faults = ['read_fails' => true];

        $this->expectException(\RuntimeException::class);
        ChallengeRepository::consumeInTransaction('k');
    }

    /** wpdb's pre-flush bail: query() false, no last_error, the PREVIOUS rows still in last_result. */
    public function testAStaleResultIsNeverTakenForTheRow(): void
    {
        $this->seed('k');
        $this->db->query('START TRANSACTION');
        $this->db->last_result = [(object) ['option_value' => serialize(['nonce' => 'someone else', 'expires_at' => time() + 600])]];
        $this->db->faults      = ['pre_flush_bail' => true];

        $this->expectException(\RuntimeException::class);
        ChallengeRepository::consumeInTransaction('k');
    }

    public function testADeleteThatDoesNotRemoveExactlyOneRowThrows(): void
    {
        $this->seed('k');
        $this->db->query('START TRANSACTION');
        $this->db->faults = ['delete_zero' => true];

        $this->expectException(\RuntimeException::class);
        ChallengeRepository::consumeInTransaction('k');
    }

    // ── update() ────────────────────────────────────────────────────────

    public function testUpdateWritesTheChangeInItsOwnTransaction(): void
    {
        $this->seed('k');

        $out = ChallengeRepository::update('k', static function (array $c): array {
            $c['reserved'] = 'yes';
            return $c;
        });

        self::assertSame('yes', $out['reserved'] ?? null);
        self::assertSame('yes', unserialize($this->db->rows['_transient_k'])['reserved'] ?? null);
        self::assertContains('COMMIT', $this->db->log);
        self::assertFalse($this->db->inTransaction);
    }

    public function testARefusedChangeWritesNothing(): void
    {
        $this->seed('k');
        $before = $this->db->rows['_transient_k'];

        self::assertNull(ChallengeRepository::update('k', static fn (array $c): ?array => null));
        self::assertSame($before, $this->db->rows['_transient_k']);
        self::assertContains('ROLLBACK', $this->db->log);
        self::assertNotContains('COMMIT', $this->db->log);
        self::assertSame([], array_values(array_filter($this->db->log, static fn (string $q): bool => str_starts_with($q, 'UPDATE'))), 'not even an UPDATE is sent');
    }

    public function testUpdateOfAMissingOrExpiredChallengeIsNull(): void
    {
        $this->seed('old', -5);
        $called = false;
        $change = static function (array $c) use (&$called): array {
            $called = true;
            return $c;
        };

        self::assertNull(ChallengeRepository::update('missing', $change));
        self::assertNull(ChallengeRepository::update('old', $change));
        self::assertFalse($called, 'the change never sees a dead challenge');
    }

    public function testAFailedWriteOrReadIsNullAndRolledBack(): void
    {
        $this->seed('k');
        $this->db->faults = ['update_fails' => true];
        self::assertNull(ChallengeRepository::update('k', static fn (array $c): array => $c + ['x' => 1]));
        self::assertNotContains('COMMIT', $this->db->log);

        $this->db->faults = ['read_fails' => true];
        self::assertNull(ChallengeRepository::update('k', static fn (array $c): array => $c));
    }

    public function testUpdateIsRefusedInsideATransactionOrWhenTheProbeCannotTell(): void
    {
        $this->seed('k');
        $this->db->query('START TRANSACTION');
        try {
            ChallengeRepository::update('k', static fn (array $c): array => $c);
            self::fail('START TRANSACTION would have committed the caller\'s work');
        } catch (\LogicException $e) {
            self::assertTrue($this->db->inTransaction, 'the caller\'s transaction is untouched');
        }
        $this->db->query('ROLLBACK');

        $this->db->faults = ['release_other_error' => true];
        $this->expectException(\LogicException::class);
        ChallengeRepository::update('k', static fn (array $c): array => $c);
    }

    public function testAnExceptionFromTheChangeRollsBack(): void
    {
        $this->seed('k');
        try {
            ChallengeRepository::update('k', static function (array $c): array {
                throw new \DomainException('boom');
            });
            self::fail('swallowed');
        } catch (\DomainException $e) {
            self::assertFalse($this->db->inTransaction);
            self::assertContains('ROLLBACK', $this->db->log);
        }
    }
}
