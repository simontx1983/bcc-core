<?php

namespace BCC\Core\Log;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Lightweight logger for the BCC ecosystem.
 *
 * Writes to `bcc-{secret}.log` in a `bcc-logs/` directory, with a
 * randomized filename so the log cannot be guessed via URL on servers
 * that ignore `.htaccess` (e.g., Nginx). Path resolution order:
 *   1. `BCC_LOG_DIR` constant override (wp-config.php)
 *   2. `dirname(ABSPATH) + '/bcc-logs'` — preferred, outside webroot
 *   3. `WP_CONTENT_DIR + '/bcc-logs'` — fallback when (2) is not writable
 *
 * The directory is hardened with `.htaccess` (Apache) and the
 * randomized filename + `index.php` silence file (Nginx). Logs rotate
 * at 5 MB. Falls back to `error_log()` if the file write fails.
 */
final class Logger
{
    /** @var string|null Resolved log file path (lazy-initialised on first write). */
    private static ?string $log_file = null;

    /** @var bool Whether the log path has been resolved. */
    private static bool $initialised = false;

    /**
     * @var bool Whether a log-directory protection failure has already been
     *           reported this request (F-606). One report per request, not
     *           one per file and not one per log line.
     */
    private static bool $protectionReported = false;

    /**
     * Log an informational message.
     *
     * @param array<string, mixed> $context
     */
    public static function info(string $message, array $context = []): void
    {
        self::write('INFO', $message, $context);
    }

    /**
     * Log an error message.
     *
     * @param array<string, mixed> $context
     */
    public static function error(string $message, array $context = []): void
    {
        self::write('ERROR', $message, $context);
    }

    /**
     * Log a warning message.
     *
     * @param array<string, mixed> $context
     */
    public static function warning(string $message, array $context = []): void
    {
        self::write('WARNING', $message, $context);
    }

    /**
     * Log a security-relevant audit event.
     *
     * @param array<string, mixed> $context
     */
    public static function audit(string $message, array $context = []): void
    {
        self::write('AUDIT', $message, $context);
    }

    // ── Internal ────────────────────────────────────────────────────────────

    private static function ensureInit(): void
    {
        if (self::$initialised) {
            return;
        }

        self::$initialised = true;

        // Prefer a log directory OUTSIDE the web root for security.
        // ABSPATH is the WordPress root (inside webroot), so we go one
        // level above. Fallback to wp-content/bcc-logs if the parent
        // directory is not writable (shared hosting restrictions).
        $preferred_dir = dirname(ABSPATH) . '/bcc-logs';
        $fallback_dir  = WP_CONTENT_DIR . '/bcc-logs';

        // Allow override via constant in wp-config.php.
        if (defined('BCC_LOG_DIR')) {
            $log_dir = BCC_LOG_DIR;
        } elseif (is_writable(dirname(ABSPATH)) || is_dir($preferred_dir)) {
            $log_dir = $preferred_dir;
        } else {
            $log_dir = $fallback_dir;
        }

        if (!is_dir($log_dir)) {
            wp_mkdir_p($log_dir);
        }

        // Protect log directory from web access.
        // The .htaccess covers Apache; the <Files> directive with a wildcard
        // also blocks direct file access. Nginx ignores .htaccess, so we
        // additionally use a randomized filename to prevent URL guessing.
        //
        // F-606: the results are CHECKED. These files were written with an
        // unchecked @file_put_contents, so a read-only or full disk left the
        // directory unprotected and said nothing -- and the only report of
        // that would have been a log line written INTO the directory in
        // question.
        if (!self::writeProtection($log_dir)) {
            // The fail-safe is scoped by LOCATION, because an unwritable
            // .htaccess does not always mean exposure:
            //
            //   - inside the web root the deny rules ARE the protection (on
            //     Apache), so without them the log file is reachable over
            //     HTTP. Refuse: leave self::$log_file null and every write()
            //     degrades to error_log(), which it already does when the
            //     primary write fails. No new code path.
            //   - outside the web root the directory is not served at all,
            //     so the files are belt-and-braces. Report and keep logging.
            //
            // Deliberately NOT "never log when .htaccess fails": the
            // randomized filename above exists precisely because Nginx
            // IGNORES .htaccess, so on every Nginx host that write is already
            // decorative. Refusing there would disable logging for a whole
            // class of servers and buy nothing.
            if (self::isInsideWebRoot($log_dir)) {
                self::reportProtectionFailure(
                    'Log directory is inside the web root and its access-deny files could not be'
                    . ' written: ' . $log_dir . ' — NOT writing logs there; falling back to'
                    . ' error_log(). Check permissions and free space.'
                );

                return;
            }

            self::reportProtectionFailure(
                'Could not write the access-deny files in the log directory: ' . $log_dir
                . ' — it is outside the web root, so logging continues. Check permissions'
                . ' and free space.'
            );
        }

        // Use a randomized log filename so the file cannot be guessed on
        // servers where .htaccess is ignored (e.g., Nginx). The random
        // suffix is generated once and stored as a wp_option so it persists
        // across requests but is not predictable.
        $optionKey   = 'bcc_log_file_secret';
        $logSecret   = get_option($optionKey);
        if (!is_string($logSecret) || strlen($logSecret) < 32) {
            $logSecret = bin2hex(random_bytes(16));
            update_option($optionKey, $logSecret, false);
        }

        self::$log_file = $log_dir . '/bcc-' . $logSecret . '.log';
    }

    /**
     * Write both access-deny files, and say whether the directory ended up
     * protected (F-606).
     *
     * A file that is ALREADY there counts as protected: this runs on every
     * request and must not rewrite them.
     *
     * @return bool true when both files are present and complete
     */
    private static function writeProtection(string $log_dir): bool
    {
        $htaccess = self::putProtectionFile($log_dir . '/.htaccess', implode("\n", [
            '# Deny all access to this directory',
            '<IfModule mod_authz_core.c>',
            'Require all denied',
            '</IfModule>',
            '<IfModule !mod_authz_core.c>',
            'Order deny,allow',
            'Deny from all',
            '</IfModule>',
            '# Block direct file access as well',
            '<Files "*">',
            '<IfModule mod_authz_core.c>',
            'Require all denied',
            '</IfModule>',
            '<IfModule !mod_authz_core.c>',
            'Order deny,allow',
            'Deny from all',
            '</IfModule>',
            '</Files>',
            '',
        ]));

        // Prevents directory listing and direct access on non-Apache servers.
        $index = self::putProtectionFile(
            $log_dir . '/index.php',
            "<?php\n// Silence is golden.\n"
        );

        return $htaccess && $index;
    }

    /**
     * Write one protective file, and report whether it is now complete.
     *
     * ⚠ A SHORT WRITE IS A FAILURE. `file_put_contents()` returns the number
     * of BYTES written, so a disk that fills mid-write returns a positive
     * integer — truthy, and not `false`. A truncated `<IfModule>` block denies
     * nothing, so "wrote something" is not good enough here; the byte count
     * has to match.
     *
     * ⚠⚠ AND THE RULE HAS TO HOLD BEYOND THE REQUEST THAT WROTE. Two ways it
     * did not, both fixed here:
     *
     *   - a short write left the partial file on disk, and the old
     *     `file_exists()` guard then read it as protection from the next
     *     request on. Since the failure is reported once per request, it
     *     would have been reported once and then forgotten, with a truncated
     *     deny block standing in for a real one. So a file this method
     *     cannot finish is never left PARTIAL: one it created is removed,
     *     one that was already there is put back to empty, and either way
     *     the next request retries. See the paragraph below for why those
     *     two are not the same thing.
     *   - a ZERO-BYTE file was accepted as present, whoever left it. An
     *     empty `.htaccess` denies nothing, so "present" now means
     *     non-empty.
     *
     * An operator's own non-empty file is still respected and never
     * rewritten.
     *
     * ⚠⚠ AND IT UNDOES ONLY WHAT THIS CALL DID. An earlier version removed
     * any file it could not finish, on the reasoning that such a file was
     * absent or empty to begin with and so could not be an operator's. That
     * is true of `.htaccess`, where empty denies nothing — and FALSE of
     * `index.php`, where an EMPTY file is working protection: it is what
     * stops directory listing on a server that ignores `.htaccess`, which
     * is the whole job this method gives it. An empty index file is a
     * common hardening pattern, so it is likely to be there already.
     *
     * Removing it made the directory worse than before the call, and
     * deleting needs write access to the DIRECTORY, not to the file — so a
     * protection file that PHP cannot write, in a directory PHP can write,
     * was removed rather than left alone. Each branch now reverses only its
     * own effect:
     *
     *   - a file that was already there (and empty) is put BACK TO EMPTY,
     *     never removed. Truncating to zero needs no free space, so this
     *     also works for the disk-full case, and on a file PHP cannot write
     *     the truncation fails too and the file is left untouched;
     *   - a file this call CREATED is removed, and `fopen($path, 'xb')`
     *     makes that provable: the create fails outright if anything
     *     appeared in the gap after the check, so this branch can only ever
     *     remove a file it made itself.
     *
     * Rationale: the #199 security review's L1 (private tracker).
     */
    private static function putProtectionFile(string $path, string $body): bool
    {
        $existed = file_exists($path);
        if ($existed && (int) @filesize($path) > 0) {
            return true;
        }

        if ($existed) {
            $written = @file_put_contents($path, $body);
            if ($written === strlen($body)) {
                return true;
            }

            // Back to the empty file we found, not to no file at all.
            @file_put_contents($path, '');

            return false;
        }

        // 'xb' — create or fail. Never truncate something that appeared in
        // the gap between the check above and this line.
        $handle = @fopen($path, 'xb');
        if ($handle === false) {
            return false;
        }

        $written = @fwrite($handle, $body);
        @fclose($handle);
        if ($written === strlen($body)) {
            return true;
        }

        // Safe to remove: 'xb' proves this call created it.
        @unlink($path);

        return false;
    }

    /**
     * Is this directory inside the web root, where the deny files are the
     * only thing keeping the log off the open internet?
     *
     * ⚠ Fails SAFE: when ABSPATH is unavailable we cannot tell, and the
     * answer that protects the member is "assume it is exposed".
     *
     * The test is against ABSPATH rather than an assumption about
     * `WP_CONTENT_DIR`, because wp-content can itself be relocated outside
     * the web root, and `BCC_LOG_DIR` can point anywhere at all.
     */
    private static function isInsideWebRoot(string $log_dir): bool
    {
        $root = defined('ABSPATH') ? (string) ABSPATH : '';
        if ($root === '') {
            return true;
        }

        $dir  = self::normalisePath($log_dir);
        $root = self::normalisePath($root);
        if ($dir === '' || $root === '') {
            return true;
        }

        return $dir === $root || strpos($dir, $root . '/') === 0;
    }

    /**
     * Comparable form of a filesystem path: resolved where possible, forward
     * slashes, no trailing separator.
     *
     * `realpath()` is attempted first so `/a/b/../logs` and a symlinked root
     * compare correctly, and it is only a hint — an unresolvable path (the
     * directory may not exist yet) keeps its literal form.
     */
    private static function normalisePath(string $path): string
    {
        // realpath() answers string|false, and never the empty string, so
        // `!== false` is the whole test.
        $real = @realpath($path);
        if ($real !== false) {
            $path = $real;
        }

        return rtrim(str_replace('\\', '/', $path), '/');
    }

    /**
     * Report a protection failure ONCE per request, through a channel that
     * cannot recurse.
     *
     * ⚠⚠ This must not go through this class. The failure being reported is
     * "the log directory may be readable over HTTP", so writing it to the log
     * FILE would put the report inside the directory it is warning about —
     * and if the directory is unwritable the report vanishes too.
     *
     * `trigger_error()` + `error_log()` is the pair {@see write()} already
     * falls back to when the primary write fails, so this adds no new channel.
     */
    private static function reportProtectionFailure(string $message): void
    {
        if (self::$protectionReported) {
            return;
        }
        self::$protectionReported = true;

        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_trigger_error
        trigger_error('[BCC Logger] ' . $message, E_USER_WARNING);
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
        error_log('[BCC Logger] ' . $message);
    }

    /** The file this site logs to; null when nothing can be written there. */
    public static function activeFile(): ?string
    {
        self::ensureInit();

        return self::$log_file;
    }

    /** Put the log file aside now, whatever its size. An empty one stays. */
    public static function putAside(): void
    {
        $file = self::activeFile();
        if ($file !== null) {
            clearstatcache(true, $file);
            self::rotate($file, 0);
        }
    }

    /**
     * Put the log file aside when it is larger than $bytes: the next line
     * starts a new one. {@see LogFileRetention} reads the time in the name.
     *
     * Use flock to prevent concurrent workers from both rotating at the same
     * time (second rename would overwrite the first's backup).
     */
    private static function rotate(string $file, int $bytes): void
    {
        $lockFp = @fopen($file . '.lock', 'c');
        if (!$lockFp) {
            return;
        }
        if (flock($lockFp, LOCK_EX | LOCK_NB)) {
            $rotated = $file . '.' . gmdate('Ymd_His') . '.old';
            if (file_exists($file) && @filesize($file) > $bytes && !file_exists($rotated)) {
                @rename($file, $rotated);
            }
            flock($lockFp, LOCK_UN);
        }
        fclose($lockFp);
    }

    /**
     * @param array<string, mixed> $context
     */
    private static function write(string $level, string $message, array $context): void
    {
        self::ensureInit();

        // Phase 4c: stamp every line with the request-scoped correlation id so a
        // multi-step failure (REST → async → cron) and cross-tier issues can be
        // stitched together from the logs. Guarded so logging never depends on
        // RequestContext; an explicit request_id in $context always wins.
        if (!array_key_exists('request_id', $context) && class_exists(\BCC\Core\Http\RequestContext::class)) {
            $context = ['request_id' => \BCC\Core\Http\RequestContext::requestId()] + $context;
        }

        $timestamp = gmdate('Y-m-d H:i:s') . ' UTC';
        $entry     = sprintf('[%s] [%s] %s', $timestamp, $level, $message);

        if ($context) {
            $context = self::redactSensitive($context);
            $json    = wp_json_encode($context, JSON_UNESCAPED_SLASHES);
            if ($json === false) {
                // JSON encoding failed (circular ref, depth limit, invalid UTF-8).
                // Log the failure itself so context loss is visible.
                $entry .= ' {"_json_error":"' . json_last_error_msg() . '"}';
            } else {
                // Strip control characters (newlines, tabs, etc.) from JSON
                // to prevent log injection attacks that forge fake log entries.
                $entry .= ' ' . preg_replace('/[\x00-\x1F\x7F]/', '', $json);
            }
        }

        $entry .= PHP_EOL;

        $file = self::$log_file;
        if ($file) {
            // Rotate log file if it exceeds 5 MB.
            self::rotate($file, 5 * 1024 * 1024);

            if (@file_put_contents($file, $entry, FILE_APPEND | LOCK_EX) !== false) {
                return;
            }

            // Primary log write failed — alert via PHP error system so the
            // failure is visible in server error logs even if error_log() below
            // also fails. This prevents critical audit events from vanishing
            // silently (e.g., dispute resolutions, fraud detections).
            // Rate-limit the alert to once per request to avoid log storms.
            static $alertedThisRequest = false;
            if (!$alertedThisRequest) {
                $alertedThisRequest = true;
                // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_trigger_error
                trigger_error(
                    '[BCC Logger] Primary log file write failed: ' . self::$log_file
                    . ' — falling back to error_log(). Check disk space and permissions.',
                    E_USER_WARNING
                );
            }
        }

        // Fallback.
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
        error_log('[BCC] ' . $entry);
    }

    /**
     * Redact sensitive values from log context arrays.
     *
     * Wallet addresses: show first 6 + last 4 chars (e.g. "0x1234...abcd").
     * Secret-bearing keys (api keys, tokens, passwords, signatures, …):
     * fully redacted, matched by substring so prefixed names
     * (`helius_api_key`, `refresh_token`) are covered. Webhook keys too
     * (`webhook`, `webhook_url`, F-51) — a webhook URL carries its secret in
     * the path — except `webhook_host`, which is only the hostname. NB: only CONTEXT
     * values are scrubbed — never interpolate a secret into the message
     * string itself.
     *
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    private static function redactSensitive(array $context): array
    {
        foreach ($context as $key => &$value) {
            if (is_array($value)) {
                $value = self::redactSensitive($value);
                continue;
            }

            if (!is_string($value)) {
                continue;
            }

            $lowerKey = strtolower($key);

            // Full redaction for secret-bearing keys. Substring match:
            // over-redacting an innocent 'tokens_total' style key costs a
            // log detail; under-redacting costs a secret on disk.
            if (preg_match(
                '/api_?key|token|secret|password|passwd|signature|authorization|bearer|private_key|mnemonic|credential|webhook(?!_host)/',
                $lowerKey
            ) === 1) {
                $value = '***REDACTED***';
                continue;
            }

            // Wallet identifiers — FULL redaction, replaced by a keyed
            // fingerprint. See fingerprintAddress() for why this is not
            // the old first-6 + last-4 truncation.
            if (self::isWalletAddressKey($lowerKey)) {
                $value = self::fingerprintAddress($value);
            }
        }
        unset($value);

        return $context;
    }

    /**
     * Does this context key carry a member wallet address?
     *
     * Substring-matched on `wallet` / `address` so prefixed and suffixed
     * variants are covered by default — the previous exact-match list
     * (`address`, `wallet_address`, `walletaddress`) missed the key
     * `wallet`, which five call sites used, writing full addresses to
     * disk unredacted for the life of the logger.
     *
     * The exclusions are keys that contain "address" but are not member
     * wallets: `ip_address` (needed intact for abuse investigation) and
     * contract / collection / mint addresses (public on-chain
     * identifiers, and fingerprinting them would gut indexer debugging).
     */
    private static function isWalletAddressKey(string $lowerKey): bool
    {
        if (in_array($lowerKey, [
            'ip_address',
            'ip',
            'contract',
            'contract_address',
            'collection_address',
            'mint',
            'mint_address',
        ], true)) {
            return false;
        }

        if (str_contains($lowerKey, 'wallet') || str_contains($lowerKey, 'address')) {
            return true;
        }

        return in_array($lowerKey, ['addr', 'valoper', 'operator'], true);
    }

    /**
     * Replace a wallet address with a non-reversible, keyed fingerprint.
     *
     * The previous behaviour kept the first 6 and last 4 characters —
     * which IS the `address_short` form the privacy policy forbids, and
     * it was written next to `user_id` on audit lines, making the log a
     * ready-made member↔wallet table. For EVM, 10 retained hex chars is
     * ~40 bits: more than enough to confirm a candidate address.
     *
     * An HMAC keyed on the site salt keeps what logs actually need —
     * "these two lines refer to the same wallet" — while disclosing
     * nothing about which wallet it is. Reporting a privacy violation
     * must never itself commit one.
     *
     * Fails closed: with no salt available we emit a constant, not the
     * address.
     *
     * See docs/wallet-privacy-policy.md.
     *
     * The HMAC itself lives in {@see fingerprintValue()} so another kind of
     * identifier can reuse it without a second implementation of the same
     * idea (F-607). The wallet LABEL stays here, because a log reader must be
     * able to tell what kind of thing a fingerprint stands for.
     */
    private static function fingerprintAddress(string $value): string
    {
        if ($value === '') {
            return '';
        }

        return self::fingerprintValue($value, 'wallet_fp', '***WALLET_REDACTED***');
    }

    /**
     * A keyed, non-reversible fingerprint of ONE diagnostic IP address
     * (F-607).
     *
     * ⚠⚠ THIS IS NOT A GENERAL IP POLICY, AND MUST NOT BECOME ONE. Core
     * deliberately logs `ip` and `ip_address` INTACT — {@see
     * isWalletAddressKey()} excludes both, because abuse investigation needs
     * the real address. This exists for the trusted-proxy DIAGNOSTICS, where
     * the operator needs to know whether `REMOTE_ADDR` is allowlisted and
     * never which address it was, so there is nothing for the raw value to
     * do. Nothing else should call it without that argument holding.
     *
     * An absent address answers 'unknown', the same string those call sites
     * used before, so a missing `REMOTE_ADDR` still reads as missing rather
     * than as a fingerprint of the empty string.
     */
    public static function fingerprintIp(string $ip): string
    {
        if ($ip === '') {
            return 'unknown';
        }

        return self::fingerprintValue($ip, 'ip_fp', '***IP_REDACTED***');
    }

    /**
     * The shared keyed fingerprint: HMAC-SHA256 over the lowercased value,
     * salted with the site auth salt, truncated to 12 hex characters.
     *
     * Keeps the one property a log actually needs — "these two lines refer to
     * the same thing" — while disclosing nothing about which thing it is.
     *
     * ⚠ Fails CLOSED: with no salt available it returns $redacted, never the
     * value. An unkeyed hash of an IPv4 address is reversible by brute force
     * in seconds, so emitting one would be worse than useless.
     *
     * The $prefix is what makes a fingerprint legible, so every caller passes
     * one rather than sharing an anonymous namespace.
     */
    private static function fingerprintValue(string $value, string $prefix, string $redacted): string
    {
        $salt = function_exists('wp_salt') ? (string) wp_salt('auth') : '';
        if ($salt === '') {
            return $redacted;
        }

        return $prefix . ':' . substr(hash_hmac('sha256', strtolower($value), $salt), 0, 12);
    }
}