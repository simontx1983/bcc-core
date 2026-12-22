<?php
/**
 * Stubs for PeepSoMemberEraserTest: the WordPress functions the eraser calls, on the test database.
 *
 *   $GLOBALS['__me_lookup_fails']  bool       the account lookup fails: no member, and last_error is set
 *   $GLOBALS['__me_undeletable']   list<int>  posts wp_delete_post() cannot delete
 *   $GLOBALS['__me_meta_fails']    bool       update_post_meta() writes nothing and answers false
 *   $GLOBALS['__me_seen']          array      post id => activity ids found when WordPress's hooks fired
 *   $GLOBALS['__me_cleaned']       list<int>  posts whose cache was dropped
 */

declare(strict_types=1);

require_once __DIR__ . '/pdo-wpdb.php';

// MemberFolders::isGone() trusts nothing but a real wpdb.
if (!class_exists('wpdb')) {
    class_alias(\BCC\Core\Tests\Stubs\PdoWpdb::class, 'wpdb');
}

function get_userdata(int $userId): object|false
{
    global $wpdb;
    if (!empty($GLOBALS['__me_lookup_fails'])) {
        $wpdb->last_error = 'simulated database failure';

        return false;
    }
    $wpdb->query($wpdb->prepare("SELECT ID FROM {$wpdb->users} WHERE ID = %d", $userId));

    return $wpdb->last_result[0] ?? false;
}

function wp_delete_post(int $postId, bool $force = false): bool
{
    global $wpdb;
    if (!$force || in_array($postId, $GLOBALS['__me_undeletable'], true)) {
        return false;
    }
    $wpdb->query($wpdb->prepare("SELECT act_id FROM {$wpdb->prefix}peepso_activities WHERE act_external_id = %d", $postId));
    $GLOBALS['__me_seen'][$postId] = array_map(static fn (object $row): int => (int) $row->act_id, $wpdb->last_result);
    // bcc-trust removes the picture files on before_delete_post, and their rows with them.
    $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->prefix}peepso_photos WHERE pho_post_id = %d", $postId));
    $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->postmeta} WHERE post_id = %d", $postId));
    $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->posts} WHERE ID = %d", $postId));

    return true;
}

function clean_post_cache(int $postId): void
{
    $GLOBALS['__me_cleaned'][] = $postId;
}

function get_post_meta(int $postId, string $key, bool $single = false): string
{
    global $wpdb;
    $wpdb->query($wpdb->prepare("SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s", $postId, $key));

    return (string) ($wpdb->last_result[0]->meta_value ?? '');
}

function update_post_meta(int $postId, string $key, mixed $value): bool
{
    global $wpdb;
    // As WordPress does: false for a failed write, and also when the value is already there.
    if (!empty($GLOBALS['__me_meta_fails']) || get_post_meta($postId, $key, true) === (string) $value) {
        return false;
    }
    $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s", $postId, $key));
    $wpdb->query($wpdb->prepare("INSERT INTO {$wpdb->postmeta} (post_id, meta_key, meta_value) VALUES (%d, %s, %s)", $postId, $key, (string) $value));

    return true;
}
