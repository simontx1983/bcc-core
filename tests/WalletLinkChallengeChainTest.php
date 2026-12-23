<?php

declare(strict_types=1);

namespace BCC\Core\Wallet\Tests;

use BCC\Core\Contracts\WalletLinkWriteInterface;
use BCC\Core\ServiceLocator;
use BCC\Core\Wallet\WalletIdentityService;
use BCC\Core\Wallet\WalletVerificationRequest;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * verifyAndLink() links a wallet only on the chain its signed text was
 * issued for. The text names that chain, so the link never says anything
 * else.
 *
 * Real: WalletIdentityService, ChallengeRepository and the Ed25519 check,
 * with a real signature. Stand-ins: the options table, the link writer and
 * do_action().
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class WalletLinkChallengeChainTest extends TestCase
{
    private const USER = 7;

    private string $address;
    private string $secretKey;
    private object $writer;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/Stubs/challenge-options-wpdb.php';
        require_once __DIR__ . '/Stubs/site-url-stubs.php';
        require_once __DIR__ . '/Stubs/throttle-logger-stub.php';
        \BccTestSiteUrls::reset();
        $GLOBALS['wpdb'] = new \BccTestOptionsWpdb();
        \BCC\Core\DB\AdvisoryLock::$log  = [];
        \BCC\Core\DB\AdvisoryLock::$deny = false;

        $GLOBALS['__bcc_link_events'] = [];
        if (!function_exists('do_action')) {
            eval('function do_action(string $hook, ...$args): void { $GLOBALS["__bcc_link_events"][] = [$hook, ...$args]; }');
        }

        $pair            = sodium_crypto_sign_seed_keypair(str_repeat("\x07", 32));
        $this->secretKey = sodium_crypto_sign_secretkey($pair);
        $this->address   = self::base58(sodium_crypto_sign_publickey($pair));

        $this->writer = new class implements WalletLinkWriteInterface {
            /** @var list<array{int, string, string}> */
            public array $linked = [];

            public function linkWallet(int $userId, string $chainSlug, string $walletAddress, int $postId = 0, string $walletType = 'user', string $label = ''): int
            {
                $this->linked[] = [$userId, $chainSlug, $walletAddress];
                return 501;
            }

            public function unlinkWallet(int $userId, string $chainSlug, string $walletAddress): bool
            {
                return false;
            }
        };
        (new \ReflectionProperty(ServiceLocator::class, 'cache'))
            ->setValue(null, ['bcc.resolve.wallet_link_write' => $this->writer]);
    }

    private static function base58(string $bytes): string
    {
        $alphabet = '123456789ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz';
        $n        = gmp_import($bytes);
        $out      = '';
        while (gmp_cmp($n, 0) > 0) {
            [$n, $r] = gmp_div_qr($n, 58);
            $out     = $alphabet[gmp_intval($r)] . $out;
        }

        return str_repeat('1', strspn($bytes, "\0")) . $out;
    }

    private function issueAndSign(string $chainSlug, int $chainId): string
    {
        $challenge = WalletIdentityService::generateChallenge(self::USER, $chainSlug, $chainId, $this->address);

        return self::base58(sodium_crypto_sign_detached($challenge['message'], $this->secretKey));
    }

    /** @return array{success: bool, wallet_link_id: int, message: string} */
    private function link(string $signature, string $chainSlug, int $chainId): array
    {
        return WalletIdentityService::verifyAndLink(WalletVerificationRequest::fromArray([
            'userId'        => self::USER,
            'chainSlug'     => $chainSlug,
            'chainType'     => 'solana',
            'chainId'       => $chainId,
            'walletAddress' => $this->address,
            'signature'     => $signature,
        ]));
    }

    public function testATextLinksTheWalletOnTheChainItWasIssuedFor(): void
    {
        $result = $this->link($this->issueAndSign('chain-a', 1), 'chain-a', 1);

        self::assertTrue($result['success'], $result['message']);
        self::assertSame([[self::USER, 'chain-a', $this->address]], $this->writer->linked);
        self::assertSame([['bcc_wallet_verified', self::USER, 'chain-a', $this->address]], $GLOBALS['__bcc_link_events']);
    }

    public function testATextForAnotherChainLinksNothingAndIsSpent(): void
    {
        $signature = $this->issueAndSign('chain-a', 1);

        $result = $this->link($signature, 'chain-b', 2);

        self::assertFalse($result['success']);
        self::assertSame('Challenge not found or expired. Please try again.', $result['message']);
        self::assertSame([], $this->writer->linked);
        self::assertSame([], $GLOBALS['__bcc_link_events']);
        self::assertFalse($this->link($signature, 'chain-a', 1)['success'], 'single use, also after a refusal');
        self::assertSame([], $this->writer->linked);
    }

    /** The text is replaced between the caller's first look and the link. */
    public function testANewerTextForAnotherChainStopsTheLink(): void
    {
        $this->issueAndSign('chain-a', 1);
        $seen = WalletIdentityService::peekChallenge(self::USER, $this->address);
        self::assertSame(1, $seen['chain_id'] ?? null);

        $newer = $this->issueAndSign('chain-b', 2);

        self::assertFalse($this->link($newer, 'chain-a', 1)['success']);
        self::assertSame([], $this->writer->linked);
    }

    /** The id and the name must both match: neither stands in for the other. */
    public function testOneOfTheTwoMatchingIsNotEnough(): void
    {
        self::assertFalse($this->link($this->issueAndSign('chain-a', 1), 'chain-b', 1)['success']);
        self::assertFalse($this->link($this->issueAndSign('chain-a', 1), 'chain-a', 2)['success']);
        self::assertSame([], $this->writer->linked);
    }

    public function testAStoredTextWithoutAChainLinksNothing(): void
    {
        $signature = $this->issueAndSign('chain-a', 1);
        $db        = $GLOBALS['wpdb'];
        $key       = '_transient_bcc_wc_' . self::USER . '_' . md5(strtolower($this->address));
        $row       = unserialize($db->rows[$key]);
        unset($row['chain_id']);
        $db->rows[$key] = serialize($row);

        self::assertFalse($this->link($signature, 'chain-a', 1)['success']);
        self::assertSame([], $this->writer->linked);
    }
}
