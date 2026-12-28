<?php

declare(strict_types=1);

namespace BCC\Core\PeepSo\Tests;

use BCC\Core\PeepSo\PeepSoCommentWriter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * A comment is saved whole, however many bytes its characters take.
 *
 * PeepSo escapes a comment and then cuts it at `site_status_limit` BYTES
 * (activity.php:396-397, 9.0.5.5). The stand-in below does the same two
 * steps and reads the limit through the same filter as PeepSo's get_option.
 */
#[CoversClass(PeepSoCommentWriter::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class PeepSoCommentWholeTextTest extends TestCase
{
    private const LIMIT_FILTER = 'peepso_filter_get_option_site_status_limit';

    /** What the site has set; an example, smaller than the texts below. */
    private const SITE_LIMIT = 1000;

    private const CHARACTERS = 2000;

    private string $saved = '';

    /** @var list<int> the limit PeepSo saw, per write */
    private array $limits = [];

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/Stubs/add-post-guard-stubs.php';

        $GLOBALS['wp_filter'] = [];
        $GLOBALS['__bcc_apg'] = [
            'meta' => [], 'ran' => [], 'deleted' => [], 'add_comment' => [],
            'raw' => [], 'logged' => [], 'actions' => [],
        ];
        $GLOBALS['__bcc_apg']['comment_write'] = function (string $content): void {
            $this->limits[] = $limit = self::limit(self::SITE_LIMIT);
            $this->saved    = substr(htmlspecialchars($content), 0, $limit);
        };
        $_GET = $_POST = $_REQUEST = [];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__bcc_apg'], $GLOBALS['wp_filter']);
        parent::tearDown();
    }

    /** PeepSo::get_option('site_status_limit'): the setting, then its filter. */
    private static function limit(int $setting): int
    {
        $value = $setting;
        foreach ($GLOBALS['wp_filter'][self::LIMIT_FILTER]->callbacks ?? [] as $callbacks) {
            foreach ($callbacks as $entry) {
                $value = $entry['function']($value);
            }
        }

        return (int) $value;
    }

    /** @return array<string, array{string}> */
    public static function texts(): array
    {
        return [
            'plain letters'        => ['a'],
            'Cyrillic'             => ["\u{0436}"],
            'emoji'                => ["\u{1F680}"],
            'double quotes'        => ['"'],
            'single quotes'        => ["'"],
            'ampersands'           => ['&'],
        ];
    }

    #[DataProvider('texts')]
    public function testTheWholeTextIsSaved(string $character): void
    {
        $text = str_repeat($character, self::CHARACTERS - 3) . 'end';

        self::assertSame(5151, PeepSoCommentWriter::addComment(4242, 51, $text, 1));
        self::assertSame($text, htmlspecialchars_decode($this->saved, ENT_QUOTES));
    }

    /** The precondition: without the writer, the stand-in does cut. */
    public function testTheStandInCutsAtTheSitesLimit(): void
    {
        \PeepSoActivity::get_instance()->add_comment(4242, 51, str_repeat("\u{0436}", self::CHARACTERS), []);

        self::assertSame(self::SITE_LIMIT, strlen($this->saved));
    }

    public function testAHigherSiteSettingIsNeverLowered(): void
    {
        $seen = 0;
        $GLOBALS['__bcc_apg']['comment_write'] = static function () use (&$seen): void {
            $seen = self::limit(50000);
        };

        PeepSoCommentWriter::addComment(4242, 51, 'short', 1);

        self::assertSame(50000, $seen);
    }

    public function testTheSitesOwnLimitIsBackAfterTheWrite(): void
    {
        PeepSoCommentWriter::addComment(4242, 51, str_repeat('"', self::CHARACTERS), 1);

        self::assertGreaterThan(self::SITE_LIMIT, $this->limits[0]);
        self::assertSame(self::SITE_LIMIT, self::limit(self::SITE_LIMIT));
    }

    public function testTheSitesOwnLimitIsBackAfterARefusedWrite(): void
    {
        $GLOBALS['__bcc_apg']['comment_write'] = static fn (): bool => false;

        self::assertSame(0, PeepSoCommentWriter::addComment(4242, 51, str_repeat('"', self::CHARACTERS), 1));
        self::assertSame(self::SITE_LIMIT, self::limit(self::SITE_LIMIT));
    }

    public function testTheSitesOwnLimitIsBackWhenTheWriteThrows(): void
    {
        $GLOBALS['__bcc_apg']['comment_write'] = static function (): never {
            throw new \RuntimeException('write failed');
        };

        try {
            PeepSoCommentWriter::addComment(4242, 51, str_repeat('"', self::CHARACTERS), 1);
            self::fail('the error must reach the caller');
        } catch (\RuntimeException $e) {
            self::assertSame('write failed', $e->getMessage());
        }

        self::assertSame(self::SITE_LIMIT, self::limit(self::SITE_LIMIT));
    }
}
