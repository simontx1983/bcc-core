<?php

/**
 * The running-hook list for PeepSoStoredAddressTest. Loaded ONLY inside
 * #[RunTestsInSeparateProcesses] subprocesses.
 */

declare(strict_types=1);

namespace {

    if (!class_exists('BccTestRunningHooks', false)) {
        final class BccTestRunningHooks
        {
            /** @var list<string> */
            public static array $stack = [];
        }
    }

    if (!function_exists('doing_filter')) {
        /** WordPress's rule: true anywhere in the stack, not only for the innermost hook. */
        function doing_filter(?string $hook_name = null): bool
        {
            return $hook_name === null
                ? \BccTestRunningHooks::$stack !== []
                : in_array($hook_name, \BccTestRunningHooks::$stack, true);
        }
    }
}
