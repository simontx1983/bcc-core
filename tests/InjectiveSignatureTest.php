<?php

declare(strict_types=1);

namespace BCC\Core\Tests;

use BCC\Core\Crypto\CosmosAddress;
use BCC\Core\Crypto\CosmosSignatureVerifier;
use BCC\Core\Crypto\Keccak256;
use BCC\Core\Crypto\Secp256k1;
use BCC\Core\Crypto\WalletVerifier;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Which hash CosmosSignatureVerifier::verify() expects, per chain: Injective
 * wallets sign the ADR-036 text with Keccak-256, every other supported Cosmos
 * chain with SHA-256. The prefix of the address decides, one hash per address.
 *
 * The signatures are fixed values: OpenSSL cannot sign a Keccak-256 digest
 * from PHP. They were made outside this code base, with @noble/curves and
 * throwaway keys that were not kept, over the ADR-036 text as JavaScript
 * writes it (JSON.stringify with sorted keys).
 */
#[CoversClass(CosmosSignatureVerifier::class)]
final class InjectiveSignatureTest extends TestCase
{
    private const MESSAGE = 'BCC Injective verify test vector #1';

    // One key, its address on Injective and on the Cosmos Hub, and both
    // hashes signed for each address.
    private const PUB           = 'Asynon04UuCoiVSdWF+B6+Y6DorjmxkDSw3Am1MFp07X';
    private const INJ           = 'inj1la8uy6qkdryj4mu4e56yvxd87z47540lm76exr';
    private const COSMOS        = 'cosmos1jq45nuzcx67yh68qd8pn0gk3xcppm99g038mac';
    private const INJ_KECCAK    = '9sAOequdstIUXsf3rroQ2IajgI1BMqKu9NHB/CK1bE5eXFXulSBC+350u0c7qytK4CiJlOcDZT9adGuAyHXdTA==';
    private const INJ_SHA256    = '5I8RSoqMgZPEaE7d1Rl+alh2JHnqY6u3wVnc9HGWTeJI39F2HMlrFtqASa2uSJ1xL88vE6/h8uDbe/Nihh/oJw==';
    private const COSMOS_SHA256 = 'A1Uhb9agYAi2DYv7XSK188huGrh4tuuWRV841uWsAWh2+OqTnU2gyfhnjywvDKBhpWqvkEYNxCKBh6gRftlKkQ==';
    private const COSMOS_KECCAK = '8sBtA18OCMW+DxJFTkC42PMsxPBm9E0XAN1p3ULeoU8H20vS2Dwm+hhKubyqD8vEIUqN+bKPiS78J16R/v0X0w==';

    // A second member's key, address and own valid signature.
    private const OTHER_PUB        = 'As9VKaSMgyNDzmQwGSBffsiUU3kUyrhxlKyI0qhtkleW';
    private const OTHER_INJ        = 'inj1vhlgmcneu8s3k6stu62le64vwn0epp2c48zk4h';
    private const OTHER_INJ_KECCAK = 'eoKhiYHGRFlIcBroV6F7kM54Iq4WnXjjXnIbhYndrn8YbUWpf7WBvU2y0GmMfcTS42jgAE7BkYmx0q1siOrbkg==';
    /** The second key's signature over the FIRST address's text. */
    private const OTHER_KEY_OVER_FIRST = 'BiyOEDd5Y6xlGIex68mAruxw3+N2ZSjGCslXITgsalU0Mwwuf7c8Z6WaByr0cjpKqCCqH6Z0KQMMsTNmm9XqAA==';
    /** The first key's signature over the SECOND address's text. */
    private const FIRST_KEY_OVER_OTHER = 'a9dBH10oF+ZNRWWEEGMsywfpDb6zDj7NyrHWcgbsqi0D89iv+6zFIT5YIOqF1aG9RbYHo3m9ti7oHvmih6fW4g==';

    /** A third key, for the same text signed under every other chain's prefix. */
    private const CHAINS_PUB = 'AkUXOTWGrfUFmt9DF76eZ0/wottrhBqn035lhisALV8E';

    protected function setUp(): void
    {
        if (!extension_loaded('gmp')) {
            self::markTestSkipped('secp256k1 checks require ext-gmp.');
        }
    }

    private static function verify(string $signature, string $address, string $pub, string $message = self::MESSAGE): bool
    {
        return CosmosSignatureVerifier::verify($message, $signature, $address, $pub);
    }

    // ── Accepted ────────────────────────────────────────────────────────

    public function testInjectiveSignatureOverKeccakIsAccepted(): void
    {
        self::assertTrue(self::verify(self::INJ_KECCAK, self::INJ, self::PUB));
        self::assertTrue(self::verify(self::OTHER_INJ_KECCAK, self::OTHER_INJ, self::OTHER_PUB));
    }

    public function testInjectiveSignatureIsAcceptedThroughTheWalletVerifier(): void
    {
        self::assertTrue(WalletVerifier::verify('cosmos', self::MESSAGE, self::INJ_KECCAK, self::INJ, ['pub_key' => self::PUB]));
    }

    public function testCosmosHubSignatureOverSha256IsAccepted(): void
    {
        self::assertTrue(self::verify(self::COSMOS_SHA256, self::COSMOS, self::PUB));
    }

    // ── One hash per chain ──────────────────────────────────────────────

    public function testInjectiveSignatureOverSha256IsRefused(): void
    {
        self::assertFalse(self::verify(self::INJ_SHA256, self::INJ, self::PUB));
    }

    public function testCosmosHubSignatureOverKeccakIsRefused(): void
    {
        self::assertFalse(self::verify(self::COSMOS_KECCAK, self::COSMOS, self::PUB));
    }

    /** @return iterable<string, array{string, string, string}> address, signature over SHA-256, signature over Keccak-256 */
    public static function sha256Chains(): iterable
    {
        yield 'cosmos' => [
            'cosmos17e5rxft984acuxswd8m9dd2fe78kgyrv3rqkne',
            'VyBMxyJ5sLBfOzJjUKzDBea3xACzFoVELXp1zWgFNcERjJKXM0FcQZCFqynfXsE0iwisIuu3oy1cDB5NytjZaA==',
            'AjOd+fG4mLucXkLIXtYN9eCVtiRaLuDwH9xos8LbSWJC/TMFbspchTeQEMuY0Uws1Lpa4KSPQw0ypS6hqcfMFQ==',
        ];
        yield 'osmo' => [
            'osmo17e5rxft984acuxswd8m9dd2fe78kgyrvecnx9t',
            'N2Pn7rw3jHmNloderPbEnolNgWsl1v3pd/RFdHpJ2VRYpUUdsthdvo2vPfsofYkgN7z61jBCyg//8B6GzwbRcg==',
            '7NVuumHUzcaAzMWVROkAYv/8OnrRkhwaSn+FX290Tpw3/wNyBxwjU7ozP4wsBGOAF7BmsC3SW+9iD0WYcaFk7g==',
        ];
        yield 'akash' => [
            'akash17e5rxft984acuxswd8m9dd2fe78kgyrvucd32r',
            'EnZgz2wmgAOjCD2XHuZ7EzzAzZ0nGjlKGAiEKVKhtwMhoHtrwkXQHy13W1YbQTuPu3ULGd3DiRAu37WCWF9eCw==',
            'Bp1kqxm3nPAXQiygHu8IX/2w9ai6qEYb6veJ3WkpDWI4DWVNXkwvj6Y+/PZ1Mwo3gZRfyWfId26O5m85lN0Eag==',
        ];
        yield 'juno' => [
            'juno17e5rxft984acuxswd8m9dd2fe78kgyrv83rd59',
            'zqy3FtRUKbqY2XeVXWZAtv1YuxZY5QEJpXS5tCqL4f0wkVN1yCjKPNb0aISJ6Jcbq3BDp2PohdGKY/naikMmVw==',
            'STCrEfeIVPajOOWip5WNWUGySliVpvOM7bp4naWUeFAa1PHDZpl7Pcjzf3tzVqiSwvj2s9TRShIr7cQ9P5vxtg==',
        ];
        yield 'thor' => [
            'thor17e5rxft984acuxswd8m9dd2fe78kgyrvhyedxx',
            'dKbGbtXUSBNq0Vy0AkRQjhAnTgis91NkYv06EpJE+yFmMDQEWAJ/0HjdgHMfQu+jOpI1iwBkQwYY4u+eKHHRzw==',
            'Qn14TXPhhWJDF1kep+IvghcdWWKJ/tzGDzuuzPWxbS4sfTmOpQsdl+jUsQn3iyhQBPB7aDSSa5DJKcwa6+4xAw==',
        ];
        yield 'jkl' => [
            'jkl17e5rxft984acuxswd8m9dd2fe78kgyrvgaw82x',
            'oi7LCq9AROnMXWoS5/3HUHnjOiUtBz17bwW7x2up0rw1BajjyGagN3ApGo6fuj626CZallaBVI2pfaqNNAi8aA==',
            'gG0bCOve5YXIOy+jGgFTQOXvCkFmB2jA6zSPJCe7VH9lURsFWzoVuv4W018VnU+Lbj5f8DskA9MMgVpp8CsP5Q==',
        ];
        yield 'cro' => [
            'cro17e5rxft984acuxswd8m9dd2fe78kgyrvfcg00g',
            'gllYrhK4AbX3UrTk/x9r4jOvKblZvGKtUlzutwZSFGB/nQOYeBcYWqJ7DTwEFTpNrvTAH81I1OkpI5B8g/iB7A==',
            'F8psgd3D/3H4reHG0PdSY11FuYX43nRG2zkE6nIzZkBYQP5WS0iWk+nWhJtDSBYYk5jpc/qYUC+QPsiIf6H0kw==',
        ];
        yield 'dungeon' => [
            'dungeon17e5rxft984acuxswd8m9dd2fe78kgyrvlslsez',
            '87SwY6X/p/nU6S8j4RLZLqQaLZ32s6S91Oo6cENGpycS45BMeRmr1vZEiZYVuKc25MR6Bkc0iFCEGxjWthHr8g==',
            'ak13TuLOCJ6nHKQ5VEsevlJN2g+XOdmGNMNCI0aqftBqWdeusJqK3bpt2HWoUmmGs4QBuCBBmSKqz7mAQshzbg==',
        ];
    }

    #[DataProvider('sha256Chains')]
    public function testEveryOtherChainStaysOnSha256(string $address, string $overSha256, string $overKeccak): void
    {
        self::assertTrue(self::verify($overSha256, $address, self::CHAINS_PUB));
        self::assertFalse(self::verify($overKeccak, $address, self::CHAINS_PUB));
    }

    // ── Key and address ─────────────────────────────────────────────────

    public function testAnotherKeysSignatureIsRefused(): void
    {
        self::assertFalse(self::verify(self::OTHER_KEY_OVER_FIRST, self::INJ, self::PUB), 'signature of another key, own key sent');
        self::assertFalse(self::verify(self::OTHER_KEY_OVER_FIRST, self::INJ, self::OTHER_PUB), 'signature and key of another member');
    }

    public function testAnotherMembersAddressIsRefused(): void
    {
        // The signature is right for this key and this text; the address
        // belongs to a different key.
        self::assertFalse(self::verify(self::FIRST_KEY_OVER_OTHER, self::OTHER_INJ, self::PUB));
        self::assertFalse(self::verify(self::OTHER_INJ_KECCAK, self::INJ, self::OTHER_PUB));
    }

    public function testInjectiveAddressMustComeFromTheEthereumStyleRule(): void
    {
        // The same key written with the hash-160 bytes under the inj prefix.
        $raw = base64_decode(self::PUB, true);
        self::assertIsString($raw);
        $bytes = CosmosAddress::bytesFromPubKey($raw, false);
        self::assertIsString($bytes);
        $address = \BCC\Core\Crypto\Bech32::encode('inj', $bytes);

        self::assertNotSame(self::INJ, $address);
        self::assertFalse(self::verify(self::INJ_KECCAK, $address, self::PUB));
    }

    // ── Integrity ───────────────────────────────────────────────────────

    public function testAnotherTextIsRefused(): void
    {
        self::assertFalse(self::verify(self::INJ_KECCAK, self::INJ, self::PUB, self::MESSAGE . '.'));
    }

    public function testHighSTwinIsRefused(): void
    {
        $rs = base64_decode(self::INJ_KECCAK, true);
        self::assertIsString($rs);
        $s    = gmp_sub(gmp_init(Secp256k1::N, 16), gmp_init(bin2hex(substr($rs, 32)), 16));
        $twin = substr($rs, 0, 32) . str_pad(gmp_export($s), 32, "\x00", STR_PAD_LEFT);

        self::assertFalse(self::verify(base64_encode($twin), self::INJ, self::PUB));
    }

    public function testASignatureThatIsNotSixtyFourBytesIsRefused(): void
    {
        $rs = (string) base64_decode(self::INJ_KECCAK, true);

        self::assertFalse(self::verify(base64_encode($rs . "\x00"), self::INJ, self::PUB));
        self::assertFalse(self::verify(base64_encode(substr($rs, 0, 63)), self::INJ, self::PUB));
        self::assertFalse(self::verify(base64_encode(str_repeat("\x00", 64)), self::INJ, self::PUB));
    }

    // ── A published value ───────────────────────────────────────────────

    /**
     * Injective's own SDK pins this signature: PrivateKey.sign() of the text
     * "hello injective" (InjectiveLabs/injective-ts, packages/sdk-ts,
     * PrivateKey.vectors.spec.ts, "signs the keccak256 hash of a message").
     * It holds our Keccak-256 and secp256k1 to a value we did not make.
     */
    public function testInjectivesPublishedSignatureVerifiesOverKeccakOnly(): void
    {
        $pub = (string) hex2bin('035ddc4d5642b9383e2f087b2ee88b7207f6286ebc9f310e9df1406eccc2c31813');
        $sig = (string) hex2bin('a9687d87721d4cbd88010bba47287aa3ad14e1a15903675d875350f85a9470f066a40913d891f82fb79d0451e4df1ef55b58e7f8f5cb150cf4a5276351e0e72c');

        self::assertTrue(Secp256k1::verifyDigest(Keccak256::hash('hello injective', true), $sig, $pub));
        self::assertFalse(Secp256k1::verifySha256('hello injective', $sig, $pub));
    }
}
