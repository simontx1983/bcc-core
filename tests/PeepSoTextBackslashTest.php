<?php

declare(strict_types=1);

namespace BCC\Core\PeepSo\Tests;

use BCC\Core\PeepSo\PeepSoAddPostGuard;
use BCC\Core\PeepSo\PeepSoCommentWriter;
use BCC\Core\PeepSo\PeepSoGifWriter;
use BCC\Core\PeepSo\PeepSoMessageWriter;
use BCC\Core\PeepSo\PeepSoPhotoWriter;
use BCC\Core\PeepSo\PeepSoStatusWriter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * What a member writes keeps its backslashes, in every text PeepSo saves for us.
 *
 * PeepSo escapes the text and gives it to wp_insert_post() and to
 * wp_update_post(); each starts again from the text PeepSo was given and
 * takes one level of backslashes away. The stand-ins record what PeepSo got;
 * {@see self::stored()} does those two steps.
 */
#[CoversClass(PeepSoAddPostGuard::class)]
#[CoversClass(PeepSoCommentWriter::class)]
#[CoversClass(PeepSoGifWriter::class)]
#[CoversClass(PeepSoMessageWriter::class)]
#[CoversClass(PeepSoPhotoWriter::class)]
#[CoversClass(PeepSoStatusWriter::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class PeepSoTextBackslashTest extends TestCase
{
    private const AUTHOR = 51;

    /** One of each kind that is easy to lose: single, double, before a quote, before a digit, at the end. */
    private const TEXT = 'C:\\path \\\\server\\share say \\"hi\\" it\\\'s \\0 \\n end\\';

    private string $tmpDir = '';

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/Stubs/add-post-guard-stubs.php';
        require_once __DIR__ . '/Stubs/photo-writer-stubs.php';

        $this->tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bcc-backslash-' . bin2hex(random_bytes(6));
        mkdir($this->tmpDir);

        $GLOBALS['wp_filter'] = [];
        $GLOBALS['__bcc_apg'] = [
            'meta' => [], 'ran' => [], 'deleted' => [], 'add_post' => [], 'add_comment' => [],
            'messages' => [], 'message_texts' => [], 'raw' => [], 'logged' => [], 'actions' => [],
            'tmp_dir' => $this->tmpDir,
        ];
        $_GET = $_POST = $_REQUEST = [];
    }

    protected function tearDown(): void
    {
        foreach (glob($this->tmpDir . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->tmpDir);
        unset($GLOBALS['__bcc_apg'], $GLOBALS['wp_filter']);
        parent::tearDown();
    }

    private static function stored(string $given): string
    {
        return htmlspecialchars_decode(stripslashes(htmlspecialchars($given)), ENT_QUOTES);
    }

    /** @return array<string, array{string}> */
    public static function kinds(): array
    {
        return [
            'post'                          => ['post'],
            'photo caption'                 => ['photo'],
            'GIF caption'                   => ['gif'],
            'comment'                       => ['comment'],
            'first message'                 => ['new message'],
            'message in a conversation'     => ['message'],
        ];
    }

    #[DataProvider('kinds')]
    public function testTheTextIsStoredAsItWasWritten(string $kind): void
    {
        self::assertSame(self::TEXT, self::stored($this->write($kind, self::TEXT)));
    }

    /** Nothing else in the text is touched on the way to PeepSo. A message codes three signs: PeepSoMessageTextTest. */
    #[DataProvider('kinds')]
    public function testATextWithoutBackslashesReachesPeepSoUnchanged(string $kind): void
    {
        $text = in_array($kind, ['new message', 'message'], true)
            ? "It's \"fine\" and plain \u{1F680}"
            : "It's \"fine\" & <b>plain</b> \u{1F680}";

        self::assertSame($text, $this->write($kind, $text));
    }

    /** The precondition: handed over as it is, a text does lose them. */
    public function testWithoutTheStepTheTextLosesThem(): void
    {
        self::assertSame('C:path', self::stored('C:\\path'));
    }

    /** Writes $text as $kind and returns what PeepSo was given. */
    private function write(string $kind, string $text): string
    {
        switch ($kind) {
            case 'post':
                self::assertTrue(PeepSoStatusWriter::createSelfStatus(self::AUTHOR, $text)['ok']);
                break;
            case 'photo':
                $upload = $this->tmpDir . DIRECTORY_SEPARATOR . 'upload';
                file_put_contents($upload, 'picture');
                $result = PeepSoPhotoWriter::createSelfPhotoPost(
                    self::AUTHOR,
                    ['error' => UPLOAD_ERR_OK, 'tmp_name' => $upload, 'size' => 7, 'name' => 'a.jpg'],
                    $text
                );
                self::assertTrue($result['ok']);
                break;
            case 'gif':
                self::assertTrue(PeepSoGifWriter::createSelfGifPost(self::AUTHOR, 'https://media.giphy.com/a.gif', $text)['ok']);
                break;
            case 'comment':
                self::assertSame(5151, PeepSoCommentWriter::addComment(4242, self::AUTHOR, $text, 1));

                return $GLOBALS['__bcc_apg']['add_comment'][0]['content'];
            case 'new message':
                self::assertNotNull(PeepSoMessageWriter::sendNewMessage(self::AUTHOR, 52, $text));

                return $GLOBALS['__bcc_apg']['message_texts'][0];
            default:
                self::assertSame(6262, PeepSoMessageWriter::sendInConversation(self::AUTHOR, 6161, $text));

                return $GLOBALS['__bcc_apg']['message_texts'][0];
        }

        return $GLOBALS['__bcc_apg']['add_post'][0]['content'];
    }
}
