<?php
/**
 * Stubs for MemberFoldersTest: WordPress's get_userdata() and a wpdb that can report an error.
 *
 *   $GLOBALS['__bcc_mf_users']  array<int, true>  members that exist
 *   $GLOBALS['__bcc_mf_fail']   bool              the lookup fails: no member, and wpdb->last_error is set
 */

declare(strict_types=1);

if (!class_exists('wpdb')) {
    class wpdb
    {
        public string $last_error = '';
    }
}

if (!function_exists('get_userdata')) {
    function get_userdata($userId)
    {
        if (!empty($GLOBALS['__bcc_mf_fail'])) {
            $GLOBALS['wpdb']->last_error = 'simulated database failure';

            return false;
        }

        return isset($GLOBALS['__bcc_mf_users'][(int) $userId]) ? (object) ['ID' => (int) $userId] : false;
    }
}
