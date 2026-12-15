<?php

declare(strict_types=1);

namespace BCC\Core\Admin;

function current_user_can(string $capability): bool
{
    return in_array($capability, $GLOBALS['theme_caps'] ?? [], true);
}

function apply_filters(string $hook, mixed $value): mixed
{
    return $GLOBALS['theme_filters'][$hook] ?? $value;
}

function sanitize_key(string $key): string
{
    return (string) preg_replace('/[^a-z0-9_\-]/', '', strtolower($key));
}

function wp_unslash(string $value): string { return stripslashes($value); }
function wp_strip_all_tags(string $value): string { return strip_tags($value); }
function esc_html(string $value): string { return htmlspecialchars($value, ENT_QUOTES, 'UTF-8'); }
function esc_attr(string $value): string { return esc_html($value); }
function esc_url(string $value): string { return esc_attr($value); }
function admin_url(string $path): string { return 'https://example.test/wp-admin/' . $path; }
function plugins_url(string $path, string $file): string { return 'https://example.test/bcc-core/' . $path; }

function wp_enqueue_style(string $handle, string $url, array $deps, string $version): void
{
    $GLOBALS['theme_styles'][] = compact('handle', 'url', 'deps', 'version');
}
function wp_enqueue_script(string $handle, string $url, array $deps, string $version, bool $footer): void
{
    $GLOBALS['theme_scripts'][] = compact('handle', 'url', 'deps', 'version', 'footer');
}
function wp_add_dashboard_widget(string $id, string $title, callable $callback): void
{
    $GLOBALS['theme_widgets'][] = compact('id', 'title', 'callback');
}
