<?php

declare(strict_types=1);

namespace BCC\Core\Tests;

use BCC\Core\Log\Logger;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * F-606 — the log directory's access-deny files are written, CHECKED, and the
 * fail-safe is scoped by where the directory lives.
 *
 * The protective `.htaccess` / `index.php` were written with an unchecked
 * `@file_put_contents`, so a read-only directory or a full disk left the log
 * directory unprotected and reported nothing. The only report would have been
 * a log line written INTO the directory being warned about.
 *
 * ⚠ THE FAIL-SAFE IS NOT "NEVER LOG". The randomized log filename exists
 * precisely because Nginx IGNORES `.htaccess`, so on an Nginx host that write
 * is already decorative; refusing to log there would disable logging for a
 * whole class of servers and buy nothing. So:
 *
 *   - INSIDE the web root the deny rules ARE the protection (on Apache), and
 *     without them the log file is reachable over HTTP ⇒ refuse to write logs
 *     there, degrading to `error_log()`;
 *   - OUTSIDE it the directory is not served at all ⇒ report and keep logging.
 *
 * ⭐ The third test is the anti-vacuity control: with a writable directory
 * both files appear, logging proceeds and NOTHING is reported. Without it, an
 * implementation that reported on every request and never logged would satisfy
 * the two assertions above.
 *
 * Separate processes because each case defines `BCC_LOG_DIR` — a constant, so
 * it cannot be varied within one process — and because `Logger`'s init state is
 * a process-lifetime static.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class LoggerLogDirProtectionTest extends TestCase
{
    /** @var list<string> */
    private array $captured = [];

    private string $errorLogFile = '';

    protected function setUp(): void
    {
        parent::setUp();

        // ensureInit() touches these three. wp_mkdir_p is deliberately
        // controllable per test: a no-op leaves the directory absent, which is
        // how a protection write is made to fail portably — no permission
        // juggling, and it behaves the same on Windows and Linux.
        if (!function_exists('wp_mkdir_p')) {
            eval('function wp_mkdir_p($dir) {
                if (!empty($GLOBALS["__f606_mkdir"])) { return @mkdir($dir, 0777, true) || is_dir($dir); }
                return false;
            }');
        }
        if (!function_exists('get_option')) {
            eval('function get_option($k, $d = false) { return $GLOBALS["__f606_options"][$k] ?? $d; }');
        }
        if (!function_exists('update_option')) {
            eval('function update_option($k, $v, $a = null) { $GLOBALS["__f606_options"][$k] = $v; return true; }');
        }

        $GLOBALS['__f606_options'] = [];
        $GLOBALS['__f606_mkdir']   = false;

        // Keep error_log() out of the test output, and make it readable.
        $this->errorLogFile = (string) tempnam(sys_get_temp_dir(), 'f606log');
        ini_set('error_log', $this->errorLogFile);

        $this->resetLogger();
    }

    protected function tearDown(): void
    {
        // No restore_error_handler() here: initCapturing() already restores
        // its own in a finally, and a second restore would pop PHPUnit's
        // handler instead - which PHPUnit reports as a RISKY test.
        if ($this->errorLogFile !== '' && file_exists($this->errorLogFile)) {
            @unlink($this->errorLogFile);
        }
        parent::tearDown();
    }

    private function resetLogger(): void
    {
        foreach (['initialised' => false, 'protectionReported' => false, 'log_file' => null] as $name => $value) {
            $p = new ReflectionProperty(Logger::class, $name);
            $p->setAccessible(true);
            $p->setValue(null, $value);
        }
    }

    /**
     * Run ensureInit() with E_USER_WARNING captured rather than thrown —
     * PHPUnit promotes warnings to failures, and the warning IS the behaviour
     * under test here.
     */
    private function initCapturing(): void
    {
        $this->captured = [];
        set_error_handler(function (int $no, string $str): bool {
            $this->captured[] = $str;

            return true;
        });

        try {
            $m = new \ReflectionMethod(Logger::class, 'ensureInit');
            $m->setAccessible(true);
            $m->invoke(null);
        } finally {
            restore_error_handler();
        }
    }

    private static function logFile(): ?string
    {
        $p = new ReflectionProperty(Logger::class, 'log_file');
        $p->setAccessible(true);

        /** @var string|null $v */
        $v = $p->getValue();

        return $v;
    }

    private function assertReported(string $needle): void
    {
        $all = implode("\n", $this->captured);
        self::assertStringContainsString($needle, $all, 'the failure must be reported');
        // ⚠ Through a channel that cannot recurse: the report must NOT be a
        // Logger line, or it would be written into the directory it warns
        // about — and would vanish when that directory is unwritable.
        self::assertStringContainsString('[BCC Logger]', $all);
    }

    // ── inside the web root: refuse ────────────────────────────────────

    /**
     * ⚠⚠ The case that matters. ABSPATH is the web root in this suite, so a
     * directory beneath it is web-served. With the deny files unwritable,
     * `log_file` must stay null — which makes every write() fall through to
     * `error_log()`, the path it already takes when the primary write fails.
     */
    public function testAnUnprotectableDirectoryInsideTheWebRootIsNotUsed(): void
    {
        $dir = ABSPATH . 'f606-inside-' . bin2hex(random_bytes(4));
        define('WP_CONTENT_DIR', ABSPATH . 'wp-content');
        define('BCC_LOG_DIR', $dir);

        $this->initCapturing();

        self::assertNull(self::logFile(), 'no log file may be chosen in an unprotected web-served directory');
        $this->assertReported('NOT writing logs there');
        self::assertDirectoryDoesNotExist($dir, 'control: the directory really was never created');
    }

    // ── outside the web root: report, keep logging ─────────────────────

    /**
     * Outside the web root the deny files are belt-and-braces, so their
     * absence is worth saying out loud but is not a reason to stop logging.
     */
    public function testAnUnprotectableDirectoryOutsideTheWebRootStillLogs(): void
    {
        $dir = rtrim(str_replace('\\', '/', (string) sys_get_temp_dir()), '/')
            . '/f606-outside-' . bin2hex(random_bytes(4));
        define('WP_CONTENT_DIR', ABSPATH . 'wp-content');
        define('BCC_LOG_DIR', $dir);

        $this->initCapturing();

        self::assertNotNull(self::logFile(), 'logging continues outside the web root');
        self::assertStringStartsWith($dir, (string) self::logFile());
        $this->assertReported('outside the web root, so logging continues');
    }

    // ── ⭐ anti-vacuity control ────────────────────────────────────────

    /**
     * ⭐ CONTROL. A writable directory: both files are written, a log file is
     * chosen, and NOTHING is reported. Without this, an implementation that
     * always reported and never logged would pass both tests above.
     */
    public function testAWritableDirectoryIsProtectedAndReportsNothing(): void
    {
        $dir = rtrim(str_replace('\\', '/', (string) sys_get_temp_dir()), '/')
            . '/f606-ok-' . bin2hex(random_bytes(4));
        $GLOBALS['__f606_mkdir'] = true;
        define('WP_CONTENT_DIR', ABSPATH . 'wp-content');
        define('BCC_LOG_DIR', $dir);

        $this->initCapturing();

        self::assertSame([], $this->captured, 'a protected directory reports nothing');
        self::assertNotNull(self::logFile());
        self::assertFileExists($dir . '/.htaccess');
        self::assertFileExists($dir . '/index.php');

        // The deny rules are COMPLETE, not a truncated prefix: a partial
        // <IfModule> block denies nothing.
        $htaccess = (string) file_get_contents($dir . '/.htaccess');
        self::assertStringContainsString('Require all denied', $htaccess);
        self::assertStringEndsWith("\n", $htaccess);

        foreach (['/.htaccess', '/index.php'] as $f) {
            @unlink($dir . $f);
        }
        @rmdir($dir);
    }

    /**
     * ⚠⚠ AN EMPTY FILE IS NOT PROTECTION, so it is rewritten.
     *
     * `file_exists()` alone answered "protected" for a zero-byte
     * `.htaccess` — including one the writer itself could leave behind after
     * a failed write, since the failure is reported once per request and
     * would then be forgotten. An empty deny file denies nothing.
     *
     * This is the portable half of the rule. The other half — removing a
     * file that could not be written in full — needs a disk that fills
     * mid-write, which cannot be produced here; this case pins the
     * behaviour that makes the removal matter.
     */
    public function testAnEmptyProtectionFileIsTreatedAsMissingAndRewritten(): void
    {
        $dir = rtrim(str_replace('\\', '/', (string) sys_get_temp_dir()), '/')
            . '/f606-empty-' . bin2hex(random_bytes(4));
        @mkdir($dir, 0775, true);
        file_put_contents($dir . '/.htaccess', '');
        self::assertSame(0, (int) filesize($dir . '/.htaccess'), 'precondition: empty');

        $GLOBALS['__f606_mkdir'] = true;
        define('WP_CONTENT_DIR', ABSPATH . 'wp-content');
        define('BCC_LOG_DIR', $dir);

        $this->initCapturing();

        self::assertSame([], $this->captured, 'a rewritten directory reports nothing');
        self::assertNotNull(self::logFile(), 'and the directory is used');

        $htaccess = (string) file_get_contents($dir . '/.htaccess');
        self::assertGreaterThan(0, strlen($htaccess), 'the empty file was rewritten');
        self::assertStringContainsString('Require all denied', $htaccess);
        self::assertStringEndsWith("\n", $htaccess);

        foreach (['/.htaccess', '/index.php'] as $f) {
            @unlink($dir . $f);
        }
        @rmdir($dir);
    }

    /**
     * ⭐ CONTROL for the case above: an operator's OWN non-empty
     * `.htaccess` is left exactly as it is.
     *
     * Without this, a writer that rewrote unconditionally would satisfy the
     * empty-file test while silently overwriting hand-written rules — a
     * worse outcome than the bug being fixed, and the reason "present" is
     * defined as non-empty rather than as "matches what we would write".
     */
    public function testAnOperatorsOwnProtectionFileIsNotOverwritten(): void
    {
        $dir = rtrim(str_replace('\\', '/', (string) sys_get_temp_dir()), '/')
            . '/f606-own-' . bin2hex(random_bytes(4));
        @mkdir($dir, 0775, true);
        $mine = "# operator rules\nRequire all denied\n";
        file_put_contents($dir . '/.htaccess', $mine);

        $GLOBALS['__f606_mkdir'] = true;
        define('WP_CONTENT_DIR', ABSPATH . 'wp-content');
        define('BCC_LOG_DIR', $dir);

        $this->initCapturing();

        self::assertSame([], $this->captured);
        self::assertSame(
            $mine,
            (string) file_get_contents($dir . '/.htaccess'),
            "an existing non-empty file is never rewritten"
        );

        foreach (['/.htaccess', '/index.php'] as $f) {
            @unlink($dir . $f);
        }
        @rmdir($dir);
    }

    /**
     * ⭐ An EMPTY `index.php` THAT PHP CANNOT WRITE IS LEFT ALONE.
     *
     * An empty `index.php` is not a leftover — it is working protection,
     * the thing that stops directory listing where `.htaccess` is ignored,
     * and an empty index file is a common hardening pattern. Removing one
     * leaves the directory worse off than before the call, and removal only
     * needs write access to the DIRECTORY, so a read-only protection file
     * in a writable directory was exactly the case that lost it.
     *
     * ⚠ This test FAILS at the previous head, where the file is deleted.
     * That is the point of it: every other case in this file passes both
     * before and after, because they turn on whether a file is rewritten
     * rather than on whether one is destroyed.
     *
     * Skipped where the premise cannot hold: root ignores permission bits,
     * and Windows does not implement them this way.
     */
    public function testAnUnwritableEmptyIndexFileIsPutBackNotDeleted(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            self::markTestSkipped('POSIX mode bits are not honoured on Windows');
        }
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            self::markTestSkipped('root ignores the read-only bit this case depends on');
        }

        $dir = rtrim(str_replace('\\', '/', (string) sys_get_temp_dir()), '/')
            . '/f606-ro-' . bin2hex(random_bytes(4));
        @mkdir($dir, 0775, true);

        $index = $dir . '/index.php';
        file_put_contents($index, '');
        @chmod($index, 0444);

        // Preconditions, asserted rather than assumed: the file is empty,
        // PHP cannot write it, and the DIRECTORY is writable — which is
        // what makes a delete possible while a write is not.
        self::assertSame(0, (int) filesize($index), 'precondition: empty');
        self::assertFalse(is_writable($index), 'precondition: the file is read-only to PHP');
        self::assertTrue(is_writable($dir), 'precondition: the directory is writable');

        $GLOBALS['__f606_mkdir'] = true;
        define('WP_CONTENT_DIR', ABSPATH . 'wp-content');
        define('BCC_LOG_DIR', $dir);

        $this->initCapturing();

        self::assertFileExists($index, 'the listing protection must survive a write it could not make');
        self::assertSame(0, (int) filesize($index), 'and must still be the empty file it was');

        // The failure is still reported — the directory is not silently
        // treated as protected.
        self::assertNotSame([], $this->captured, 'an unprotectable directory still reports');

        @chmod($index, 0644);
        foreach (['/.htaccess', '/index.php'] as $f) {
            @unlink($dir . $f);
        }
        @rmdir($dir);
    }
}
