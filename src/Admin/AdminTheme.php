<?php

declare(strict_types=1);

namespace BCC\Core\Admin;

/** Shared WordPress chrome and an accessible workspace for registered BCC tools. */
final class AdminTheme
{
    public const BODY_CLASS = 'bcc-admin';
    public const HANDLE = 'bcc-admin-theme';

    public static function register(): void
    {
        add_filter('admin_body_class', [self::class, 'bodyClass']);
        add_action('admin_enqueue_scripts', [self::class, 'enqueue']);
        add_action('in_admin_header', [self::class, 'renderWorkspace']);
        add_action('wp_dashboard_setup', [self::class, 'registerLaunchpad']);
    }

    public static function isBccPage(): bool
    {
        return str_starts_with(self::currentPage(), 'bcc-');
    }

    /** @param string $classes Space-separated body classes from WordPress. */
    public static function bodyClass($classes): string
    {
        $classes = (string) $classes . ' bcc-admin-shell';
        if (self::isBccPage()) {
            return $classes . ' ' . self::BODY_CLASS;
        }
        // Plugin pages, block editors and media dialogs retain their content styles.
        global $pagenow;
        $native = [
            'index.php', 'edit.php', 'edit-tags.php', 'upload.php',
            'plugins.php', 'plugin-install.php', 'themes.php', 'theme-install.php',
            'users.php', 'user-new.php', 'profile.php', 'tools.php', 'import.php',
            'export.php', 'site-health.php', 'update-core.php',
            'options-general.php', 'options-writing.php', 'options-reading.php',
            'options-discussion.php', 'options-media.php', 'options-permalink.php',
            'options-privacy.php',
        ];
        return self::currentPage() === '' && in_array($pagenow, $native, true)
            ? $classes . ' bcc-admin-native' : $classes;
    }

    public static function enqueue(): void
    {
        $root = dirname(__DIR__, 2);
        wp_enqueue_style(self::HANDLE,
            plugins_url('assets/css/bcc-admin.css', $root . '/bcc-core.php'),
            [], self::assetVersion($root . '/assets/css/bcc-admin.css'));
        if (self::isBccPage()) {
            wp_enqueue_script(self::HANDLE,
                plugins_url('assets/js/bcc-admin.js', $root . '/bcc-core.php'),
                [], self::assetVersion($root . '/assets/js/bcc-admin.js'), true);
        }
    }

    /**
     * Use WordPress's final menu instead of maintaining a second registry.
     * Display checks complement (never replace) each page's access checks.
     *
     * @return list<array{label: string, pages: non-empty-list<array{slug: string, label: string}>}>
     */
    public static function navigation(): array
    {
        global $menu, $submenu;
        if (!is_array($menu) || !is_array($submenu)) {
            return [];
        }
        $groups = [];
        foreach ($menu as $item) {
            if (!is_array($item) || !isset($item[0], $item[1], $item[2])
                || !is_string($item[2]) || !self::visibleSlug($item[2])
                || !is_string($item[1]) || !current_user_can($item[1])) {
                continue;
            }
            $pages = [];
            $children = $submenu[$item[2]] ?? [];
            if (!is_array($children)) {
                continue;
            }
            foreach ($children as $child) {
                if (!is_array($child) || !isset($child[0], $child[1], $child[2])
                    || !is_string($child[2]) || !self::visibleSlug($child[2])
                    || !is_string($child[1]) || !current_user_can($child[1])
                    || !is_string($child[0])) {
                    continue;
                }
                $pages[$child[2]] = ['slug' => $child[2], 'label' => wp_strip_all_tags($child[0])];
            }
            if ($pages !== [] && is_string($item[0])) {
                $groups[] = ['label' => wp_strip_all_tags($item[0]), 'pages' => array_values($pages)];
            }
        }
        return $groups;
    }

    public static function renderWorkspace(): void
    {
        if (!self::isBccPage()) {
            return;
        }
        $groups = self::navigation();
        if ($groups === []) {
            return;
        }
        $current = self::currentPage();
        echo '<header class="bcc-workspace-header">';
        echo '<div class="bcc-workspace-brand"><strong>Blue Collar Crypto</strong><span>Administration</span></div>';
        echo '<nav class="bcc-workspace-nav" aria-label="BCC workspaces">';
        $activePages = [];
        foreach ($groups as $group) {
            $active = in_array($current, array_column($group['pages'], 'slug'), true);
            if ($active) {
                $activePages = $group['pages'];
            }
            printf('<a href="%s"%s>%s</a>', esc_url(self::pageUrl($group['pages'][0]['slug'])),
                $active ? ' class="is-current"' : '', esc_html($group['label']));
        }
        echo '</nav><details class="bcc-tool-switcher"><summary>All tools</summary><div class="bcc-tool-switcher__panel">';
        echo '<label class="bcc-tool-search" hidden>Find a tool<input type="search" placeholder="Search tools" autocomplete="off"></label><ul>';
        foreach ($groups as $group) {
            foreach ($group['pages'] as $page) {
                echo '<li>';
                self::renderLink($page, $current);
                printf('<small>%s</small></li>', esc_html($group['label']));
            }
        }
        echo '</ul><p class="bcc-tool-empty" role="status" hidden>No matching tools. Try another name.</p></div></details>';
        if ($activePages !== []) {
            echo '<nav class="bcc-workspace-pages" aria-label="Current BCC workspace">';
            foreach ($activePages as $page) {
                self::renderLink($page, $current);
            }
            echo '</nav>';
        }
        echo '</header>';
    }

    public static function registerLaunchpad(): void
    {
        if (self::navigation() !== []) {
            wp_add_dashboard_widget('bcc-workspace-launchpad', 'Blue Collar Crypto', [self::class, 'renderLaunchpad']);
        }
    }

    public static function renderLaunchpad(): void
    {
        echo '<div class="bcc-launchpad"><p>Open a workspace to manage communities, review moderation, or check the system.</p><div class="bcc-launchpad__grid">';
        foreach (self::navigation() as $group) {
            printf('<section class="bcc-launchpad__group"><h3>%s</h3><ul class="bcc-launchpad__links">', esc_html($group['label']));
            foreach ($group['pages'] as $page) {
                echo '<li>';
                self::renderLink($page, '');
                echo '</li>';
            }
            echo '</ul></section>';
        }
        echo '</div></div>';
    }

    private static function currentPage(): string
    {
        $raw = $_GET['page'] ?? '';
        return is_string($raw) ? sanitize_key(wp_unslash($raw)) : '';
    }

    private static function visibleSlug(string $slug): bool
    {
        return preg_match('/^bcc-[a-z0-9-]+$/D', $slug) === 1 && !AdminMenu::isHidden($slug);
    }

    private static function pageUrl(string $slug): string
    {
        return admin_url('admin.php?page=' . rawurlencode($slug));
    }

    /** @param array{slug: string, label: string} $page */
    private static function renderLink(array $page, string $current): void
    {
        printf('<a href="%s"%s>%s</a>', esc_url(self::pageUrl($page['slug'])),
            $page['slug'] === $current ? ' aria-current="page"' : '', esc_html($page['label']));
    }

    private static function assetVersion(string $path): string
    {
        $modified = is_file($path) ? filemtime($path) : false;
        return $modified !== false ? (string) $modified
            : (defined('BCC_CORE_VERSION') ? (string) constant('BCC_CORE_VERSION') : '1');
    }
}
