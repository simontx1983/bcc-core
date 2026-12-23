<?php

declare(strict_types=1);

namespace BCC\Core\Wallet\Tests;

use BCC\Core\Wallet\ChallengeRepository;
use BCC\Core\Wallet\WalletIdentityService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * A sign-in text of its own for every request, named by its code.
 *
 * Against the REAL WalletIdentityService and ChallengeRepository over an
 * in-memory wp_options table with transactions:
 *   - every request gets a new text; none replaces or shares another;
 *   - a text that was not stored is never handed out;
 *   - a try is counted BEFORE the caller checks a signature, for the text's
 *     own address only; after the last one the text is dead; a count that
 *     could not be saved is a refusal; counting never extends the expiry;
 *   - a text is used up once, and only for its own address and chain;
 *   - unknown, expired, used up, another address and no tries left all
 *     answer the same null;
 *   - a code of the wrong form never reaches the database;
 *   - the shared text of /auth/wallet-nonce and this one never meet.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class OwnSignInTextTest extends TestCase
{
    private const ADDR  = '0xAbCdEf0000000000000000000000000000000001';
    private const OTHER = '0xAbCdEf0000000000000000000000000000000002';
    private const TRIES = 5;

    private \BccTxOptionsWpdb $db;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/Stubs/challenge-tx-wpdb.php';
        require_once __DIR__ . '/Stubs/site-url-stubs.php';
        \BccTestSiteUrls::reset();
        $this->db                    = new \BccTxOptionsWpdb();
        $GLOBALS['wpdb']             = $this->db;
        $GLOBALS['__bcc_transients'] = [];
        $GLOBALS['__bcc_clock']      = 1_800_000_000;
    }

    private static function issue(string $address = self::ADDR): string
    {
        $text = WalletIdentityService::issueOwnSignInText('ethereum', 1, $address);
        self::assertNotNull($text);
        return $text['nonce'];
    }

    private static function tryOnce(string $code, string $address = self::ADDR): ?array
    {
        return WalletIdentityService::countOwnSignInTry($code, $address, self::TRIES);
    }

    // ── issuing ─────────────────────────────────────────────────────────

    public function testEveryRequestGetsATextOfItsOwn(): void
    {
        $first  = WalletIdentityService::issueOwnSignInText('ethereum', 1, self::ADDR);
        $second = WalletIdentityService::issueOwnSignInText('ethereum', 1, self::ADDR);

        self::assertNotNull($first);
        self::assertNotNull($second);
        self::assertNotSame($first['nonce'], $second['nonce']);
        self::assertSame(['nonce', 'message', 'chain_slug', 'chain_id', 'wallet_address', 'expires_at'], array_keys($first), 'the shape the shared text has');
        self::assertMatchesRegularExpression('/\A[0-9a-f]{32}\z/', $first['nonce']);
        self::assertStringStartsWith('Sign in to Blue Collar Crypto (bluecollarcrypto.io). ', $first['message']);
        self::assertStringContainsString(' Code: ' . $first['nonce'], $first['message']);
        self::assertStringEndsWith(' Chain: ethereum', $first['message']);
        self::assertSame([1, 'ethereum', strtolower(self::ADDR), 1_800_000_300], [$first['chain_id'], $first['chain_slug'], $first['wallet_address'], $first['expires_at']]);

        self::assertSame($first['message'], self::tryOnce($first['nonce'])['message'] ?? null, 'the first is still good after the second');
        self::assertSame($second['message'], self::tryOnce($second['nonce'])['message'] ?? null);
    }

    public function testATextThatWasNotStoredIsNotHandedOut(): void
    {
        foreach (['insert_fails:_transient_timeout_', 'insert_fails:_transient_bcc_'] as $fault) {
            $this->db->faults = [$fault => true];
            self::assertNull(WalletIdentityService::issueOwnSignInText('ethereum', 1, self::ADDR), $fault);
        }
    }

    public function testTheCodeIsNotInTheNameOfTheRow(): void
    {
        $code = self::issue();

        self::assertCount(2, $this->db->rows);
        foreach (array_keys($this->db->rows) as $name) {
            self::assertStringNotContainsString($code, $name);
            self::assertLessThanOrEqual(191, strlen($name));
        }
    }

    // ── counting a try ──────────────────────────────────────────────────

    public function testFiveTriesAreAllowedAndTheSixthIsNot(): void
    {
        $code = self::issue();
        for ($i = 1; $i <= self::TRIES; $i++) {
            self::assertNotNull(self::tryOnce($code), 'try ' . $i);
        }

        self::assertNull(self::tryOnce($code), 'even with the right signature');
    }

    public function testAnotherAddressCountsNothing(): void
    {
        $code   = self::issue();
        $before = $this->db->rows;
        for ($i = 0; $i < self::TRIES + 1; $i++) {
            self::assertNull(self::tryOnce($code, self::OTHER));
        }
        self::assertSame($before, $this->db->rows, 'nothing written');

        self::assertNotNull(self::tryOnce($code, strtoupper(self::ADDR)), 'the owner still has every try; the case of the address does not matter');
    }

    public function testCountingDoesNotExtendTheExpiry(): void
    {
        $code   = self::issue();
        $expiry = array_values(array_filter($this->db->rows, static fn (string $n): bool => str_starts_with($n, '_transient_timeout_'), ARRAY_FILTER_USE_KEY));

        $GLOBALS['__bcc_clock'] += 299;
        self::assertSame(1_800_000_300, self::tryOnce($code)['expires_at'] ?? null);
        self::assertSame($expiry, array_values(array_filter($this->db->rows, static fn (string $n): bool => str_starts_with($n, '_transient_timeout_'), ARRAY_FILTER_USE_KEY)));

        $GLOBALS['__bcc_clock'] += 2;
        self::assertNull(self::tryOnce($code), 'expired');
        self::assertNull(WalletIdentityService::consumeOwnSignInText($code, self::ADDR, 1));
    }

    /** @return array<string, array{string}> */
    public static function faultsOfACount(): array
    {
        return [
            'the read fails'        => ['read_fails'],
            'the write fails'       => ['update_fails'],
            'the commit fails'      => ['commit_fails'],
            'the probe cannot tell' => ['release_other_error'],
        ];
    }

    #[DataProvider('faultsOfACount')]
    public function testATryThatCouldNotBeCountedIsRefused(string $fault): void
    {
        $code             = self::issue();
        $this->db->faults = [$fault => true];

        self::assertNull(self::tryOnce($code));
    }

    public function testCountingInsideACallersTransactionIsRefusedLoudly(): void
    {
        $code = self::issue();
        $this->db->query('START TRANSACTION');

        $this->expectException(\LogicException::class);
        self::tryOnce($code);
    }

    // ── using it up ─────────────────────────────────────────────────────

    public function testATextIsUsedUpOnce(): void
    {
        $code = self::issue();

        $text = WalletIdentityService::consumeOwnSignInText($code, self::ADDR, 1);
        self::assertSame($code, $text['nonce'] ?? null);
        self::assertSame([], $this->db->rows, 'both rows are gone');
        self::assertNull(WalletIdentityService::consumeOwnSignInText($code, self::ADDR, 1));
        self::assertNull(self::tryOnce($code));
    }

    /** Two sign-ins with one code: both were counted, one used it up. */
    public function testOfTwoSignInsAtTheSameTimeOneWins(): void
    {
        $code = self::issue();
        self::assertNotNull(self::tryOnce($code));
        self::assertNotNull(self::tryOnce($code));

        $won = [
            WalletIdentityService::consumeOwnSignInText($code, self::ADDR, 1) !== null,
            WalletIdentityService::consumeOwnSignInText($code, self::ADDR, 1) !== null,
        ];
        self::assertSame([true, false], $won);
    }

    public function testATextIsGoodForItsOwnAddressAndChainOnly(): void
    {
        self::assertNull(WalletIdentityService::consumeOwnSignInText(self::issue(), self::OTHER, 1), 'another address');
        self::assertNull(WalletIdentityService::consumeOwnSignInText(self::issue(), self::ADDR, 137), 'another chain');
        self::assertNotNull(WalletIdentityService::consumeOwnSignInText(self::issue(), strtoupper(self::ADDR), 1));
    }

    public function testAUseThatDidNotCommitIsNoUse(): void
    {
        $code             = self::issue();
        $this->db->faults = ['commit_fails' => true];

        self::assertNull(WalletIdentityService::consumeOwnSignInText($code, self::ADDR, 1));
    }

    // ── the code ────────────────────────────────────────────────────────

    /** @return array<string, array{string}> */
    public static function badCodes(): array
    {
        return [
            'empty'           => [''],
            'too short'       => [str_repeat('a', 31)],
            'too long'        => [str_repeat('a', 33)],
            'upper case'      => [str_repeat('A', 32)],
            'not hex'         => [str_repeat('g', 32)],
            'a trailing line' => [str_repeat('a', 32) . "\n"],
            'a wildcard'      => [str_repeat('%', 32)],
        ];
    }

    #[DataProvider('badCodes')]
    public function testACodeOfTheWrongFormNeverReachesTheDatabase(string $code): void
    {
        self::assertNull(self::tryOnce($code));
        self::assertNull(WalletIdentityService::consumeOwnSignInText($code, self::ADDR, 1));
        self::assertSame([], $this->db->log);
    }

    public function testAnUnknownCodeIsTheSameNull(): void
    {
        self::assertNull(self::tryOnce(str_repeat('a', 32)));
        self::assertNull(WalletIdentityService::consumeOwnSignInText(str_repeat('a', 32), self::ADDR, 1));
    }

    // ── the shared text is another family ───────────────────────────────

    public function testTheSharedTextAndAnOwnTextNeverMeet(): void
    {
        $shared = WalletIdentityService::generateAnonymousChallenge('ethereum', 1, self::ADDR);
        $code   = self::issue();

        self::assertNull(self::tryOnce($shared['nonce']), 'the shared code names no own text');
        self::assertNull(WalletIdentityService::consumeOwnSignInText($shared['nonce'], self::ADDR, 1));
        self::assertSame($shared, WalletIdentityService::generateAnonymousChallenge('ethereum', 1, self::ADDR), 'and is unchanged');

        foreach (array_keys($this->db->rows) as $name) {
            if (!str_contains($name, 'bcc_wc_anon_')) {
                self::assertStringContainsString('bcc_wc_own_', $name);
            }
        }
        self::assertNotNull(ChallengeRepository::peek('bcc_wc_own_' . hash('sha256', $code)));
    }
}
