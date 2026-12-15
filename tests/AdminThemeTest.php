<?php

declare(strict_types=1);

namespace BCC\Core\Admin\Tests;

use BCC\Core\Admin\AdminTheme;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class AdminThemeTest extends TestCase
{
    protected function setUp(): void
    {
        require_once __DIR__ . '/Stubs/admin-theme-stubs.php';
        $_GET = ['page' => 'bcc-chains'];
        $GLOBALS['pagenow'] = 'admin.php';
        $GLOBALS['theme_caps'] = ['manage_options'];
        $GLOBALS['theme_filters'] = [
            'bcc_admin_hidden_pages' => ['bcc-wallets'],
            'bcc_admin_dev_pages' => ['bcc-developer'],
        ];
        $GLOBALS['menu'] = [
            ['BCC On-Chain', 'manage_options', 'bcc-verify-collections'],
            ['BCC System', 'manage_options', 'bcc-system-health'],
            ['Other plugin', 'manage_options', 'foreign-page'],
        ];
        $GLOBALS['submenu'] = [
            'bcc-verify-collections' => [
                ['Collections', 'manage_options', 'bcc-verify-collections'],
                ['Chains', 'manage_options', 'bcc-chains'],
                ['Denied', 'private_cap', 'bcc-private'],
                ['Alias', 'manage_options', 'bcc-wallets'],
                ['External', 'manage_options', 'https://example.test/'],
            ],
            'bcc-system-health' => [
                ['Health', 'manage_options', 'bcc-system-health'],
                ['Developer', 'manage_options', 'bcc-developer'],
            ],
        ];
        $GLOBALS['theme_styles'] = $GLOBALS['theme_scripts'] = $GLOBALS['theme_widgets'] = [];
    }

    public function testNavigationUsesRegisteredOrderAndHidesInaccessibleAndUnlistedTools(): void
    {
        $groups = AdminTheme::navigation();
        self::assertSame(['BCC On-Chain', 'BCC System'], array_column($groups, 'label'));
        self::assertSame(['bcc-verify-collections', 'bcc-chains'], array_column($groups[0]['pages'], 'slug'));
        self::assertSame(['bcc-system-health'], array_column($groups[1]['pages'], 'slug'));
        $GLOBALS['theme_caps'] = [];
        self::assertSame([], AdminTheme::navigation());
    }

    public function testMalformedRegistriesFailClosed(): void
    {
        $GLOBALS['menu'][] = ['Bad', [], 'bcc-invalid'];
        $GLOBALS['submenu']['bcc-system-health'] = 'unavailable';
        $GLOBALS['submenu']['bcc-verify-collections'][] = ['Bad', 'manage_options', []];
        self::assertCount(1, AdminTheme::navigation());
        $GLOBALS['submenu'] = null;
        self::assertSame([], AdminTheme::navigation());
    }

    public function testWorkspaceEscapesLabelsAndMarksTheCurrentPage(): void
    {
        $GLOBALS['submenu']['bcc-verify-collections'][1][0] = 'Chains & <img src=x onerror=alert(1)>';
        ob_start();
        AdminTheme::renderWorkspace();
        $html = (string) ob_get_clean();
        self::assertStringContainsString('admin.php?page=bcc-chains" aria-current="page"', $html);
        self::assertStringContainsString('Chains &amp;', $html);
        self::assertStringNotContainsString('<img', $html);
        self::assertStringNotContainsString('bcc-wallets', $html);
        self::assertStringNotContainsString('bcc-private', $html);
        self::assertStringContainsString('class="bcc-tool-search" hidden', $html);
    }

    public function testBccDetectionRemainsNarrowForNoticeFiltering(): void
    {
        self::assertTrue(AdminTheme::isBccPage());
        self::assertStringContainsString('bcc-admin-shell bcc-admin', AdminTheme::bodyClass('wp-admin'));
        $_GET = [];
        $GLOBALS['pagenow'] = 'plugins.php';
        self::assertFalse(AdminTheme::isBccPage());
        self::assertSame('wp-admin bcc-admin-shell bcc-admin-native', AdminTheme::bodyClass('wp-admin'));
        $_GET = ['page' => 'third-party'];
        self::assertSame('wp-admin bcc-admin-shell', AdminTheme::bodyClass('wp-admin'));
        $_GET = [];
        $GLOBALS['pagenow'] = 'post.php';
        self::assertSame('wp-admin bcc-admin-shell', AdminTheme::bodyClass('wp-admin'));
        $_GET = ['page' => ['bcc-chains']];
        self::assertFalse(AdminTheme::isBccPage());
    }

    public function testShellCssIsGlobalButEnhancementScriptOnlyRunsOnBccPages(): void
    {
        $_GET = [];
        AdminTheme::enqueue();
        self::assertCount(1, $GLOBALS['theme_styles']);
        self::assertSame([], $GLOBALS['theme_scripts']);
        self::assertSame((string) filemtime(dirname(__DIR__) . '/assets/css/bcc-admin.css'), $GLOBALS['theme_styles'][0]['version']);
        $_GET = ['page' => 'bcc-chains'];
        AdminTheme::enqueue();
        self::assertCount(1, $GLOBALS['theme_scripts']);
        self::assertSame([], $GLOBALS['theme_scripts'][0]['deps']);
        self::assertTrue($GLOBALS['theme_scripts'][0]['footer']);
    }

    public function testWorkspaceNeverRendersOnAnotherPluginsPage(): void
    {
        $_GET = ['page' => 'third-party'];
        ob_start();
        AdminTheme::renderWorkspace();
        self::assertSame('', ob_get_clean());
    }

    public function testDashboardWidgetContainsOnlyAccessibleRegisteredLinks(): void
    {
        AdminTheme::registerLaunchpad();
        self::assertCount(1, $GLOBALS['theme_widgets']);
        ob_start();
        ($GLOBALS['theme_widgets'][0]['callback'])();
        $html = (string) ob_get_clean();
        self::assertStringContainsString('bcc-chains', $html);
        self::assertStringNotContainsString('bcc-developer', $html);
        $GLOBALS['theme_caps'] = [];
        $GLOBALS['theme_widgets'] = [];
        AdminTheme::registerLaunchpad();
        self::assertSame([], $GLOBALS['theme_widgets']);
    }
}
