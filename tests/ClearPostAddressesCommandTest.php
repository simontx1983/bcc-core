<?php

declare(strict_types=1);

namespace BCC\Core\CLI\Tests;

use BCC\Core\CLI\ClearPostAddressesCommand as Command;
use BCC\Core\Repositories\PeepSoStoredAddressRepository;
use BCC\Core\Tests\Stubs\PdoWpdb;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * The clearing of the network address column of posts, comments and messages: it only counts
 * unless told to apply, changes no other column, and leaves no row with an address.
 *
 * The statements really run: on SQLite (⚠ FAILS, not skips, in GitHub Actions without pdo_sqlite),
 * and on MySQL or MariaDB when BCC_TEST_DB_PORT is set.
 */
#[CoversClass(Command::class)]
#[CoversClass(PeepSoStoredAddressRepository::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ClearPostAddressesCommandTest extends TestCase
{
    private ?PDO $pdo = null;
    private PdoWpdb $db;
    private string $table = '';

    protected function setUp(): void
    {
        require_once __DIR__ . '/Stubs/pdo-wpdb.php';
        require_once __DIR__ . '/Stubs/member-folders-process-stubs.php';
        require_once __DIR__ . '/Stubs/recording-logger.php';
        $GLOBALS['__bcc_log_lines'] = [];
        $GLOBALS['__bcc_mf_cli'] = ['log' => [], 'error' => [], 'success' => []];

        $this->pdo   = $this->connect();
        $prefix      = 'ca' . bin2hex(random_bytes(3)) . '_';
        $this->table = $prefix . 'peepso_activities';
        $this->pdo->exec("CREATE TABLE {$this->table} (act_id BIGINT PRIMARY KEY, act_owner_id BIGINT, act_module_id INT, act_ip VARCHAR(64) NOT NULL DEFAULT '', act_description VARCHAR(255) NULL)");
        $this->db        = new PdoWpdb($this->pdo, $prefix);
        $GLOBALS['wpdb'] = $this->db;

        // Posts and comments (1), photos (4), messages (6), with gaps in the numbers and two rows without an address.
        foreach ([[1, 1, '203.0.113.7'], [2, 1, ''], [5, 4, '2001:db8::1'], [6, 6, '203.0.113.8'], [90, 6, ''], [5000, 1, '203.0.113.9'], [9001, 6, '203.0.113.7']] as [$id, $module, $ip]) {
            $this->pdo->prepare("INSERT INTO {$this->table} VALUES (?, ?, ?, ?, ?)")->execute([$id, $id + 7, $module, $ip, "text {$id}"]);
        }
    }

    protected function tearDown(): void
    {
        $this->pdo?->exec("DROP TABLE IF EXISTS {$this->table}");
        $this->pdo = null;
    }

    public function testWithoutApplyItOnlyCounts(): void
    {
        $before = $this->rows();

        self::assertSame(0, $this->command([]));

        self::assertSame($before, $this->rows());
        self::assertContains('Rows with an address: 5', $this->said('log'));
        self::assertContains('There is no way back after --apply: no copy is kept.', $this->said('log'));
        self::assertStringNotContainsString('203.0.113', implode("\n", $this->said('log')), 'no address is printed');
        self::assertSame([], preg_grep('/^(UPDATE|DELETE|INSERT)/', $this->db->log));
    }

    public function testApplyLeavesNoRowWithAnAddressAndChangesNothingElse(): void
    {
        $expected = array_map(static fn (array $row): array => ['act_ip' => ''] + $row, $this->rows());

        self::assertSame(0, $this->command(['apply' => true, 'confirm' => Command::token('private-test')]));

        self::assertEquals($expected, $this->rows(), 'every row is still there with its other columns');
        self::assertSame(0, PeepSoStoredAddressRepository::count());
        self::assertContains('Cleared: 5', $this->said('log'));
        self::assertSame(['No row has an address any more.'], $this->said('success'));
        self::assertSame([
            ['info', '[bcc-core] clear-post-addresses starting', ['environment' => 'private-test', 'limit' => 0, 'rows' => 5]],
            ['info', '[bcc-core] clear-post-addresses ended', ['cleared' => 5, 'failed' => false, 'left' => 0]],
        ], $GLOBALS['__bcc_log_lines']);
    }

    public function testApplyNeedsTheTokenOfThisEnvironment(): void
    {
        foreach ([null, 'wrong', Command::token('production')] as $token) {
            self::assertSame(2, $this->command(['apply' => true] + ($token === null ? [] : ['confirm' => $token])));
        }
        self::assertSame(5, PeepSoStoredAddressRepository::count());
    }

    public function testItWorksInBatchesAndCoversEveryRow(): void
    {
        self::assertSame(['cleared' => 5, 'failed' => false], Command::run(0, 2));
        self::assertCount(3, (array) preg_grep('/^UPDATE/', $this->db->log), 'two, two and one');
        self::assertSame(0, PeepSoStoredAddressRepository::count());
        self::assertSame(['cleared' => 0, 'failed' => false], Command::run(0, 2), 'a second run has nothing to do');
    }

    public function testTheLimitIsExactAndTheNextRunGoesOn(): void
    {
        self::assertSame(0, $this->command(['apply' => true, 'confirm' => Command::token('private-test'), 'limit' => '3']));
        self::assertSame(2, PeepSoStoredAddressRepository::count());
        self::assertSame(['Stopped at the limit.'], $this->said('success'));

        self::assertSame(['cleared' => 2, 'failed' => false], Command::run(0));
    }

    public function testAFailedWriteIsReportedAndARerunGoesOn(): void
    {
        $this->db->failOn = '/^UPDATE .*act_id > 6 /';
        self::assertSame(['cleared' => 3, 'failed' => true], Command::run(0, 3));

        $this->db->failOn = '/^UPDATE/';
        self::assertSame(3, $this->command(['apply' => true, 'confirm' => Command::token('private-test')]));
        self::assertSame([], $this->said('success'));

        $this->db->failOn = null;
        self::assertSame(['cleared' => 2, 'failed' => false], Command::run(0, 3));
    }

    public function testAFailedReadIsNeverNothingToDo(): void
    {
        $this->db->failOn = '/^SELECT act_id/';
        self::assertSame(['cleared' => 0, 'failed' => true], Command::run(0));

        $this->db->failOn = '/^SELECT COUNT/';
        self::assertNull(PeepSoStoredAddressRepository::count());
        self::assertSame(3, $this->command([]), 'the count fails');
        self::assertSame([], $this->said('success'));
        self::assertSame(3, $this->command(['apply' => true, 'confirm' => Command::token('private-test')]));

        $this->db->failOn = null;
        self::assertSame(5, PeepSoStoredAddressRepository::count(), 'nothing was changed');
    }

    /** Wiring drift check only: the command exists in WP-CLI and nowhere else. */
    public function testItIsReachedOnlyThroughWpCli(): void
    {
        $source = (string) file_get_contents(__DIR__ . '/../bcc-core.php');
        $block  = substr($source, (int) strpos($source, "if (defined('WP_CLI') && WP_CLI) {"));
        $block  = substr($block, 0, (int) strpos($block, "\n}"));

        self::assertStringContainsString("\\WP_CLI::add_command('bcc-core clear-post-addresses', \\BCC\\Core\\CLI\\ClearPostAddressesCommand::class);", $block);
        self::assertSame(1, substr_count($source, 'ClearPostAddressesCommand'));
    }

    // ---------------------------------------------------------------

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

    /** @return list<string> */
    private function said(string $kind): array
    {
        return array_values($GLOBALS['__bcc_mf_cli'][$kind]);
    }

    /** @return list<array<string, mixed>> */
    private function rows(): array
    {
        return $this->pdo?->query("SELECT act_ip, act_id, act_owner_id, act_module_id, act_description FROM {$this->table} ORDER BY act_id")->fetchAll(PDO::FETCH_ASSOC) ?? [];
    }

    private function connect(): PDO
    {
        $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION];
        $port    = getenv('BCC_TEST_DB_PORT');
        if ($port !== false && $port !== '') {
            return new PDO(
                sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', getenv('BCC_TEST_DB_HOST') ?: '127.0.0.1', (int) $port, getenv('BCC_TEST_DB_NAME') ?: 'bcc_test'),
                getenv('BCC_TEST_DB_USER') ?: 'root',
                getenv('BCC_TEST_DB_PASS') ?: '',
                $options
            );
        }
        if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            if (getenv('GITHUB_ACTIONS') === 'true') {
                self::fail('pdo_sqlite is missing in CI: these statements would not run at all.');
            }
            self::markTestSkipped('Needs pdo_sqlite, or BCC_TEST_DB_PORT for MySQL.');
        }

        return new PDO('sqlite::memory:', null, null, $options);
    }
}
