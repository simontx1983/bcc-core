<?php

declare(strict_types=1);

namespace BCC\Core\Http\Tests;

use BCC\Core\Http\SafeHttpClient;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use WP_Error;

/**
 * What the reader of several addresses says about each one, with real
 * requests to a small server on this machine: an answer is an array with its
 * code and body, and anything else is a WP_Error at its own place.
 *
 * It calls the step that sends one group. The checks before it (which hosts
 * may be asked at all) refuse 127.0.0.1, rightly, and have their own tests.
 */
#[CoversClass(SafeHttpClient::class)]
final class SafeHttpClientBatchResultTest extends TestCase
{
    /** @var resource|null */
    private static $process = null;
    private static int $port = 0;

    public static function setUpBeforeClass(): void
    {
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/fixtures/small-http-server.php'],
            [1 => ['pipe', 'w'], 2 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w']],
            $pipes
        );
        self::assertIsResource($process);
        self::$process = $process;
        self::$port    = (int) fgets($pipes[1]);
        self::assertGreaterThan(0, self::$port, 'the server did not start');
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$process !== null) {
            proc_terminate(self::$process);
            proc_close(self::$process);
            self::$process = null;
        }
    }

    private static function at(string $path): string
    {
        return 'http://127.0.0.1:' . self::$port . $path;
    }

    /** An address where nobody listens. */
    private static function refused(): string
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($socket);
        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);

        return "http://{$name}/";
    }

    /**
     * @param array<int, string> $urls
     * @return array<int, array{code: int, body: string}|WP_Error>
     */
    private static function read(array $urls, float $timeout = 5.0, int $maxBytes = 1000): array
    {
        /** @var array<int, array{code: int, body: string}|WP_Error> $out */
        $out = (new ReflectionMethod(SafeHttpClient::class, 'runWave'))
            ->invoke(null, $urls, null, $timeout, $maxBytes, []);

        return $out;
    }

    private static function assertFailed(string $code, string $message, mixed $entry): void
    {
        self::assertInstanceOf(WP_Error::class, $entry);
        self::assertSame($code, $entry->get_error_code());
        self::assertStringContainsString($message, (string) $entry->get_error_message());
    }

    public function testARefusedConnectionIsAnError(): void
    {
        self::assertFailed('http_request_failed', 'cURL error 7: ', self::read([self::refused()])[0]);
    }

    public function testNoAnswerInTimeIsAnError(): void
    {
        self::assertFailed('http_request_failed', 'cURL error 28: ', self::read([self::at('/silent')], 1.0)[0]);
    }

    public function testAnAnswerThatBreaksOffIsAnError(): void
    {
        self::assertFailed('http_request_failed', 'cURL error 18: ', self::read([self::at('/cut')])[0]);
    }

    public function testAnAnswerOverTheSizeLimitIsAnErrorAndNotHalfABody(): void
    {
        self::assertFailed('http_response_too_large', '1000 bytes', self::read([self::at('/big')])[0]);
    }

    public function testAnAnswerWithinTheSizeLimitIsReadInFull(): void
    {
        self::assertSame(
            ['code' => 200, 'body' => str_repeat('x', 200000)],
            self::read([self::at('/big')], 5.0, 200000)[0]
        );
    }

    /** Any code is an answer: the server was there. */
    public function testAnErrorCodeOfTheServerIsAnAnswer(): void
    {
        self::assertSame(['code' => 404, 'body' => '{}'], self::read([self::at('/none')])[0]);
    }

    /** The second address is done long before the first one gives up. */
    public function testAResultBelongsToItsAddressAndNotToTheOrderOfFinishing(): void
    {
        $out = self::read([self::at('/silent'), self::at('/good')], 1.0);

        self::assertFailed('http_request_failed', 'cURL error 28: ', $out[0]);
        self::assertSame(['code' => 200, 'body' => '{"ok":true}'], $out[1]);
    }

    public function testEveryResultStandsAtItsOwnPlace(): void
    {
        $out = self::read([
            3 => self::at('/big'),
            4 => self::at('/good'),
            7 => self::at('/cut'),
            8 => self::at('/none'),
            9 => self::refused(),
        ]);

        self::assertSame([3, 4, 7, 8, 9], array_keys($out));
        self::assertFailed('http_response_too_large', '1000 bytes', $out[3]);
        self::assertSame(['code' => 200, 'body' => '{"ok":true}'], $out[4]);
        self::assertFailed('http_request_failed', 'cURL error 18: ', $out[7]);
        self::assertSame(['code' => 404, 'body' => '{}'], $out[8]);
        self::assertFailed('http_request_failed', 'cURL error 7: ', $out[9]);
    }
}
