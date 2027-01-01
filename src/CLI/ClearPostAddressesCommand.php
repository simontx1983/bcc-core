<?php
/**
 * `wp bcc-core clear-post-addresses` — the rule is that a post, comment or
 * private message carries no network address (see PeepSoStoredAddress). This
 * counts the rows where the column is not empty, and empties it.
 *
 * ⚠ THERE IS NO WAY BACK: the command keeps no copy of what it clears. Only a
 * database backup from before the run still has it.
 *
 * THIS IS ITS ONLY ENTRY POINT: no REST route, cron hook, migration or admin
 * handler reaches it, and a deploy runs nothing.
 *
 *     # Count only: one number, never an address or an id.
 *     wp bcc-core clear-post-addresses
 *
 *     # Apply: needs the token the count printed (it is bound to BCC_ENV).
 *     wp bcc-core clear-post-addresses --apply --confirm=<token> [--limit=<n>]
 *
 * The flags, the environment name and the refusal rule are `clean-images`'s: one
 * set of rules for all of these commands.
 *
 * @package BCC\Core\CLI
 */

declare(strict_types=1);

namespace BCC\Core\CLI;

use BCC\Core\Log\Logger;
use BCC\Core\Repositories\PeepSoStoredAddressRepository;

if (!defined('ABSPATH')) {
    exit;
}

final class ClearPostAddressesCommand
{
    /** Rows per UPDATE: short enough that nobody who posts meanwhile has to wait. */
    public const BATCH = 1000;

    /**
     * Empty the network address column of posts, comments and messages.
     *
     * There is no way back: no copy is kept.
     *
     * ## OPTIONS
     *
     * [--apply]
     * : Do the work. Without it nothing is written and only the count is printed.
     *
     * [--confirm=<token>]
     * : The token the count printed. Required with --apply.
     *
     * [--limit=<n>]
     * : Stop after n rows have been cleared.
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

        $env   = CleanStoredImagesCommand::environment();
        $token = self::token($env);
        if ($parsed['apply']) {
            $refusal = CleanStoredImagesCommand::applyRefusal($env, $parsed['confirm'], $token);
            if ($refusal !== null) {
                self::fail($refusal, CleanStoredImagesCommand::EXIT_INVALID_ARGS);
            }
        }

        \WP_CLI::log(sprintf('Environment: %s', $env));
        $before = PeepSoStoredAddressRepository::count();
        if ($before === null) {
            self::fail('The rows could not be counted. Nothing was changed.', CleanStoredImagesCommand::EXIT_FAILED);
        }
        \WP_CLI::log(sprintf('Rows with an address: %d', $before));

        if (!$parsed['apply']) {
            \WP_CLI::log('');
            \WP_CLI::log('COUNT ONLY — nothing was written.');
            if ($env === 'unknown') {
                \WP_CLI::log('BCC_ENV does not name this environment, so --apply would be refused here.');
            } else {
                \WP_CLI::log('There is no way back after --apply: no copy is kept.');
                \WP_CLI::log(sprintf('To apply: wp bcc-core clear-post-addresses --apply --confirm=%s [--limit=<n>]', $token));
            }
            \WP_CLI::success('Counted.');

            return;
        }

        // Written BEFORE the work, so a run that is killed still leaves a trace.
        Logger::info('[bcc-core] clear-post-addresses starting', ['environment' => $env, 'limit' => $parsed['limit'], 'rows' => $before]);
        $result = self::run($parsed['limit']);
        $left   = PeepSoStoredAddressRepository::count();
        Logger::info('[bcc-core] clear-post-addresses ended', ['cleared' => $result['cleared'], 'failed' => $result['failed'], 'left' => $left]);

        \WP_CLI::log(sprintf('Cleared: %d', $result['cleared']));
        if ($left !== null) {
            \WP_CLI::log(sprintf('Rows with an address now: %d', $left));
        }
        if ($result['failed']) {
            self::fail('Stopped on a database error. Rows already cleared stay cleared; a re-run continues.', CleanStoredImagesCommand::EXIT_FAILED);
        }
        if ($left === null) {
            self::fail('The rows could not be counted afterwards. Run the count again.', CleanStoredImagesCommand::EXIT_FAILED);
        }
        if ($left > 0 && $parsed['limit'] === 0) {
            self::fail('Some rows still have an address. A re-run continues.', CleanStoredImagesCommand::EXIT_FAILED);
        }
        \WP_CLI::success($left === 0 ? 'No row has an address any more.' : 'Stopped at the limit.');
    }

    /** @return array{cleared: int, failed: bool} */
    public static function run(int $limit, int $batch = self::BATCH): array
    {
        $cleared = 0;
        $after   = 0;
        while ($limit === 0 || $cleared < $limit) {
            $end = PeepSoStoredAddressRepository::endOfBatch($after, $limit === 0 ? $batch : min($batch, $limit - $cleared));
            if ($end === 0) {
                break;
            }
            $done = $end === null ? false : PeepSoStoredAddressRepository::clear($after, $end);
            if ($done === false) {
                return ['cleared' => $cleared, 'failed' => true];
            }
            $cleared += $done;
            $after    = (int) $end;
        }

        return ['cleared' => $cleared, 'failed' => false];
    }

    /** Bound to the environment, so a staging token cannot apply on production. */
    public static function token(string $env): string
    {
        return substr(hash('sha256', 'bcc-core clear-post-addresses|' . $env), 0, 16);
    }

    private static function fail(string $message, int $code): never
    {
        \WP_CLI::error($message, false);
        \WP_CLI::halt($code);
    }
}
