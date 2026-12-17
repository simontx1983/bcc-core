<?php
/**
 * `wp bcc-core clean-images` — remove camera and location data from pictures
 * stored before uploads were cleaned (see StoredImageCleaner for what is done
 * to each file and what is never done).
 *
 * THIS IS ITS ONLY ENTRY POINT: no REST route, cron hook, migration or admin
 * handler reaches it, and a deploy runs nothing.
 *
 *     # Counts only: per directory pattern and kind, never a file name or id.
 *     wp bcc-core clean-images
 *
 *     # Apply: needs the token the count printed (it is bound to BCC_ENV).
 *     wp bcc-core clean-images --apply --confirm=<token> [--limit=<n>]
 *
 * @package BCC\Core\CLI
 */

declare(strict_types=1);

namespace BCC\Core\CLI;

use BCC\Core\Media\StoredImageCleaner;

if (!defined('ABSPATH')) {
    exit;
}

final class CleanStoredImagesCommand
{
    public const EXIT_INVALID_ARGS = 2;
    public const EXIT_FAILED       = 3;

    private const ALLOWED_FLAGS = ['apply', 'confirm', 'limit'];

    /**
     * Remove camera and location data from stored pictures.
     *
     * ## OPTIONS
     *
     * [--apply]
     * : Do the work. Without it nothing is written and only counts are printed.
     *
     * [--confirm=<token>]
     * : The token the count printed. Required with --apply.
     *
     * [--limit=<n>]
     * : Stop after n files have been changed.
     *
     * @param list<string>         $args
     * @param array<string, mixed> $assoc
     */
    public function __invoke(array $args, array $assoc): void
    {
        $parsed = self::parse($args, $assoc);
        if (!$parsed['ok']) {
            self::fail($parsed['error'], self::EXIT_INVALID_ARGS);
        }

        $env   = self::environment();
        $token = self::token($env);
        $apply = $parsed['apply'];

        if ($apply) {
            if ($parsed['confirm'] !== $token) {
                self::fail('--apply needs --confirm=<token> from a count run on this environment.', self::EXIT_INVALID_ARGS);
            }
            if (!StoredImageCleaner::canComparePixels()) {
                self::fail('Neither GD nor Imagick is available, so the pixels cannot be compared. Nothing was changed.', self::EXIT_FAILED);
            }
        }

        \WP_CLI::log(sprintf('Environment: %s', $env));
        $report = StoredImageCleaner::run(WP_CONTENT_DIR, $apply, $parsed['limit']);

        foreach (self::lines($report, $apply) as $line) {
            \WP_CLI::log($line);
        }

        if (!$apply) {
            \WP_CLI::log('');
            \WP_CLI::log('COUNT ONLY — nothing was written.');
            \WP_CLI::log(sprintf('To apply: wp bcc-core clean-images --apply --confirm=%s [--limit=<n>]', $token));
            \WP_CLI::success('Counted.');

            return;
        }

        if (class_exists(\BCC\Core\Log\Logger::class)) {
            \BCC\Core\Log\Logger::info('[bcc-core] clean-images applied', [
                'files'   => $report['files'],
                'changed' => $report['changed'],
                'stopped' => $report['stopped'],
            ]);
        }
        if ($report['stopped'] === 'a write failed') {
            self::fail('Stopped on the first write error. Files already changed stay changed; a re-run continues.', self::EXIT_FAILED);
        }
        \WP_CLI::success(sprintf('Changed %d file(s).', $report['changed']));
    }

    /**
     * @param list<string>         $args
     * @param array<string, mixed> $assoc
     * @return array{ok: true, apply: bool, confirm: string|null, limit: int}|array{ok: false, error: string}
     */
    public static function parse(array $args, array $assoc): array
    {
        if ($args !== []) {
            return ['ok' => false, 'error' => 'This command takes no positional arguments.'];
        }
        $unknown = array_values(array_diff(array_keys($assoc), self::ALLOWED_FLAGS));
        if ($unknown !== []) {
            return ['ok' => false, 'error' => 'Unknown flag(s): --' . implode(', --', array_map('strval', $unknown)) . '. Accepted: --apply, --confirm=<token>, --limit=<n>.'];
        }
        $apply = false;
        if (array_key_exists('apply', $assoc)) {
            if ($assoc['apply'] !== true) {
                return ['ok' => false, 'error' => '--apply must be the bare flag.'];
            }
            $apply = true;
        }
        $confirm = null;
        if (array_key_exists('confirm', $assoc)) {
            if (!is_string($assoc['confirm']) || $assoc['confirm'] === '') {
                return ['ok' => false, 'error' => '--confirm requires a value.'];
            }
            $confirm = $assoc['confirm'];
        }
        $limit = 0;
        if (array_key_exists('limit', $assoc)) {
            $raw = $assoc['limit'];
            if ((!is_string($raw) && !is_int($raw)) || preg_match('/^[1-9][0-9]{0,8}$/', (string) $raw) !== 1) {
                return ['ok' => false, 'error' => '--limit must be a whole number above zero.'];
            }
            $limit = (int) $raw;
        }

        return ['ok' => true, 'apply' => $apply, 'confirm' => $confirm, 'limit' => $limit];
    }

    /** Bound to the environment, so a staging token cannot apply on production. */
    public static function token(string $env): string
    {
        return substr(hash('sha256', 'bcc-core clean-images|' . $env), 0, 16);
    }

    public static function environment(): string
    {
        $env = defined('BCC_ENV') ? (string) constant('BCC_ENV') : 'unknown';

        return preg_replace('/[^a-z0-9_-]/i', '', $env) ?: 'unknown';
    }

    /**
     * The counts as lines: one per "directory pattern | kind", then totals. No file name, no id.
     *
     * @param array{rows: array<string, array<string, int>>, bytes: int, files: int, changed: int, stopped: string} $report
     * @return list<string>
     */
    public static function lines(array $report, bool $apply): array
    {
        $lines  = [];
        $totals = [];
        foreach ($report['rows'] as $row => $outcomes) {
            ksort($outcomes);
            $parts = [];
            foreach ($outcomes as $outcome => $count) {
                $parts[]            = $outcome . '=' . $count;
                $totals[$outcome]   = ($totals[$outcome] ?? 0) + $count;
            }
            $lines[] = $row . ': ' . implode(', ', $parts);
        }
        ksort($totals);
        $lines[] = '';
        $lines[] = sprintf('Pictures found: %d. Bytes in the member-made ones: %s.', $report['files'], number_format($report['bytes']));
        foreach ($totals as $outcome => $count) {
            $lines[] = sprintf('  %s: %d', $outcome, $count);
        }
        if ($report['stopped'] !== '') {
            $lines[] = 'Stopped early: ' . $report['stopped'] . '.';
        }
        if ($apply) {
            $lines[] = sprintf('Changed: %d', $report['changed']);
        }

        return $lines;
    }

    private static function fail(string $message, int $code): never
    {
        \WP_CLI::error($message, false);
        \WP_CLI::halt($code);
    }
}
