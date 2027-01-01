<?php

declare(strict_types=1);

namespace BCC\Core\Tests;

use BCC\Core\CLI\LogFilesCommand as Command;
use BCC\Core\Log\LogFileRetention as Retention;
use BCC\Core\Log\Logger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * Our own log files and their end date, with the real Logger and real files: nothing happens
 * before it is switched on, only put-aside files of ours are deleted, and no line gets older.
 */
#[CoversClass(Retention::class)]
#[CoversClass(Command::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class LogFileRetentionTest extends TestCase
{
    private const SECRET = '0123456789abcdef0123456789abcdef';
    private const ACTIVE = 'bcc-' . self::SECRET . '.log';

    private string $dir = '';
    private int $now = 0;

    protected function setUp(): void
    {
        require_once __DIR__ . '/Stubs/member-folders-process-stubs.php';
        if (!function_exists('update_option')) {
            eval('function update_option($k, $v, $a = null) { if (empty($GLOBALS["__bcc_options_fail"])) { $GLOBALS["__bcc_mf_options"][$k] = $v; } return true; }');
        }
        if (!function_exists('wp_json_encode')) {
            eval('function wp_json_encode($v, $f = 0) { return json_encode($v, $f); }');
        }
        $this->now = time();
        $this->dir = str_replace('\\', '/', sys_get_temp_dir()) . '/bcc-logs-' . bin2hex(random_bytes(6));
        mkdir($this->dir);
        define('BCC_LOG_DIR', $this->dir);
        define('WP_CONTENT_DIR', $this->dir . '/none');
        $GLOBALS['__bcc_mf_options'] = ['bcc_log_file_secret' => self::SECRET];
        $GLOBALS['__bcc_mf_cli']     = ['log' => [], 'error' => [], 'success' => []];
    }

    protected function tearDown(): void
    {
        foreach (@scandir($this->dir) ?: [] as $name) {
            $path = $this->dir . '/' . $name;
            is_dir($path) && !is_link($path) ? (in_array($name, ['.', '..'], true) || rmdir($path)) : unlink($path);
        }
        @rmdir($this->dir);
    }

    public function testNothingHappensBeforeItIsSwitchedOn(): void
    {
        $this->putAside(400);
        $this->active('-40 days');
        $before = $this->files();

        foreach ([null, '', '0', 'yes', 1, true] as $value) {
            $GLOBALS['__bcc_mf_options'][Retention::SWITCH_OPTION] = $value;
            Retention::run($this->now);
            self::assertSame($before, $this->files());
        }
    }

    public function testAFileGoesADayBeforeItsNewestLineIsThirtyDaysOld(): void
    {
        $this->on();
        $gone = [$this->putAside(29), $this->putAside(30), $this->putAside(264)];
        $kept = [$this->putAside(29, -1), $this->putAside(1)];

        Retention::run($this->now);

        foreach ($gone as $name) {
            self::assertFileDoesNotExist($this->dir . '/' . $name);
        }
        foreach ($kept as $name) {
            self::assertFileExists($this->dir . '/' . $name);
        }
        self::assertStringContainsString('log files past their end date deleted {', $this->activeText());
        self::assertStringContainsString('"files":3', $this->activeText());
    }

    public function testOnlyOurOwnPutAsideFilesAreDeleted(): void
    {
        $this->on();
        $stamp = gmdate('Ymd_His', $this->now - 90 * 86400);
        $stay  = [
            self::ACTIVE . '.' . $stamp . '.old.gz',
            self::ACTIVE . '.' . $stamp,
            'x' . self::ACTIVE . '.' . $stamp . '.old',
            'bcc-short.log.' . $stamp . '.old',
            self::ACTIVE . '.20261332_250000.old', // no such date
            self::ACTIVE . '.' . $stamp . '.old~',
            'debug.log',
        ];
        $written = [];
        foreach ($stay as $name) {
            file_put_contents($this->dir . '/' . $name, 'x');
            $written[] = is_file($this->dir . '/' . $name);
        }
        mkdir($this->dir . '/' . self::ACTIVE . '.' . $stamp . '.old');

        Retention::run($this->now);

        foreach ($stay as $i => $name) {
            self::assertTrue($written[$i]);
            self::assertFileExists($this->dir . '/' . $name);
        }
        self::assertDirectoryExists($this->dir . '/' . self::ACTIVE . '.' . $stamp . '.old');
        $found = Retention::look($this->now);
        self::assertNotNull($found);
        self::assertSame([0, []], [$found['put_aside'], $found['old']]);
    }

    public function testALinkIsNeverDeleted(): void
    {
        $target = $this->dir . '/target';
        file_put_contents($target, 'x');
        $link = $this->dir . '/' . self::ACTIVE . '.' . gmdate('Ymd_His', $this->now - 90 * 86400) . '.old';
        if (!@symlink($target, $link)) {
            self::markTestSkipped('links are not allowed here');
        }
        $this->on();

        Retention::run($this->now);

        self::assertTrue(is_link($link));
        self::assertSame(2, Retention::look($this->now)['other'] ?? null, 'the link and its target');
    }

    public function testTheFileInUseIsPutAsideOnceItsFirstLineIsAlmostADayOld(): void
    {
        $this->on();
        $this->active('-22 hours');
        Retention::run($this->now);
        self::assertSame(0, Retention::look($this->now)['put_aside'] ?? null, 'too young');

        $this->active('-23 hours');
        Retention::run($this->now);
        $found = Retention::look($this->now);
        self::assertSame(1, $found['put_aside'] ?? null);
        self::assertSame([], $found['old'] ?? null, 'put aside now, so it goes in 29 days');
        self::assertFileDoesNotExist($this->dir . '/' . self::ACTIVE);

        Logger::info('the next line');
        self::assertStringContainsString('the next line', $this->activeText(), 'a new file is started');
        self::assertCount(1, (array) file($this->dir . '/' . self::ACTIVE));
    }

    public function testAFirstLineWithoutATimeCountsAsOldAndAnEmptyFileStays(): void
    {
        $this->on();
        file_put_contents($this->dir . '/' . self::ACTIVE, '');
        Retention::run($this->now);
        self::assertFileExists($this->dir . '/' . self::ACTIVE);

        file_put_contents($this->dir . '/' . self::ACTIVE, "half a line\n");
        Retention::run($this->now);
        self::assertSame(1, Retention::look($this->now)['put_aside'] ?? null);
    }

    public function testASecondPutAsideInTheSameSecondOverwritesNothing(): void
    {
        for ($i = 0; $i < 3; $i++) {
            file_put_contents($this->dir . '/' . self::ACTIVE, "line {$i}\n", FILE_APPEND);
            Logger::putAside();
        }

        $all = '';
        foreach ($this->files() as $name) {
            $all .= str_contains($name, '.log') && !str_ends_with($name, '.lock') ? file_get_contents($this->dir . '/' . $name) : '';
        }
        foreach ([0, 1, 2] as $i) {
            self::assertStringContainsString("line {$i}", $all);
        }
    }

    public function testALargeFileIsStillPutAsideByTheNextLine(): void
    {
        file_put_contents($this->dir . '/' . self::ACTIVE, str_repeat('x', 5 * 1024 * 1024 + 1));
        Logger::info('after it');

        self::assertSame(1, Retention::look($this->now)['put_aside'] ?? null);
        self::assertStringStartsWith('[', $this->activeText());
    }

    public function testTheCommandCountsAndChangesNothing(): void
    {
        $name = $this->putAside(264);
        $this->putAside(3);
        file_put_contents($this->dir . '/other.txt', 'x');
        $before = $this->files();

        self::assertSame(0, $this->command([]));

        $said = implode("\n", $GLOBALS['__bcc_mf_cli']['log']);
        self::assertStringContainsString('Clean-up: off', $said);
        self::assertStringContainsString('Log files put aside: 2, ', $said);
        self::assertStringContainsString('The oldest was put aside on: ' . gmdate('Y-m-d', $this->now - 264 * 86400), $said);
        self::assertStringContainsString('Past the end date of 30 days: 1', $said);
        self::assertStringContainsString('never deleted: 1', $said);
        self::assertStringNotContainsString(self::SECRET, $said, 'the name of the log file is not printed');
        self::assertStringContainsString('--confirm=' . Command::token('private-test', [$name]), $said);
        self::assertFalse(Retention::isOn());
        self::assertSame($before, $this->files());
    }

    public function testSwitchingOnNeedsTheCodeOfThisCount(): void
    {
        $name  = $this->putAside(264);
        $wrong = [null, 'wrong', Command::token('production', [$name]), Command::token('private-test', [])];
        foreach ($wrong as $token) {
            self::assertSame(2, $this->command(['apply' => true] + ($token === null ? [] : ['confirm' => $token])));
            self::assertFalse(Retention::isOn());
        }
        self::assertSame(2, $this->command(['apply' => true, 'limit' => '1', 'confirm' => Command::token('private-test', [$name])]));

        $GLOBALS['__bcc_options_fail'] = true;
        self::assertSame(3, $this->command(['apply' => true, 'confirm' => Command::token('private-test', [$name])]), 'a switch that was not stored is no success');
        $GLOBALS['__bcc_options_fail'] = false;

        self::assertSame(0, $this->command(['apply' => true, 'confirm' => Command::token('private-test', [$name])]));
        self::assertTrue(Retention::isOn());
        self::assertFileExists($this->dir . '/' . $name, 'the command itself deletes nothing');

        Retention::run($this->now);
        self::assertFileDoesNotExist($this->dir . '/' . $name);
    }

    public function testAFolderThatCannotBeReadIsNeverNothingToDelete(): void
    {
        $this->active('-1 hour');
        Logger::activeFile();
        foreach (array_diff((array) scandir($this->dir), ['.', '..']) as $name) {
            unlink($this->dir . '/' . $name);
        }
        self::assertTrue(rmdir($this->dir));

        self::assertNull(Retention::look($this->now));
        self::assertSame(3, $this->command([]));
        self::assertSame([], $GLOBALS['__bcc_mf_cli']['success']);
    }

    /** Wiring: the job calls it, WP-CLI knows the command, and nothing switches it on. */
    public function testItIsWired(): void
    {
        $source = (string) file_get_contents(__DIR__ . '/../bcc-core.php');
        self::assertMatchesRegularExpression('/add_action\(\'bcc_core_rl_cleanup\', static function \(\): void \{\s+\\\\BCC\\\\Core\\\\Log\\\\LogFileRetention::run\(\);\s+\}, 20, 0\);/', $source);
        self::assertStringContainsString("\\WP_CLI::add_command('bcc-core log-files', \\BCC\\Core\\CLI\\LogFilesCommand::class);", $source);
        self::assertStringNotContainsString('SWITCH_OPTION', $source);
        self::assertStringNotContainsString(Retention::SWITCH_OPTION, $source);
    }

    // ---------------------------------------------------------------

    private function on(): void
    {
        $GLOBALS['__bcc_mf_options'][Retention::SWITCH_OPTION] = '1';
    }

    private function putAside(int $daysAgo, int $secondsMore = 0): string
    {
        $name = self::ACTIVE . '.' . gmdate('Ymd_His', $this->now - $daysAgo * 86400 - $secondsMore) . '.old';
        file_put_contents($this->dir . '/' . $name, "x\n");

        return $name;
    }

    private function active(string $firstLine): void
    {
        file_put_contents($this->dir . '/' . self::ACTIVE, '[' . gmdate('Y-m-d H:i:s', (int) strtotime($firstLine, $this->now)) . " UTC] [INFO] first\n[" . gmdate('Y-m-d H:i:s', $this->now) . " UTC] [INFO] last\n");
    }

    private function activeText(): string
    {
        return (string) file_get_contents($this->dir . '/' . self::ACTIVE);
    }

    /** @return list<string> */
    private function files(): array
    {
        return array_values(array_diff((array) scandir($this->dir), ['.', '..', '.htaccess', 'index.php', 'web.config']));
    }

    /** @param array<string, mixed> $flags the exit code */
    private function command(array $flags): int
    {
        if (!defined('BCC_ENV')) {
            define('BCC_ENV', 'private-test');
        }
        $GLOBALS['__bcc_mf_cli'] = ['log' => [], 'error' => [], 'success' => []];
        try {
            (new Command())([], $flags);
        } catch (\BccMfCliHalt $halt) {
            return $halt->exitCode;
        }

        return 0;
    }
}
