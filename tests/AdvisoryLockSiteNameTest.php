<?php

declare(strict_types=1);

namespace BCC\Core\Tests;

use BCC\Core\DB\AdvisoryLock;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * A database lock belongs to one site: two sites on one server never wait for
 * each other, and every connection of one site asks for the same name.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class AdvisoryLockSiteNameTest extends TestCase
{
    private \BccLockServer $server;

    protected function setUp(): void
    {
        require_once __DIR__ . '/Stubs/lock-server-wpdb.php';
        $this->server = new \BccLockServer();
    }

    private function connect(?string $database = 'shop', string $prefix = 'wp_'): \BccLockServerWpdb
    {
        return $GLOBALS['wpdb'] = new \BccLockServerWpdb($this->server, $database, $prefix);
    }

    /** @return array<string, array{string, string}> */
    public static function otherSites(): array
    {
        return [
            'another database, same prefix' => ['shop_test', 'wp_'],
            'same database, another prefix' => ['shop', 'wp2_'],
            'a letter moved over'           => ['shopw', 'p_'],
        ];
    }

    #[DataProvider('otherSites')]
    public function testAnotherSiteTakesTheSameKeyAtTheSameTime(string $database, string $prefix): void
    {
        $this->connect();
        self::assertTrue(AdvisoryLock::acquire('bcc_job'));

        $this->connect($database, $prefix);
        self::assertTrue(AdvisoryLock::acquire('bcc_job'));
        self::assertCount(2, $this->server->locks);
    }

    public function testASecondConnectionOfTheSameSiteIsRefusedUntilTheRelease(): void
    {
        $first = $this->connect();
        self::assertTrue(AdvisoryLock::acquire('bcc_job'));

        $second = $this->connect();
        self::assertFalse(AdvisoryLock::acquire('bcc_job'));
        AdvisoryLock::release('bcc_job');
        self::assertCount(1, $this->server->locks, 'a connection cannot free what another one holds');

        $GLOBALS['wpdb'] = $first;
        AdvisoryLock::release('bcc_job');
        self::assertSame([], $this->server->locks);

        $GLOBALS['wpdb'] = $second;
        self::assertTrue(AdvisoryLock::acquire('bcc_job'));
    }

    /** @return array<string, array{string}> */
    public static function keys(): array
    {
        return [
            'short'                      => ['bcc_job'],
            'carries the prefix already' => ['wp_bcc_rank_daily_evaluate'],
            'the longest that fits'      => [str_repeat('k', 51)],
            'one too long'               => [str_repeat('k', 52)],
            'the old limit'              => [str_repeat('k', 64)],
            'far too long'               => [str_repeat('k', 300)],
            'long, not only ASCII'       => ['bcc_job1_' . str_repeat('ü', 60)],
            'released by SQL elsewhere'  => ['bcc_disputes_auto_resolve'],
        ];
    }

    #[DataProvider('keys')]
    public function testAReleaseFreesExactlyWhatWasTaken(string $key): void
    {
        $this->connect();
        self::assertTrue(AdvisoryLock::acquire('bcc_other'));
        $other = $this->server->locks;

        self::assertTrue(AdvisoryLock::acquire($key));
        self::assertCount(2, $this->server->locks);
        self::assertTrue(AdvisoryLock::acquire($key), 'the same connection may take it again');
        AdvisoryLock::release($key);
        self::assertCount(2, $this->server->locks, 'one release for one acquire');
        AdvisoryLock::release($key);

        self::assertSame($other, $this->server->locks);
        foreach ($this->server->names as $name) {
            self::assertLessThanOrEqual(64, strlen($name));
            self::assertTrue(mb_check_encoding($name, 'UTF-8'));
        }
    }

    public function testLongKeysThatDifferOnlyAtTheEndStayDifferent(): void
    {
        $this->connect();
        $start = str_repeat('k', 80);

        self::assertTrue(AdvisoryLock::acquire($start . '1'));
        $this->connect();
        self::assertTrue(AdvisoryLock::acquire($start . '2'));
        self::assertFalse(AdvisoryLock::acquire($start . '1'));
        self::assertStringContainsString(':' . str_repeat('k', 30), $this->server->names[0], 'the start stays readable');
    }

    public function testLongKeysThatDifferOnlyInACharacterLeftOutStayDifferent(): void
    {
        $this->connect();

        self::assertNotSame(
            AdvisoryLock::nameOnServer(str_repeat('k', 60) . 'ü'),
            AdvisoryLock::nameOnServer(str_repeat('k', 60) . 'ä')
        );
    }

    public function testTheNameHidesTheDatabase(): void
    {
        $this->connect('customer_shop', 'secretprefix_');
        $name = AdvisoryLock::nameOnServer('bcc_job');

        self::assertMatchesRegularExpression('/^[0-9a-f]{12}:bcc_job$/', $name);
        self::assertStringNotContainsString('shop', $name);
        self::assertStringNotContainsString('secretprefix', $name);
    }

    /** @return array<string, array{string}> */
    public static function plainKeys(): array
    {
        return [
            'relationship log' => ['bcc_vrl_append'],
            'auto-resolve'     => ['bcc_disputes_auto_resolve'],
            'reconcile'        => ['bcc_disputes_reconcile'],
            'pinned post'      => ['bcc_ann_pin_7'],
        ];
    }

    /** bcc-trust releases or checks these with SQL of its own, by the plain name. */
    #[DataProvider('plainKeys')]
    public function testAKeyThatTrustAlsoUsesInItsOwnSqlKeepsItsName(string $key): void
    {
        $wpdb = $this->connect();
        self::assertTrue(AdvisoryLock::acquire($key));
        self::assertSame([$key], array_keys($this->server->locks));

        self::assertSame('1', $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $key)));
        self::assertSame([], $this->server->locks);
    }

    public function testOnlyThoseKeysKeepTheirName(): void
    {
        $this->connect();

        foreach (['bcc_vrl_append2', 'x_bcc_ann_pin_7', 'bcc_disputes_auto'] as $key) {
            self::assertStringEndsWith(':' . $key, AdvisoryLock::nameOnServer($key));
        }
    }

    public function testWithoutADatabaseNameTheKeyStaysAsItIs(): void
    {
        foreach ([null, ''] as $database) {
            $this->connect($database);
            self::assertSame('bcc_job', AdvisoryLock::nameOnServer('bcc_job'));
        }
    }
}
