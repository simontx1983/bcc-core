<?php

declare(strict_types=1);

namespace BCC\Core\Tests;

use BCC\Core\Log\Logger;
use BCC\Core\Security\Throttle;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;

/**
 * F-607 — the two trusted-proxy DIAGNOSTICS carry a keyed fingerprint of
 * `REMOTE_ADDR`, not the address.
 *
 * ⚠⚠ THIS IS NOT A GENERAL IP-LOGGING POLICY, AND THE DISTINCTION IS THE
 * POINT. Core deliberately logs `ip` and `ip_address` INTACT —
 * `Logger::isWalletAddressKey()` excludes both, with the reason stated there:
 * abuse investigation needs the real address. That decision is untouched.
 * These two lines are different: they answer "is `REMOTE_ADDR` in the
 * allowlist?", so the address itself does no work in them.
 *
 * The fingerprint reuses `Logger`'s existing keyed-HMAC core rather than a
 * second masker (§11).
 *
 * Separate processes: both diagnostics are once-per-request by design
 * (`static $warned` / `static $errored`), so a second call in the same process
 * is a no-op and would silently assert nothing.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ThrottleProxyDiagnosticsIpTest extends TestCase
{
    /** Synthetic, and chosen so every octet is distinctive in a haystack. */
    private const ADDR = '203.0.113.47';

    private string $errorLogFile = '';

    protected function setUp(): void
    {
        parent::setUp();

        // The fingerprint is salt-keyed; give it a deterministic salt.
        if (!function_exists('wp_salt')) {
            eval('function wp_salt($scheme = "auth") { return "unit-test-fixed-salt"; }');
        }
        // Logger::write() encodes the context with it; the pure-unit bootstrap
        // has no WordPress.
        if (!function_exists('wp_json_encode')) {
            eval('function wp_json_encode($data, $flags = 0, $depth = 512) { return json_encode($data, $flags, $depth); }');
        }

        // Make Logger fall through to error_log() without touching the
        // filesystem: a null log_file is exactly the state write() treats as
        // "no primary target".
        foreach (['initialised' => true, 'log_file' => null] as $name => $value) {
            $p = new ReflectionProperty(Logger::class, $name);
            $p->setAccessible(true);
            $p->setValue(null, $value);
        }

        $this->errorLogFile = (string) tempnam(sys_get_temp_dir(), 'f607log');
        ini_set('error_log', $this->errorLogFile);

        $_SERVER['REMOTE_ADDR'] = self::ADDR;
    }

    protected function tearDown(): void
    {
        if ($this->errorLogFile !== '' && file_exists($this->errorLogFile)) {
            @unlink($this->errorLogFile);
        }
        parent::tearDown();
    }

    private function callDiagnostic(string $method): string
    {
        $m = new ReflectionMethod(Throttle::class, $method);
        $m->setAccessible(true);
        $m->invoke(null, 'unit-test reason');

        return (string) @file_get_contents($this->errorLogFile);
    }

    private static function assertFingerprintedNotRaw(string $line): void
    {
        self::assertNotSame('', trim($line), 'the diagnostic must actually have been logged');
        self::assertStringContainsString('ip_fp:', $line, 'the line must carry a keyed fingerprint');
        self::assertStringNotContainsString(self::ADDR, $line, 'the raw address must not appear');
        // Not a truncation either: no octet-wise prefix of the address.
        self::assertStringNotContainsString('203.0.113', $line, 'a truncated address is still an address');
        // ⚠ And NOT mislabelled as a wallet - see the trap test below.
        self::assertStringNotContainsString('wallet_fp:', $line, 'an IP must not be labelled a wallet');
    }

    public function testTheMissingProxyConfigWarningCarriesAFingerprint(): void
    {
        self::assertFingerprintedNotRaw($this->callDiagnostic('warnMissingProxyConfig'));
    }

    public function testTheProductionMissingConfigErrorCarriesAFingerprint(): void
    {
        self::assertFingerprintedNotRaw($this->callDiagnostic('logMissingProxyConfig'));
    }

    /**
     * ⭐ CONTROL. An absent `REMOTE_ADDR` still reads as absent.
     *
     * Without this, fingerprinting the empty string would produce a stable
     * `ip_fp:` value that looks like a real client on every such line — the
     * same fingerprint for every request that has no address.
     */
    public function testAnAbsentRemoteAddrStillReadsAsUnknown(): void
    {
        unset($_SERVER['REMOTE_ADDR']);

        $line = $this->callDiagnostic('warnMissingProxyConfig');
        self::assertStringContainsString('unknown', $line);
        self::assertStringNotContainsString('ip_fp:', $line, 'nothing to fingerprint');
    }

    /**
     * ⚠⚠ THE `remote_address` TRAP, pinned so the key is never "tidied".
     *
     * `Logger`'s redaction matches wallet keys by SUBSTRING on "address". The
     * diagnostics key is `remote_addr`, which does not match, so the value
     * passes through as given — which is why these call sites fingerprint it
     * themselves.
     *
     * Rename that key to `remote_address` and the Logger would fingerprint it
     * as a WALLET: redacted output reached by the wrong path, and mislabelled.
     * This test states both halves, so anyone renaming the key sees why not.
     */
    public function testTheRemoteAddrKeyIsNotTreatedAsAWalletAndRenamingItWouldBe(): void
    {
        $redact = new ReflectionMethod(Logger::class, 'redactSensitive');
        $redact->setAccessible(true);

        // As the diagnostics send it: already fingerprinted, left alone.
        /** @var array<string, mixed> $asSent */
        $asSent = $redact->invoke(null, ['remote_addr' => 'ip_fp:deadbeef1234']);
        self::assertSame('ip_fp:deadbeef1234', $asSent['remote_addr'], 'the key must pass through untouched');

        // The trap: the same value under the renamed key becomes a "wallet".
        /** @var array<string, mixed> $renamed */
        $renamed = $redact->invoke(null, ['remote_address' => self::ADDR]);
        self::assertStringStartsWith(
            'wallet_fp:',
            (string) $renamed['remote_address'],
            'documents WHY the key must stay `remote_addr`: "address" matches the wallet rule'
        );

        // ⭐ And the documented decision is intact: `ip` / `ip_address` are
        // still logged as given, for abuse investigation.
        /** @var array<string, mixed> $intact */
        $intact = $redact->invoke(null, ['ip' => self::ADDR, 'ip_address' => self::ADDR]);
        self::assertSame(self::ADDR, $intact['ip'], 'core keeps abuse-investigation IPs intact');
        self::assertSame(self::ADDR, $intact['ip_address'], 'core keeps abuse-investigation IPs intact');
    }

    /**
     * The fingerprint is keyed and fails CLOSED: with no salt it must emit a
     * constant, never the address. An unkeyed hash of an IPv4 address is
     * brute-forceable in seconds, so a plain hash would be no protection.
     */
    public function testTheFingerprintIsStableKeyedAndNeverTheAddress(): void
    {
        $a = Logger::fingerprintIp(self::ADDR);
        $b = Logger::fingerprintIp(self::ADDR);

        self::assertSame($a, $b, 'same address, same fingerprint - a log must still correlate lines');
        self::assertNotSame(Logger::fingerprintIp('198.51.100.9'), $a, 'different addresses must differ');
        self::assertStringNotContainsString(self::ADDR, $a);
        self::assertSame('unknown', Logger::fingerprintIp(''));
        self::assertStringStartsWith('ip_fp:', $a);
    }
}
