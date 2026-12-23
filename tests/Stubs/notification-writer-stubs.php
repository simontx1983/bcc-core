<?php
/**
 * Stubs for PeepSoNotificationWriterTextTest: PeepSo's bell table as a list of
 * messages. PeepSoNotifications does what PeepSo and WordPress's database layer
 * do together: PeepSo cuts the message after 200 BYTES, and wpdb::insert()
 * refuses a row whose text is not valid UTF-8. Subprocess-only.
 *
 *   $GLOBALS['__bcc_bells'] list<string> messages stored
 */

declare(strict_types=1);

final class PeepSoNotifications
{
    public static function get_instance(): self
    {
        return new self();
    }

    /** @return int|false */
    public function add_notification(int $from, int $to, string $msg, string $type, int $module, int $external = 0, int $act = 0)
    {
        $cut = substr($msg, 0, 200);
        if (!mb_check_encoding($cut, 'UTF-8')) {
            return false;
        }
        $GLOBALS['__bcc_bells'][] = $cut;
        $GLOBALS['wpdb']          = (object) ['insert_id' => 77];

        return 1;
    }
}

function get_user_meta(int $userId, string $key = '', bool $single = false): array
{
    return [];
}
