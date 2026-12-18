<?php
/**
 * PeepSoCatalogueGate — keeps PeepSo's hourly product-catalogue fetch out
 * of front-end, REST, cron and CLI requests.
 *
 * ── WHY ────────────────────────────────────────────────────────────────
 * On `init` (priority -1), whenever its one-hour "peepso_plugins" cache is
 * empty, PeepSo fetches https://peepso.com/products.json with a blocking
 * wp_remote_get() and a 10-second timeout, inside whichever request runs
 * first. There is no lock, so every request that starts before that fetch
 * finishes makes the same call: at each hourly expiry, the requests in
 * flight can each stall for up to the timeout while holding a PHP worker
 * and a database connection. The call also sends the WordPress, PHP and
 * locale versions to the vendor.
 *
 * Nothing in PeepSo or its add-ons reads the cached catalogue. The add-ons
 * and licence screens fetch their own data through a different endpoint
 * (PeepSoCom_Connect), which this gate does not touch.
 *
 * ── WHAT IT DOES ───────────────────────────────────────────────────────
 * Outside wp-admin, the one exact request is answered locally with an
 * empty catalogue. PeepSo caches that answer for an hour, as it would a
 * real one, so the gate costs PeepSo's own cache read per request and one
 * cache write per hour, with no network call. Inside wp-admin (admin-ajax
 * included) the request goes to peepso.com unchanged, so the real fetch
 * still happens whenever an admin page is the first request after expiry.
 *
 * Registered at plugin load in bcc-core.php, before PeepSo's `init`.
 *
 * @package BCC\Core\PeepSo
 */

declare(strict_types=1);

namespace BCC\Core\PeepSo;

if (!defined('ABSPATH')) {
    exit;
}

final class PeepSoCatalogueGate
{
    private const HOST = 'peepso.com';
    private const PATH = '/products.json';

    /**
     * An empty JSON object. PeepSo caches json_decode() of the body and
     * tests the cache with `NULL == $cached`. An empty object passes that
     * test; "[]" and "null" both compare equal to NULL, so PeepSo would
     * come back here, and write its cache, on every request.
     */
    private const EMPTY_CATALOGUE = '{}';

    /**
     * `pre_http_request` handler: answer PeepSo's catalogue GET locally
     * outside wp-admin. Every other request, and any earlier preemption,
     * is returned untouched.
     *
     * @param array<string, mixed> $args Parsed WordPress HTTP arguments.
     */
    public static function answerOutsideAdmin(mixed $preempt, array $args, string $url): mixed
    {
        if ($preempt !== false || !self::isCatalogueRequest($args, $url) || is_admin()) {
            return $preempt;
        }

        return [
            'headers'  => [],
            'body'     => self::EMPTY_CATALOGUE,
            'response' => ['code' => 200, 'message' => 'OK'],
            'cookies'  => [],
            'filename' => null,
        ];
    }

    /**
     * Exactly `GET https://peepso.com/products.json`, with any query
     * string (PeepSo appends its version details there). The host is
     * compared case-insensitively; a port or user info means it is not
     * PeepSo's request.
     *
     * @param array<string, mixed> $args
     */
    private static function isCatalogueRequest(array $args, string $url): bool
    {
        if (($args['method'] ?? '') !== 'GET') {
            return false;
        }

        $parts = wp_parse_url($url);
        if (!is_array($parts) || isset($parts['port']) || isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }

        $scheme = isset($parts['scheme']) && is_string($parts['scheme']) ? strtolower($parts['scheme']) : '';
        $host   = isset($parts['host'])   && is_string($parts['host'])   ? strtolower($parts['host'])   : '';
        $path   = isset($parts['path'])   && is_string($parts['path'])   ? $parts['path']               : '';

        return $scheme === 'https' && $host === self::HOST && $path === self::PATH;
    }
}
