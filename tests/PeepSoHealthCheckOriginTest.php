<?php

declare(strict_types=1);

namespace BCC\Core\Support\Tests;

use BCC\Core\Support\HeadlessOrigin;
use BCC\Core\Support\PeepSoHealthHttpStub;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[CoversMethod(HeadlessOrigin::class, 'routePeepSoHealthCheck')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class PeepSoHealthCheckOriginTest extends TestCase
{
    private const PATH = '/peepsoajax/adminAddons.check_license';

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/Stubs/site-url-stubs.php';
        require_once __DIR__ . '/Stubs/peepso-health-http-stubs.php';
        \BccTestSiteUrls::reset();
        PeepSoHealthHttpStub::$requests = [];
    }

    public function testProbeReachesWordPressWithItsAuthenticationAndTimeout(): void
    {
        $args = [
            'method' => 'GET',
            'headers' => ['x-peepso-nonce' => 'test-nonce', 'cookie' => 'wordpress_logged_in=test-only'],
            'timeout' => 30,
            'sslverify' => false,
            'redirection' => 5,
            '_redirection' => 5,
        ];

        $response = HeadlessOrigin::routePeepSoHealthCheck(false, $args, \BccTestSiteUrls::$home . self::PATH);

        self::assertSame(PeepSoHealthHttpStub::$response, $response);
        self::assertCount(1, PeepSoHealthHttpStub::$requests);
        self::assertSame(\BccTestSiteUrls::$site . self::PATH, PeepSoHealthHttpStub::$requests[0]['url']);
        $expected = array_replace($args, ['sslverify' => true, 'redirection' => 0, '_redirection' => 0]);
        self::assertSame($expected, PeepSoHealthHttpStub::$requests[0]['args']);
    }

    /** @return iterable<string, array{string, string}> */
    public static function unrelatedRequests(): iterable
    {
        yield 'native CMS endpoint' => ['GET', 'https://cms.bluecollarcrypto.io' . self::PATH];
        yield 'another AJAX action' => ['GET', 'https://bluecollarcrypto.io/peepsoajax/activity.show'];
        yield 'vendor license request' => ['GET', 'https://peepso.com/'];
        yield 'ordinary frontend page' => ['GET', 'https://bluecollarcrypto.io/'];
        yield 'query parameters' => ['GET', 'https://bluecollarcrypto.io' . self::PATH . '?extra=1'];
        yield 'lookalike host' => ['GET', 'https://bluecollarcrypto.io.example.test' . self::PATH];
        yield 'POST' => ['POST', 'https://bluecollarcrypto.io' . self::PATH];
        yield 'HEAD' => ['HEAD', 'https://bluecollarcrypto.io' . self::PATH];
    }

    #[DataProvider('unrelatedRequests')]
    public function testUnrelatedRequestsStayWithWordPressHttp(string $method, string $url): void
    {
        self::assertFalse(HeadlessOrigin::routePeepSoHealthCheck(false, ['method' => $method], $url));
        self::assertSame([], PeepSoHealthHttpStub::$requests);
    }

    public function testEarlierHttpPreemptionIsPreserved(): void
    {
        foreach ([['response' => ['code' => 503]], new \WP_Error('test_denied', 'Test refusal')] as $preempt) {
            self::assertSame($preempt, HeadlessOrigin::routePeepSoHealthCheck(
                $preempt,
                ['method' => 'GET'],
                \BccTestSiteUrls::$home . self::PATH
            ));
        }
        self::assertSame([], PeepSoHealthHttpStub::$requests);
    }

    /** @return iterable<string, array{string, string}> */
    public static function siteBases(): iterable
    {
        yield 'different subdirectories' => ['https://app.example.test/community', 'https://cms.example.test/wordpress'];
        yield 'WordPress subdirectory on the same host' => ['https://example.test', 'https://example.test/wordpress'];
        yield 'local ports' => ['http://example.test:3000', 'http://example.test:10003'];
        yield 'trailing slashes' => ['https://app.example.test/', 'https://cms.example.test/wordpress/'];
    }

    #[DataProvider('siteBases')]
    public function testConfiguredWordPressBaseIsUsed(string $home, string $site): void
    {
        \BccTestSiteUrls::$home = $home;
        \BccTestSiteUrls::$site = $site;

        HeadlessOrigin::routePeepSoHealthCheck(false, ['method' => 'GET'], rtrim($home, '/') . self::PATH);

        self::assertSame(rtrim($site, '/') . self::PATH, PeepSoHealthHttpStub::$requests[0]['url']);
    }

    public function testUnsplitInstallIsUntouched(): void
    {
        \BccTestSiteUrls::unsplit('https://example.test');

        self::assertFalse(HeadlessOrigin::routePeepSoHealthCheck(false, ['method' => 'GET'], \BccTestSiteUrls::$home . self::PATH));
        self::assertSame([], PeepSoHealthHttpStub::$requests);
    }

    public function testUnusableConfiguredOriginsAreNotRouted(): void
    {
        foreach ([['invalid-home', 'https://cms.example.test'], ['https://app.example.test', 'invalid-site']] as [$home, $site]) {
            \BccTestSiteUrls::$home = $home;
            \BccTestSiteUrls::$site = $site;
            self::assertFalse(HeadlessOrigin::routePeepSoHealthCheck(false, ['method' => 'GET'], $home . self::PATH));
        }
        self::assertSame([], PeepSoHealthHttpStub::$requests);
    }

    public function testTransportFailureIsReturnedWithoutRetryingTheFrontend(): void
    {
        $error = new \WP_Error('http_request_failed', 'Test transport failure');
        PeepSoHealthHttpStub::$response = $error;

        self::assertSame($error, HeadlessOrigin::routePeepSoHealthCheck(false, ['method' => 'GET'], \BccTestSiteUrls::$home . self::PATH));
        self::assertCount(1, PeepSoHealthHttpStub::$requests);
    }

    /** Wiring drift check only; the other tests execute the real callback. */
    public function testPluginRegistersTheHealthCheckFilter(): void
    {
        $source = file_get_contents(__DIR__ . '/../bcc-core.php');
        self::assertIsString($source);
        $registration = "add_filter('pre_http_request', [\\BCC\\Core\\Support\\HeadlessOrigin::class, 'routePeepSoHealthCheck'], 10, 3);";
        $compact = preg_replace('/\s+/', '', $source);
        self::assertIsString($compact);
        self::assertTrue(
            str_contains($compact, (string) preg_replace('/\s+/', '', $registration)),
            'The PeepSo health callback must be registered with all three pre_http_request arguments.'
        );
    }
}
