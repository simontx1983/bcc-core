<?php

/**
 * Request-context shims for PeepSoCatalogueGateTest.
 *
 * The gate reads the request context through is_admin(); this lets a test
 * set it per case. Loaded ONLY from inside #[RunTestsInSeparateProcesses]
 * subprocesses, so the main PHPUnit process never sees these globals.
 */

declare(strict_types=1);

namespace {

    if (!class_exists('BccTestRequestContext', false)) {
        /** Mutable stand-in for WordPress's WP_ADMIN request context. */
        final class BccTestRequestContext
        {
            public static bool $admin = false;
        }
    }

    if (!function_exists('is_admin')) {
        function is_admin(): bool
        {
            return \BccTestRequestContext::$admin;
        }
    }

    if (!function_exists('wp_parse_url')) {
        /** @return array<string, int|string>|string|int|false|null */
        function wp_parse_url(string $url, int $component = -1)
        {
            return parse_url($url, $component);
        }
    }
}
