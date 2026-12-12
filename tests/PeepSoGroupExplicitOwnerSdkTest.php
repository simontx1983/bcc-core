<?php

declare(strict_types=1);

namespace BCC\Core\PeepSo\Tests;

use PHPUnit\Framework\TestCase;

/** Actual installed SDK methods with recording doubles; not a WordPress boot. */
final class PeepSoGroupExplicitOwnerSdkTest extends TestCase
{
    private static function sdkRoot(): ?string
    {
        $explicit = getenv('BCC_TEST_PEEPSO_PLUGIN_ROOT');
        if (is_string($explicit) && $explicit !== '') {
            self::assertFileExists($explicit . '/peepso-groups/classes/models/group.php', 'Explicit SDK root must be valid.');
            return $explicit;
        }
        $directory = __DIR__;
        for ($level = 0; $level < 12; ++$level) {
            foreach ([$directory, $directory . '/app/public/wp-content/plugins', $directory . '/wp-content/plugins'] as $candidate) {
                if (is_file($candidate . '/peepso-groups/classes/models/group.php')) { return $candidate; }
            }
            $parent = dirname($directory);
            if ($parent === $directory) { break; }
            $directory = $parent;
        }
        return null;
    }

    private static function execute(string $mode = ''): array
    {
        $sdk = self::sdkRoot();
        if ($sdk === null) { self::markTestSkipped('Installed PeepSo SDK absent; mandatory local SDK execution remains separate from ordinary CI.'); }
        $pipes = [];
        $process = proc_open([PHP_BINARY, __DIR__ . '/fixtures/explicit-owner-sdk.php', $sdk, dirname(__DIR__), $mode], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), (string) $errors . (string) $output);
        return json_decode((string) $output, true, 512, JSON_THROW_ON_ERROR);
    }

    public function testNativeExistingIdOwnerMembershipAlbumAndRequestGuardLifecycle(): void
    {
        $result = self::execute();
        self::assertTrue($result['result']['ok'], json_encode($result, JSON_THROW_ON_ERROR));
        self::assertSame(51, $result['first_insert']['post_author']);
        self::assertSame('draft', $result['first_insert']['post_status']);
        self::assertSame('publish', $result['final_post']['post_status']);
        self::assertSame(['51' => 'member_owner'], $result['members']);
        self::assertSame(41, $result['actor']);
        self::assertSame(1, $result['create_hook_count']);
        self::assertTrue($result['pinned_during_writes']);
        self::assertTrue($result['request_restored']);
        self::assertTrue($result['configured_before_publication']);
        self::assertSame(1, $result['member_count']);
        self::assertCount(3, $result['albums']);
        foreach ($result['albums'] as $album) {
            self::assertSame(101, $album['pho_owner_id']);
            self::assertSame(8, $album['pho_module_id']);
        }
        self::assertSame(0, $result['personal_activities']);
        self::assertSame(['PeepSoGroup', 'PeepSoGroupUser', 'PeepSoGroupUsers', 'PeepSoGroupsPlugin::action_setup_group_album'], $result['native_methods']);
    }

    public function testPublicationFilterCannotRunNativeCreateHookAfterChangingClosedPrivacy(): void
    {
        $result = self::execute('publication-privacy-change');
        self::assertFalse($result['result']['ok']);
        self::assertTrue($result['result']['committed']);
        self::assertFalse($result['result']['compensated']);
        self::assertSame('publish', $result['final_post']['post_status']);
        self::assertSame(0, $result['create_hook_count']);
        self::assertSame([], $result['albums']);
        self::assertSame(['51' => 'member_owner'], $result['members']);
        self::assertTrue($result['request_restored']);
    }

    public function testNativePublishedReloadSlugRepairMustReproveOwnerBeforeCreateEvent(): void
    {
        $result = self::execute('slug-reload-owner-change');
        self::assertFalse($result['result']['ok']);
        self::assertTrue($result['result']['committed']);
        self::assertFalse($result['result']['compensated']);
        self::assertSame('publish', $result['final_post']['post_status']);
        self::assertSame(71, $result['final_post']['post_author']);
        self::assertSame(0, $result['create_hook_count']);
        self::assertSame([], $result['albums']);
        self::assertSame(0, $result['deletion_count']);
        self::assertSame(['51' => 'member_owner'], $result['members']);
        self::assertSame(41, $result['actor']);
    }
}
