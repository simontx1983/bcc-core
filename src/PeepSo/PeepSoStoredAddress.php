<?php
/**
 * PeepSoStoredAddress — posts, comments and private messages are stored without
 * the sender's network address.
 *
 * PeepSo asks one function for the address, PeepSo::get_ip_address(), and that
 * function has one filter. The answer here is an empty string, which PeepSo then
 * writes into `peepso_activities.act_ip` (a NOT NULL column whose default is '').
 * Nothing in PeepSo or in the BCC plugins reads that column.
 *
 * The one other user of the address is PeepSo's limit on failed sign-ins and
 * password resets. It runs only inside the WordPress hooks listed below, and
 * there the address goes through unchanged, so the limit counts as before.
 *
 * ⚠ This class never reads the address from anywhere itself, least of all from a
 * request header: PeepSo puts the value into SQL text. It returns the value it was
 * given, or an empty string, and nothing else.
 *
 * PeepSo keeps the first answer for the rest of the request. That is safe because
 * no request both signs a member in and stores a post, comment or message.
 *
 * Registered at plugin load in bcc-core.php.
 *
 * @package BCC\Core\PeepSo
 */

declare(strict_types=1);

namespace BCC\Core\PeepSo;

if (!defined('ABSPATH')) {
    exit;
}

final class PeepSoStoredAddress
{
    /** The hooks PeepSoBruteForce is bound to (peepso.php). */
    public const SIGN_IN_HOOKS = [
        'authenticate',
        'wp_login_failed',
        'wp_login_errors',
        'retrieve_password_key',
        'allow_password_reset',
    ];

    /** `peepso_get_ip_address` handler. */
    public static function keepForSignInOnly(mixed $address): mixed
    {
        foreach (self::SIGN_IN_HOOKS as $hook) {
            if (doing_filter($hook)) {
                return $address;
            }
        }

        return '';
    }
}
