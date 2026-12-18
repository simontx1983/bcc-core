<?php
/**
 * Process-wide stubs for MemberFoldersTest: a PeepSo class, WordPress's get_option() and WP_CLI.
 *
 * ⚠ Require this ONLY from a test that runs in its own process. It defines a class named `PeepSo`
 * and the shared WordPress function `get_option()`; loaded in the main run they would leak into
 * every later suite (docs/ai/CONVENTIONS.md §10, traps 39 and 46).
 *
 * The PeepSo class follows the real code path (peepso/peepso.php), so a test cannot agree with a
 * bug the real class would not show. Under WP-CLI the real constructor returns early (:297), its
 * autoloader is never registered, `get_option()` (:4444) finds no PeepSoConfigSettings and answers
 * FALSE, and `get_peepso_dir()` (:5431) turns that into FALSE . DIRECTORY_SEPARATOR: a bare separator.
 * The multisite suffix is left out (the site is not multisite).
 *
 * No strict_types, like peepso.php: FALSE . DIRECTORY_SEPARATOR must behave as it does there.
 *
 *   $GLOBALS['__bcc_mf_options']        array<string, mixed>  wp_options, e.g. ['peepso_config' => ['site_peepso_dir' => '…']]
 *   $GLOBALS['__bcc_mf_peepso_booted']  bool                  PeepSo booted (a web request); false = WP-CLI
 *   $GLOBALS['__bcc_mf_peepso_filter']  string|null           what a `peepso_working_directory` filter returns; null = no filter
 *   $GLOBALS['__bcc_mf_cli']            array{log: list<string>, error: list<string>, success: list<string>}
 */

if (!function_exists('get_option')) {
    /** WordPress: get_option( string $option, mixed $default_value = false ): mixed */
    function get_option($option, $default_value = false)
    {
        $options = $GLOBALS['__bcc_mf_options'] ?? [];

        return array_key_exists($option, $options) ? $options[$option] : $default_value;
    }
}

if (!class_exists('PeepSo', false)) {
    class PeepSo
    {
        /** peepso.php:4444, with PeepSoConfigSettings::get_option() (classes/configsettings.php) inlined. */
        public static function get_option($name, $default = null, $check_length = false)
        {
            if (empty($GLOBALS['__bcc_mf_peepso_booted'])) {
                // NULL === self::$_config && !class_exists('PeepSoConfigSettings')
                return false;
            }
            $options = get_option('peepso_config');
            $value   = isset($options[$name]) ? $options[$name] : $default;

            if (true == $check_length && !strlen($value)) {
                return $default;
            }

            return $value;
        }

        /** peepso.php:5431, without the multisite suffix. */
        public static function get_peepso_dir()
        {
            static $peepso_dir;

            if (!isset($peepso_dir)) {
                $peepso_dir = self::get_option('site_peepso_dir', WP_CONTENT_DIR . DIRECTORY_SEPARATOR . 'peepso', true);
                $peepso_dir .= DIRECTORY_SEPARATOR;
            }
            // apply_filters('peepso_working_directory', $peepso_dir)
            $filtered = $GLOBALS['__bcc_mf_peepso_filter'] ?? null;

            return $filtered !== null ? $filtered : $peepso_dir;
        }
    }
}

if (!class_exists('WP_CLI', false)) {
    /** WP-CLI's output calls, recorded. halt() throws, because the real one ends the process. */
    class WP_CLI
    {
        public static function log($message)
        {
            $GLOBALS['__bcc_mf_cli']['log'][] = (string) $message;
        }

        public static function success($message)
        {
            $GLOBALS['__bcc_mf_cli']['success'][] = (string) $message;
        }

        public static function error($message, $exit = true)
        {
            $GLOBALS['__bcc_mf_cli']['error'][] = (string) $message;
            if ($exit) {
                self::halt(1);
            }
        }

        public static function halt($return_code)
        {
            throw new BccMfCliHalt((int) $return_code);
        }
    }

    final class BccMfCliHalt extends RuntimeException
    {
        public function __construct(public readonly int $exitCode)
        {
            parent::__construct('WP_CLI::halt(' . $exitCode . ')');
        }
    }
}
