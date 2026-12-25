<?php

declare(strict_types=1);

namespace BCC\Core\PeepSo\Tests;

use BCC\Core\PeepSo\PeepSoNotificationWriter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * PeepSo keeps 200 bytes of a bell's text. One that ends inside a character
 * there is refused by the database layer and the member gets no bell, so the
 * writer ends it between two characters first.
 */
#[CoversClass(PeepSoNotificationWriter::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class PeepSoNotificationWriterTextTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/Stubs/notification-writer-stubs.php';
        $GLOBALS['__bcc_bells'] = [];
    }

    /** @return iterable<string, array{string, string}> text sent, text stored */
    public static function texts(): iterable
    {
        yield 'empty' => ['', ''];
        yield 'short' => ['Hälló 🚀.', 'Hälló 🚀.'];
        yield '199 bytes' => [str_repeat('é', 99) . 'a', str_repeat('é', 99) . 'a'];
        yield 'exactly 200, plain' => [str_repeat('a', 200), str_repeat('a', 200)];
        yield 'exactly 200, ending in four bytes' => [str_repeat('a', 196) . '🚀', str_repeat('a', 196) . '🚀'];
        yield '201, plain' => [str_repeat('a', 201), str_repeat('a', 200)];
        yield '201, two bytes across' => [str_repeat('a', 199) . 'é', str_repeat('a', 199)];
        yield '201, three bytes across' => [str_repeat('a', 198) . '验', str_repeat('a', 198)];
        yield '201, four bytes across' => [str_repeat('a', 197) . '🚀', str_repeat('a', 197)];
        yield '202, four bytes across' => [str_repeat('a', 198) . '🚀', str_repeat('a', 198)];
        yield '203, four bytes across' => [str_repeat('a', 199) . '🚀', str_repeat('a', 199)];
        yield 'long, in Thai' => [str_repeat('ก', 90), str_repeat('ก', 66)];
    }

    #[DataProvider('texts')]
    public function testTheTextIsKeptUpTo200BytesAndEndsBetweenTwoCharacters(string $sent, string $stored): void
    {
        $result = PeepSoNotificationWriter::addNotification(7, 11, $sent, 'bcc_test', 9000);

        self::assertSame(['ok' => true, 'notification_id' => 77], $result);
        self::assertSame([$stored], $GLOBALS['__bcc_bells']);
    }
}
