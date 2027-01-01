<?php

declare(strict_types=1);

namespace BCC\Core\PeepSo\Tests;

use BCC\Core\Feed\ActivityFeedService;
use BCC\Core\PeepSo\PeepSoMessageWriter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * A private message is saved with every word that was typed.
 *
 * The stand-ins record what PeepSo got; {@see self::saved()} does what PeepSo
 * and WordPress do with it for an ordinary member: decode once, take a level of
 * backslashes away, drop what looks like a tag. Reading back is bcc-core's own
 * method.
 */
#[CoversClass(PeepSoMessageWriter::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class PeepSoMessageTextTest extends TestCase
{
    private const AUTHOR = 51;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/Stubs/add-post-guard-stubs.php';

        $GLOBALS['wp_filter'] = [];
        $GLOBALS['__bcc_apg'] = [
            'meta' => [], 'ran' => [], 'deleted' => [], 'add_post' => [], 'add_comment' => [],
            'messages' => [], 'message_texts' => [], 'raw' => [], 'logged' => [], 'actions' => [],
        ];
        $_GET = $_POST = $_REQUEST = [];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__bcc_apg'], $GLOBALS['wp_filter']);
        parent::tearDown();
    }

    private static function saved(string $given): string
    {
        return strip_tags(stripslashes(html_entity_decode($given, ENT_COMPAT, 'UTF-8')));
    }

    /** What PeepSo is given for $typed by both ways to send, which must agree. */
    private static function given(string $typed): string
    {
        self::assertNotNull(PeepSoMessageWriter::sendNewMessage(self::AUTHOR, 52, $typed));
        self::assertSame(6262, PeepSoMessageWriter::sendInConversation(self::AUTHOR, 6161, $typed));
        [$first, $second] = $GLOBALS['__bcc_apg']['message_texts'];
        self::assertSame($first, $second, 'a first message and a later one are saved alike');

        return $first;
    }

    /** @return array<string, array{string}> */
    public static function texts(): array
    {
        return [
            'a word in brackets'      => ['type <validator> here'],
            'only a word in brackets' => ['<validator>'],
            'code'                    => ['if (a<b && c>d) {}'],
            'a tag'                   => ['use <b>bold</b> or <B>BOLD</B>'],
            'a script tag'            => ['<script>alert(1)</script>'],
            'signs that are no tag'   => ['5 < 6 and 7 > 3 <3 <- ->'],
            'an ampersand'            => ['Tom & Jerry'],
            'entities as text'        => ['write &lt;b&gt; or &amp;lt; or &#60;'],
            'a web address'           => ['see https://x.io/p?a=1&b=2&lt=3'],
            'quotes, lines, an emoji' => ["it's \"so\"\n<two>\n\u{1F680}"],
            'backslashes'             => ['C:\\path\\<name>\\ \\& \\\\'],
        ];
    }

    #[DataProvider('texts')]
    public function testAMessageReadsAsItWasTyped(string $typed): void
    {
        self::assertSame($typed, ActivityFeedService::plainTextFromStoredContent(self::saved(self::given($typed))));
    }

    /** Nothing typed can end up as a tag in the database. */
    #[DataProvider('texts')]
    public function testNothingTypedIsSavedAsATag(string $typed): void
    {
        $decoded = html_entity_decode(self::given($typed), ENT_COMPAT, 'UTF-8');

        self::assertStringNotContainsString('<', $decoded);
        self::assertStringNotContainsString('>', $decoded);
    }

    public function testAPlainMessageIsHandedOverAsItIs(): void
    {
        self::assertSame("It's fine \u{1F680}", self::given("It's fine \u{1F680}"));
    }
}
