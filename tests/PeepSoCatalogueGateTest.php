<?php

declare(strict_types=1);

namespace BCC\Core\PeepSo\Tests;

use BCC\Core\PeepSo\PeepSoCatalogueGate;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * PeepSo's hourly products.json fetch is answered locally outside wp-admin
 * and left alone everywhere else.
 */
#[CoversClass(PeepSoCatalogueGate::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class PeepSoCatalogueGateTest extends TestCase
{
    /** The URL shape PeepSo builds on `init` (peepso/peepso.php). */
    private const PEEPSO_URL = 'https://peepso.com/products.json?version=7.0.0.0&wp_version=7.0.2'
        . '&locale=en_US&php=8.4.0&hide_bundle_offer=0';

    private const LOCAL_ANSWER = [
        'headers'  => [],
        'body'     => '{}',
        'response' => ['code' => 200, 'message' => 'OK'],
        'cookies'  => [],
        'filename' => null,
    ];

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/Stubs/peepso-catalogue-gate-stubs.php';
        \BccTestRequestContext::$admin = false;
    }

    /** @return iterable<string, array{string}> */
    public static function catalogueRequests(): iterable
    {
        yield 'PeepSo request with its query string' => [self::PEEPSO_URL];
        yield 'no query string' => ['https://peepso.com/products.json'];
        yield 'any other query string' => ['https://peepso.com/products.json?anything=1'];
        yield 'host case is not significant' => ['https://PeepSo.COM/products.json?version=1'];
        yield 'scheme case is not significant' => ['HTTPS://peepso.com/products.json'];
    }

    #[DataProvider('catalogueRequests')]
    public function testCatalogueGetIsAnsweredLocallyOutsideAdmin(string $url): void
    {
        self::assertSame(
            self::LOCAL_ANSWER,
            PeepSoCatalogueGate::answerOutsideAdmin(false, ['method' => 'GET', 'timeout' => 10], $url)
        );
    }

    #[DataProvider('catalogueRequests')]
    public function testCatalogueGetInsideAdminGoesToPeepSo(string $url): void
    {
        \BccTestRequestContext::$admin = true;

        self::assertFalse(PeepSoCatalogueGate::answerOutsideAdmin(false, ['method' => 'GET', 'timeout' => 10], $url));
    }

    /** @return iterable<string, array{string, string}> */
    public static function otherRequests(): iterable
    {
        yield 'licence and add-ons endpoint' => ['GET', 'https://peepso.com/?product_bundles_list'];
        yield 'vendor home page' => ['GET', 'https://peepso.com/'];
        yield 'emoji keywords' => ['GET', 'https://peepso.com/static/emoji/12.0/pl.json'];
        yield 'CDN host' => ['GET', 'https://cdn.peepso.com/products.json'];
        yield 'www host' => ['GET', 'https://www.peepso.com/products.json'];
        yield 'suffixed lookalike host' => ['GET', 'https://peepso.com.example.test/products.json'];
        yield 'prefixed lookalike host' => ['GET', 'https://notpeepso.com/products.json'];
        yield 'plain HTTP' => ['GET', 'http://peepso.com/products.json'];
        yield 'explicit port' => ['GET', 'https://peepso.com:443/products.json'];
        yield 'user info' => ['GET', 'https://user@peepso.com/products.json'];
        yield 'longer path' => ['GET', 'https://peepso.com/products.json/extra'];
        yield 'similar file name' => ['GET', 'https://peepso.com/products.json.bak'];
        yield 'path case differs' => ['GET', 'https://peepso.com/Products.json'];
        yield 'nested path' => ['GET', 'https://peepso.com/api/products.json'];
        yield 'relative URL' => ['GET', '/products.json'];
        yield 'unparseable URL' => ['GET', 'https:///products.json'];
        yield 'POST' => ['POST', self::PEEPSO_URL];
        yield 'HEAD' => ['HEAD', self::PEEPSO_URL];
        yield 'lower-case method' => ['get', self::PEEPSO_URL];
    }

    #[DataProvider('otherRequests')]
    public function testOtherRequestsAreUntouched(string $method, string $url): void
    {
        self::assertFalse(PeepSoCatalogueGate::answerOutsideAdmin(false, ['method' => $method], $url));
    }

    public function testRequestWithoutAMethodIsUntouched(): void
    {
        self::assertFalse(PeepSoCatalogueGate::answerOutsideAdmin(false, [], self::PEEPSO_URL));
    }

    public function testEarlierHttpPreemptionIsPreserved(): void
    {
        foreach ([['response' => ['code' => 503]], new \WP_Error('test_denied', 'Test refusal'), null, ''] as $preempt) {
            self::assertSame(
                $preempt,
                PeepSoCatalogueGate::answerOutsideAdmin($preempt, ['method' => 'GET'], self::PEEPSO_URL)
            );
        }
    }

    /**
     * PeepSo's contract, mirrored: it caches json_decode() of the body
     * through maybe_serialize() and re-fetches when `NULL == $cached`.
     * The local answer must survive that, or PeepSo would ask again, and
     * write its cache, on every request. "[]" and "null" fail it, which is
     * why the body is "{}".
     */
    public function testPeepSoKeepsTheLocalAnswerCached(): void
    {
        $answer = PeepSoCatalogueGate::answerOutsideAdmin(false, ['method' => 'GET'], self::PEEPSO_URL);
        self::assertIsArray($answer);
        self::assertIsString($answer['body']);

        self::assertFalse(self::peepsoWouldRefetch($answer['body']));
        self::assertTrue(self::peepsoWouldRefetch('[]'), 'An empty array reads as an empty cache.');
        self::assertTrue(self::peepsoWouldRefetch('null'), 'A JSON null reads as an empty cache.');
    }

    /** Wiring drift check only; the other tests execute the real callback. */
    public function testPluginRegistersTheCatalogueGate(): void
    {
        $source = file_get_contents(__DIR__ . '/../bcc-core.php');
        self::assertIsString($source);
        $registration = "add_filter('pre_http_request', [\\BCC\\Core\\PeepSo\\PeepSoCatalogueGate::class, 'answerOutsideAdmin'], 10, 3);";
        $compact = preg_replace('/\s+/', '', $source);
        self::assertIsString($compact);
        self::assertTrue(
            str_contains($compact, (string) preg_replace('/\s+/', '', $registration)),
            'The PeepSo catalogue gate must be registered with all three pre_http_request arguments.'
        );
    }

    /** PeepSo's cache check on `init`, applied to a stored body. */
    private static function peepsoWouldRefetch(string $body): bool
    {
        // PeepSo3_Mayfly stores maybe_serialize($value) and returns maybe_unserialize() of it.
        $cached = unserialize(serialize(json_decode($body)));

        // Loose on purpose: this is PeepSo's own comparison.
        return null == $cached;
    }
}
