<?php
/**
 * `wp bcc-core clean-orphans` — remove the picture folders of members who no
 * longer exist (see MemberFolders for what is removed and what never is).
 *
 * THIS IS ITS ONLY ENTRY POINT besides the account-delete step: no REST route,
 * cron hook, migration or admin handler reaches it, and a deploy runs nothing.
 *
 *     # Counts only: never an id or a file name. A path is printed only when the
 *     # users folder could not be read: the one it looked for, on this console only.
 *     wp bcc-core clean-orphans
 *
 *     # Apply: needs the token the count printed (it is bound to BCC_ENV).
 *     wp bcc-core clean-orphans --apply --confirm=<token> [--limit=<n>]
 *
 * The flags, the environment name and the refusal rule are `clean-images`'s: one
 * set of rules for both commands, not a second copy.
 *
 * @package BCC\Core\CLI
 */

declare(strict_types=1);

namespace BCC\Core\CLI;

use BCC\Core\Media\MemberFolders;

if (!defined('ABSPATH')) {
    exit;
}

final class CleanOrphanedFoldersCommand
{
    /**
     * Remove the picture folders of members who no longer exist.
     *
     * ## OPTIONS
     *
     * [--apply]
     * : Do the work. Without it nothing is removed and only counts are printed.
     *
     * [--confirm=<token>]
     * : The token the count printed. Required with --apply.
     *
     * [--limit=<n>]
     * : Stop after n folders have been removed.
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
        $apply = $parsed['apply'];

        if ($apply) {
            $refusal = CleanStoredImagesCommand::applyRefusal($env, $parsed['confirm'], $token);
            if ($refusal !== null) {
                self::fail($refusal, CleanStoredImagesCommand::EXIT_INVALID_ARGS);
            }
        }

        \WP_CLI::log(sprintf('Environment: %s', $env));
        if ($apply && class_exists(\BCC\Core\Log\Logger::class)) {
            // Written BEFORE the work, so a run that is killed still leaves a trace.
            \BCC\Core\Log\Logger::info('[bcc-core] clean-orphans starting', ['environment' => $env, 'limit' => $parsed['limit']]);
        }
        $root   = MemberFolders::usersRoot();
        $report = MemberFolders::run($apply, $parsed['limit'], $root);

        foreach (self::lines($report, $apply) as $line) {
            \WP_CLI::log($line);
        }

        // Zero counts from a folder that was never read are not "nothing found": say so, and fail.
        if (MemberFolders::couldNotLook($report['stopped'])) {
            \WP_CLI::log(sprintf('Users folder looked for: %s', $root !== '' ? $root : '(none)'));
            if ($apply && class_exists(\BCC\Core\Log\Logger::class)) {
                \BCC\Core\Log\Logger::warning('[bcc-core] clean-orphans could not read the users folder', ['stopped' => $report['stopped']]);
            }
            self::fail('Nothing was counted or removed: ' . $report['stopped'] . '.', CleanStoredImagesCommand::EXIT_FAILED);
        }

        if (!$apply) {
            \WP_CLI::log('');
            \WP_CLI::log('COUNT ONLY — nothing was removed.');
            if ($env === 'unknown') {
                \WP_CLI::log('BCC_ENV does not name this environment, so --apply would be refused here.');
            } else {
                \WP_CLI::log(sprintf('To apply: wp bcc-core clean-orphans --apply --confirm=%s [--limit=<n>]', $token));
            }
            \WP_CLI::success('Counted.');

            return;
        }

        if (class_exists(\BCC\Core\Log\Logger::class)) {
            \BCC\Core\Log\Logger::info('[bcc-core] clean-orphans applied', [
                'orphans' => $report['orphans'],
                'removed' => $report['removed'],
                'refused' => $report['refused'],
                'failed'  => $report['failed'],
                'stopped' => $report['stopped'],
            ]);
        }
        if ($report['stopped'] === MemberFolders::STOP_LOCKED) {
            self::fail('Nothing was removed: ' . $report['stopped'] . '.', CleanStoredImagesCommand::EXIT_FAILED);
        }
        if ($report['failed'] > 0) {
            self::fail('Some folders could not be removed. Folders already removed stay removed; a re-run continues.', CleanStoredImagesCommand::EXIT_FAILED);
        }
        \WP_CLI::success(sprintf('Removed %d folder(s).', $report['removed']));
    }

    /** Bound to the environment, so a staging token cannot apply on production. */
    public static function token(string $env): string
    {
        return substr(hash('sha256', 'bcc-core clean-orphans|' . $env), 0, 16);
    }

    /**
     * The counts as lines. No id, no file name, no path. A run that never looked inside the users
     * folder gets one line saying why, not a row of zeros that reads as "nothing found".
     *
     * @param array{folders: int, kept: int, other: int, links: int, orphans: int, files: int, bytes: int, refused: int, removed: int, failed: int, stopped: string} $report
     * @return list<string>
     */
    public static function lines(array $report, bool $apply): array
    {
        if (MemberFolders::couldNotLook($report['stopped'])) {
            return ['Not counted: ' . $report['stopped'] . '.'];
        }

        $lines   = [];
        $lines[] = sprintf('Member folders found: %d. Their member still exists: %d.', $report['folders'], $report['kept']);
        $lines[] = sprintf('Folders whose member is gone: %d (%d file(s), %s bytes).', $report['orphans'], $report['files'], number_format($report['bytes']));
        if ($report['other'] > 0) {
            $lines[] = sprintf('Other entries, never touched: %d', $report['other']);
        }
        if ($report['links'] > 0) {
            $lines[] = sprintf('Links skipped, never followed: %d', $report['links']);
        }
        if ($report['refused'] > 0) {
            $lines[] = sprintf('Folders left whole because they hold a link or an odd entry, or are too large: %d', $report['refused']);
        }
        if ($report['stopped'] !== '') {
            $lines[] = 'Stopped early: ' . $report['stopped'] . '.';
        }
        if ($apply) {
            $lines[] = sprintf('Removed: %d', $report['removed']);
            if ($report['failed'] > 0) {
                $lines[] = sprintf('Could not be removed: %d', $report['failed']);
            }
        }

        return $lines;
    }

    private static function fail(string $message, int $code): never
    {
        \WP_CLI::error($message, false);
        \WP_CLI::halt($code);
    }
}
