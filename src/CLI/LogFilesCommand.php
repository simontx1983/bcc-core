<?php
/**
 * `wp bcc-core log-files` — our own log files are kept for a limited time (see
 * LogFileRetention). This counts what would go, and switches the clean-up on.
 *
 * ⚠ THERE IS NO WAY BACK for a deleted file: no copy is kept.
 *
 * THIS IS THE ONLY WAY TO SWITCH IT ON: no REST route, migration or admin
 * handler does it, and a deploy switches nothing.
 *
 *     # Count only: numbers and one date, never a file name or a line.
 *     wp bcc-core log-files
 *
 *     # Switch on: needs the token the count printed.
 *     wp bcc-core log-files --apply --confirm=<token>
 *
 * The flags, the environment name and the refusal rule are `clean-images`'s:
 * one set of rules for all of these commands.
 *
 * @package BCC\Core\CLI
 */

declare(strict_types=1);

namespace BCC\Core\CLI;

use BCC\Core\Log\LogFileRetention;
use BCC\Core\Log\Logger;

if (!defined('ABSPATH')) {
    exit;
}

final class LogFilesCommand
{
    /**
     * Count our own log files past their end date, and switch the clean-up on.
     *
     * ## OPTIONS
     *
     * [--apply]
     * : Switch the clean-up on. Without it nothing is changed and only the count is printed.
     *
     * [--confirm=<token>]
     * : The token the count printed. Required with --apply.
     *
     * @param list<string>         $args
     * @param array<string, mixed> $assoc
     */
    public function __invoke(array $args, array $assoc): void
    {
        $parsed = CleanStoredImagesCommand::parse($args, $assoc);
        if (!$parsed['ok']) {
            self::fail($parsed['error'], CleanStoredImagesCommand::EXIT_INVALID_ARGS);
        }
        if ($parsed['limit'] !== 0) {
            self::fail('This command has no --limit.', CleanStoredImagesCommand::EXIT_INVALID_ARGS);
        }

        $found = LogFileRetention::look();
        if ($found === null) {
            self::fail('The log folder could not be read. Nothing was changed.', CleanStoredImagesCommand::EXIT_FAILED);
        }

        $env = CleanStoredImagesCommand::environment();
        $on  = LogFileRetention::isOn();
        \WP_CLI::log(sprintf('Environment: %s', $env));
        \WP_CLI::log(sprintf('Clean-up: %s', $on ? 'on' : 'off'));
        \WP_CLI::log(sprintf('Log files put aside: %d, %s bytes together', $found['put_aside'], number_format($found['bytes'])));
        \WP_CLI::log(sprintf('The oldest was put aside on: %s', $found['oldest'] === null ? '-' : gmdate('Y-m-d', $found['oldest'])));
        \WP_CLI::log(sprintf('Past the end date of %d days: %d', LogFileRetention::DAYS, count($found['old'])));
        \WP_CLI::log(sprintf('Other files in the folder, never deleted: %d', $found['other']));

        $token = self::token($env, $found['old']);
        if (!$parsed['apply']) {
            \WP_CLI::log('');
            \WP_CLI::log('COUNT ONLY — nothing was changed.');
            if ($on) {
                \WP_CLI::log('To switch it off: wp option delete ' . LogFileRetention::SWITCH_OPTION);
            } elseif ($env === 'unknown') {
                \WP_CLI::log('BCC_ENV does not name this environment, so --apply would be refused here.');
            } else {
                \WP_CLI::log('Switched on, the next run deletes them within 30 minutes. There is no way back: no copy is kept.');
                \WP_CLI::log(sprintf('To switch it on: wp bcc-core log-files --apply --confirm=%s', $token));
            }
            \WP_CLI::success('Counted.');

            return;
        }

        $refusal = CleanStoredImagesCommand::applyRefusal($env, $parsed['confirm'], $token);
        if ($refusal !== null) {
            self::fail($refusal, CleanStoredImagesCommand::EXIT_INVALID_ARGS);
        }
        update_option(LogFileRetention::SWITCH_OPTION, '1', false);
        if (!LogFileRetention::isOn()) {
            self::fail('The switch could not be stored. Nothing was changed.', CleanStoredImagesCommand::EXIT_FAILED);
        }
        Logger::info('[bcc-core] the clean-up of log files was switched on', ['environment' => $env, 'past_end_date' => count($found['old'])]);
        \WP_CLI::success('Switched on. The next run deletes them within 30 minutes.');
    }

    /**
     * Bound to the environment and to exactly these files: once another file
     * is past its end date, the count has to be read again.
     *
     * @param list<string> $old
     */
    public static function token(string $env, array $old): string
    {
        sort($old);

        return substr(hash('sha256', 'bcc-core log-files|' . $env . '|' . implode(',', $old)), 0, 16);
    }

    private static function fail(string $message, int $code): never
    {
        \WP_CLI::error($message, false);
        \WP_CLI::halt($code);
    }
}
