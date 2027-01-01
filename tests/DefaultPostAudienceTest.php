<?php

declare(strict_types=1);

namespace BCC\Core\PeepSo\Tests;

use BCC\Core\PeepSo\DefaultPostAudience;
use BCC\Core\PeepSo\PeepSoAddPostGuard;
use BCC\Core\PeepSo\PeepSoGifWriter;
use BCC\Core\PeepSo\PeepSoPhotoWriter;
use BCC\Core\PeepSo\PeepSoStatusWriter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * A member's default post audience (F-291) holds for every kind of post they
 * write on their own profile, and posting never changes the setting.
 *
 * The real writers, guard and reader run. PeepSo's `add_post()` is modelled in
 * add-post-guard-stubs.php: it uses the level it is handed, else the profile's,
 * and stores it as "last used" after a member's own post, through a
 * `update_user_meta()` that asks its filter first, as WordPress does.
 */
#[CoversClass(DefaultPostAudience::class)]
#[CoversClass(PeepSoAddPostGuard::class)]
#[CoversClass(PeepSoStatusWriter::class)]
#[CoversClass(PeepSoPhotoWriter::class)]
#[CoversClass(PeepSoGifWriter::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class DefaultPostAudienceTest extends TestCase
{
    private const AUTHOR  = 51;
    private const OTHER   = 52;
    private const ROOM    = 1138;
    private const ROOT    = 9091;
    private const PROFILE = 20;
    private const GIF_URL = 'https://media0.giphy.com/media/abc/giphy.gif';

    private string $tmpDir;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/Stubs/add-post-guard-stubs.php';
        require_once __DIR__ . '/Stubs/photo-writer-stubs.php';

        $this->tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bcc-dpa-' . bin2hex(random_bytes(6));
        mkdir($this->tmpDir);

        $GLOBALS['__bcc_apg'] = [
            'meta' => [], 'ran' => [], 'anon' => [], 'deleted' => [], 'add_post' => [],
            'levels' => [], 'logged' => [], 'actions' => [],
            'profile'   => [self::AUTHOR => self::PROFILE],
            'user_meta' => [],
            'tmp_dir'   => $this->tmpDir,
        ];
        $GLOBALS['wp_filter'] = [];
        $_GET = $_POST = $_REQUEST = [];
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->tmpDir . DIRECTORY_SEPARATOR . '*') ?: []);
        rmdir($this->tmpDir);
        unset($GLOBALS['__bcc_apg'], $GLOBALS['wp_filter']);
        parent::tearDown();
    }

    // ── on the member's own profile ─────────────────────────────────────

    /** @return iterable<string, array{string}> */
    public static function kinds(): iterable
    {
        foreach (['text', 'repost', 'photo', 'gif'] as $kind) {
            yield $kind => [$kind];
        }
    }

    #[DataProvider('kinds')]
    public function testEachChoiceIsTheLevelOfThePostAndStaysTheSetting(string $kind): void
    {
        foreach ([10, 20, 30, 40] as $level) {
            $this->choose((string) $level);

            self::assertTrue($this->write($kind)['ok']);

            self::assertSame($level, $this->lastLevel(), 'the post');
            self::assertSame((string) $level, $this->setting(), 'the setting');
        }
    }

    #[DataProvider('kinds')]
    public function testAMemberWhoNeverChosePostsAtTheirProfileLevelAndStillHasNotChosen(string $kind): void
    {
        self::assertTrue($this->write($kind)['ok']);

        self::assertArrayNotHasKey('act_access', $this->lastExtra(), "PeepSo's own fallback decides");
        self::assertSame(self::PROFILE, $this->lastLevel());
        self::assertNull($this->setting());
    }

    /** "Could not read" is not "never chose": nothing is written, and no file is left behind. */
    #[DataProvider('kinds')]
    public function testNothingIsPostedWhenTheSettingCannotBeRead(string $kind): void
    {
        $this->choose('40');
        $GLOBALS['__bcc_apg']['user_meta_fails'] = true;

        self::assertSame(['ok' => false, 'reason' => 'persist_failed'], $this->write($kind));

        self::assertSame([], $GLOBALS['__bcc_apg']['add_post']);
        self::assertSame([], $this->filesInTheTempFolder());
    }

    /**
     * A stored value that is no level never makes a post more public: one
     * between two levels counts as the stricter, any other text as "only me".
     * '0' and an empty value are what an account without a choice can hold.
     *
     * @return iterable<string, array{string, int}>
     */
    public static function storedOddities(): iterable
    {
        yield 'between public and members' => ['15', 20];
        yield 'between friends and only me' => ['31', 40];
        yield 'above the ladder' => ['99', 40];
        yield 'a fraction' => ['10.5', 40];
        yield 'negative' => ['-10', 40];
        yield 'a word' => ['public', 40];
        yield 'zero' => ['0', self::PROFILE];
        yield 'empty' => ['', self::PROFILE];
    }

    #[DataProvider('storedOddities')]
    public function testAStoredValueThatIsNoLevelIsNeverMorePublic(string $stored, int $expected): void
    {
        $this->choose($stored);

        $this->write('photo');

        self::assertSame($expected, $this->lastLevel());
        self::assertSame($stored, $this->setting());
    }

    public function testTheSettingIsTheAuthorsOwn(): void
    {
        $this->choose('20');
        $this->choose('40', self::OTHER);

        $this->write('gif');

        self::assertSame(20, $this->lastLevel());
    }

    // ── in a community ──────────────────────────────────────────────────

    /** The room is the audience there: the setting is not applied, not read, and not changed. */
    #[DataProvider('kinds')]
    public function testACommunityPostLeavesTheChoiceAlone(string $kind): void
    {
        $this->choose('40');
        $GLOBALS['__bcc_apg']['user_meta_fails'] = true;

        self::assertTrue($this->write($kind, self::ROOM)['ok']);

        self::assertArrayNotHasKey('act_access', $this->lastExtra());
        self::assertSame('40', $this->setting());
    }

    // ── the lock on the setting ─────────────────────────────────────────

    /** Control: without the guard, a post does change the setting. */
    public function testPeepSoAloneStoresTheLevelOfTheLastPost(): void
    {
        $this->choose('40');

        \PeepSoActivity::get_instance()->add_post(self::AUTHOR, self::AUTHOR, 'hello');

        self::assertSame((string) self::PROFILE, $this->setting());
    }

    public function testOnlyThisMembersSettingIsLockedAndOnlyDuringTheWrite(): void
    {
        $this->choose('40');

        PeepSoAddPostGuard::around([], [], static function (): bool {
            update_user_meta(self::AUTHOR, DefaultPostAudience::META_KEY, 10);
            update_user_meta(self::AUTHOR, 'another_key', 'written');
            update_user_meta(self::OTHER, DefaultPostAudience::META_KEY, 10);

            return true;
        }, self::AUTHOR);

        self::assertSame('40', $this->setting());
        self::assertSame('written', $GLOBALS['__bcc_apg']['user_meta'][self::AUTHOR]['another_key'] ?? null);
        self::assertSame('10', $this->setting(self::OTHER));

        update_user_meta(self::AUTHOR, DefaultPostAudience::META_KEY, 30);
        self::assertSame('30', $this->setting(), 'the settings page can write it again');
    }

    /** Another plugin's answer for the same key does not open the lock. */
    public function testTheLockHasTheLastWord(): void
    {
        $this->choose('40');
        \__bcc_apg_add('update_user_metadata', static fn (): mixed => null, 999, 1);

        $this->write('text', self::ROOM);

        self::assertSame('40', $this->setting());
    }

    /** And the lock does not touch another plugin's answer for anything but this member's setting. */
    public function testAnotherFiltersAnswerIsPassedOn(): void
    {
        \__bcc_apg_add('update_user_metadata', static fn (): bool => false, 10, 1);

        $answers = PeepSoAddPostGuard::around([], [], static fn (): array => [
            'another key'    => update_user_meta(self::AUTHOR, 'another_key', 'written'),
            'another member' => update_user_meta(self::OTHER, DefaultPostAudience::META_KEY, 10),
        ], self::AUTHOR);

        self::assertSame(['another key' => false, 'another member' => false], $answers);
        self::assertSame([], $GLOBALS['__bcc_apg']['user_meta'], 'the other filter refused both writes');
    }

    public function testNoFilterIsLeftBehindAlsoWhenTheWriteThrows(): void
    {
        $this->write('text');
        self::assertSame([], $this->locks());

        try {
            PeepSoAddPostGuard::around([], [], static function (): bool {
                throw new \RuntimeException('stopped halfway');
            }, self::AUTHOR);
            self::fail('the exception reaches the caller');
        } catch (\RuntimeException $e) {
            self::assertSame('stopped halfway', $e->getMessage());
        }

        self::assertSame([], $this->locks());
        update_user_meta(self::AUTHOR, DefaultPostAudience::META_KEY, 30);
        self::assertSame('30', $this->setting());
    }

    // ── helpers ─────────────────────────────────────────────────────────

    /** @return array<string, mixed> */
    private function write(string $kind, int $roomId = 0): array
    {
        if ($kind === 'photo') {
            $upload = $this->tmpDir . DIRECTORY_SEPARATOR . 'upload';
            file_put_contents($upload, 'picture');
            $result = PeepSoPhotoWriter::createSelfPhotoPost(
                self::AUTHOR,
                ['error' => UPLOAD_ERR_OK, 'tmp_name' => $upload, 'size' => 7, 'name' => 'a.jpg'],
                'a photo',
                $roomId
            );
            if (is_file($upload)) {
                unlink($upload); // PHP's own upload file, which PHP removes
            }

            return $result;
        }

        return match ($kind) {
            'text'   => PeepSoStatusWriter::createSelfStatus(self::AUTHOR, 'hello', $roomId),
            'repost' => PeepSoStatusWriter::createSelfStatus(self::AUTHOR, '', $roomId, 'members_only', self::ROOT),
            'gif'    => PeepSoGifWriter::createSelfGifPost(self::AUTHOR, self::GIF_URL, 'a gif', $roomId),
        };
    }

    /** The settings page's write; the reader's memo is dropped as its WordPress hook does. */
    private function choose(string $value, int $userId = self::AUTHOR): void
    {
        $GLOBALS['__bcc_apg']['user_meta'][$userId][DefaultPostAudience::META_KEY] = $value;
        \BCC\Core\Repositories\UserMetaRepository::forget($userId);
    }

    private function setting(int $userId = self::AUTHOR): ?string
    {
        return $GLOBALS['__bcc_apg']['user_meta'][$userId][DefaultPostAudience::META_KEY] ?? null;
    }

    private function lastLevel(): ?int
    {
        $levels = $GLOBALS['__bcc_apg']['levels'];

        return $levels === [] ? null : $levels[array_key_last($levels)];
    }

    /** @return array<string, mixed> */
    private function lastExtra(): array
    {
        $calls = $GLOBALS['__bcc_apg']['add_post'];
        self::assertNotSame([], $calls, 'a post was written');

        return $calls[array_key_last($calls)]['extra'];
    }

    /** @return array<int, mixed> */
    private function locks(): array
    {
        return ($GLOBALS['wp_filter']['update_user_metadata'] ?? null)?->callbacks ?? [];
    }

    /** @return list<string> */
    private function filesInTheTempFolder(): array
    {
        return array_map('basename', glob($this->tmpDir . DIRECTORY_SEPARATOR . '*') ?: []);
    }
}
