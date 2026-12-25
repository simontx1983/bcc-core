<?php

declare(strict_types=1);

namespace BCC\Core\PeepSo\Tests;

use BCC\Core\PeepSo\PeepSoStoredAddress;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * Posts, comments and messages are stored without an address; PeepSo's limit on
 * failed sign-ins and password resets still gets it.
 */
#[CoversClass(PeepSoStoredAddress::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class PeepSoStoredAddressTest extends TestCase
{
    private const ADDRESS = '203.0.113.7';

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/Stubs/peepso-stored-address-stubs.php';
        \BccTestRunningHooks::$stack = ['peepso_get_ip_address'];
    }

    /** @return iterable<string, array{list<string>}> */
    public static function otherMoments(): iterable
    {
        yield 'no other hook' => [[]];
        yield 'a REST request' => [['rest_api_init']];
        yield 'a post being saved' => [['wp_insert_post']];
        yield 'a hook with a similar name' => [['authenticate_application_password']];
        yield 'after the sign-in' => [['wp_login']];
    }

    /** @param list<string> $hooks */
    #[DataProvider('otherMoments')]
    public function testTheAnswerIsEmptyOutsideTheSignInHooks(array $hooks): void
    {
        \BccTestRunningHooks::$stack = [...$hooks, 'peepso_get_ip_address'];

        self::assertSame('', PeepSoStoredAddress::keepForSignInOnly(self::ADDRESS));
        self::assertSame('', PeepSoStoredAddress::keepForSignInOnly(null), 'a request without an address');
    }

    /** @return iterable<string, array{string}> */
    public static function signInHooks(): iterable
    {
        yield 'the sign-in check' => ['authenticate'];
        yield 'a failed sign-in' => ['wp_login_failed'];
        yield 'the sign-in message' => ['wp_login_errors'];
        yield 'a password reset asked for' => ['retrieve_password_key'];
        yield 'whether a reset is allowed' => ['allow_password_reset'];
    }

    #[DataProvider('signInHooks')]
    public function testTheSignInLimitStillGetsTheAddress(string $hook): void
    {
        \BccTestRunningHooks::$stack = [$hook, 'peepso_get_ip_address'];

        self::assertSame(self::ADDRESS, PeepSoStoredAddress::keepForSignInOnly(self::ADDRESS));
        self::assertNull(PeepSoStoredAddress::keepForSignInOnly(null), 'nothing is made up');
    }

    /** PeepSo puts the value into SQL text, so no request header may ever become the answer. */
    public function testNoRequestHeaderBecomesTheAnswer(): void
    {
        foreach (['REMOTE_ADDR', 'HTTP_X_FORWARDED_FOR', 'HTTP_X_REAL_IP', 'HTTP_CLIENT_IP', 'HTTP_CF_CONNECTING_IP', 'HTTP_FORWARDED'] as $key) {
            $_SERVER[$key] = "198.51.100.9' OR '1'='1";
        }

        self::assertSame('', PeepSoStoredAddress::keepForSignInOnly(self::ADDRESS));

        \BccTestRunningHooks::$stack = ['authenticate', 'peepso_get_ip_address'];
        self::assertSame(self::ADDRESS, PeepSoStoredAddress::keepForSignInOnly(self::ADDRESS));
    }

    /** Wiring drift check only; the other tests execute the real callback. */
    public function testPluginRegistersTheFilter(): void
    {
        $source = file_get_contents(__DIR__ . '/../bcc-core.php');
        self::assertIsString($source);
        self::assertStringContainsString(
            "\nadd_filter('peepso_get_ip_address', [\\BCC\\Core\\PeepSo\\PeepSoStoredAddress::class, 'keepForSignInOnly']);\n",
            str_replace("\r\n", "\n", $source)
        );
    }
}
