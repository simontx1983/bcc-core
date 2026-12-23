<?php
/**
 * F-289: a recording double for bcc-core's Logger, for the Throttle tests
 * whose fail-closed denies log an error. The real Logger writes log files
 * and needs WordPress; this records the message in
 * $GLOBALS['__thr']['logged']. Load it before the first deny.
 *
 * ⚠⚠ IT CARRIES EVERY METHOD THROTTLE CALLS, not only the ones today's
 * cases reach. `ThrottleLastDenialTest` passes an explicit key, so it never
 * reaches the two fingerprinted proxy-diagnostic lines and CI stays green
 * with an incomplete double — until a test does reach them, and then the
 * failure is a fatal in the double rather than a readable assertion. The
 * equivalent double in `ThrottleTrustedProxyApiTest` broke exactly that way
 * when `fingerprintIp()` was added.
 *
 * ⚠ `class_exists(..., false)` is deliberate: the default autoloads, which
 * would load the REAL Logger and make this guard pass over itself.
 */

declare(strict_types=1);

namespace BCC\Core\Log;

if (!class_exists(__NAMESPACE__ . '\Logger', false)) {
    final class Logger
    {
        /** @param array<string, mixed> $context */
        public static function error(string $message, array $context = []): void
        {
            $GLOBALS['__thr']['logged'][] = $message;
        }

        /** @param array<string, mixed> $context */
        public static function warning(string $message, array $context = []): void
        {
            $GLOBALS['__thr']['logged'][]  = $message;
            $GLOBALS['__thr']['context'][] = $context;
        }

        /**
         * Mirrors the real method's CONTRACT, not its hash: an absent
         * address reads `unknown`, and anything else is replaced rather
         * than passed through, so a test cannot accidentally assert on a
         * raw address.
         */
        public static function fingerprintIp(string $ip): string
        {
            return $ip === '' ? 'unknown' : 'ip_fp:stub';
        }
    }
}
