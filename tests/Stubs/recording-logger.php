<?php

/**
 * A Logger that only records its lines in $GLOBALS['__bcc_log_lines'] as [level, message, context].
 * Loaded ONLY inside a test that runs in its own process, before the real class is autoloaded.
 */

declare(strict_types=1);

namespace BCC\Core\Log;

final class Logger
{
    /** @param array<string, mixed> $context */
    public static function info(string $message, array $context = []): void
    {
        $GLOBALS['__bcc_log_lines'][] = ['info', $message, $context];
    }

    /** @param array<string, mixed> $context */
    public static function warning(string $message, array $context = []): void
    {
        $GLOBALS['__bcc_log_lines'][] = ['warning', $message, $context];
    }

    /** @param array<string, mixed> $context */
    public static function error(string $message, array $context = []): void
    {
        $GLOBALS['__bcc_log_lines'][] = ['error', $message, $context];
    }
}
