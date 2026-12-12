<?php

declare(strict_types=1);

// Clean subprocess: environment doubles precede Core's bootstrap. Provider
// classes below are required from the installed SDK, never copied into this repo.
namespace BCC\Core\DB {
    final class AdvisoryLock { public static function acquire(string $key, int $wait = 0): bool { return true; } public static function release(string $key): void {} }
}
namespace BCC\Core\Log {
    final class Logger { public static function error(string $message, array $context = []): void { $GLOBALS['sdk_errors'][] = $message; } }
}
namespace {
    error_reporting(E_ALL & ~E_DEPRECATED);
    define('ARRAY_A', 'ARRAY_A');
    final class SdkWorld
    {
        public static array $posts = [];
        public static array $firstInsert = [];
        public static array $meta = [];
        public static array $members = [];
        public static array $events = [];
        public static array $albums = [];
        public static array $hooks = [];
        public static bool $pinned = true;
        public static int $hookCount = 0;
        public static int $personalActivities = 0;
    }
    function get_current_user_id(): int { return 41; }
    function is_wp_error(mixed $value): bool { return $value instanceof \WP_Error; }
    function is_admin(): bool { return false; }
    function __(string $text, string $domain = ''): string { return $text; }
    function register_activation_hook(mixed ...$args): void {}
    function add_filter(string $hook, mixed $callback, int $priority = 10, int $accepted = 1): bool { SdkWorld::$hooks[$hook][$priority][] = [$callback, $accepted]; return true; }
    function add_action(string $hook, mixed $callback, int $priority = 10, int $accepted = 1): bool { return add_filter($hook, $callback, $priority, $accepted); }
    function apply_filters(string $hook, mixed $value, mixed ...$args): mixed
    {
        foreach (SdkWorld::$hooks[$hook] ?? [] as $callbacks) { foreach ($callbacks as [$callback, $accepted]) { $value = $callback(...array_slice([$value, ...$args], 0, $accepted)); } }
        return $value;
    }
    function do_action(string $hook, mixed ...$args): void
    {
        if ($hook === 'peepso_action_group_create') { ++SdkWorld::$hookCount; SdkWorld::$events[] = 'create_hook'; }
        foreach (SdkWorld::$hooks[$hook] ?? [] as $callbacks) { foreach ($callbacks as [$callback, $accepted]) { $callback(...array_slice($args, 0, $accepted)); } }
    }
    function sdk_write(): void
    {
        SdkWorld::$pinned = SdkWorld::$pinned && $_GET === [] && !isset($_POST['fixture_request']) && get_current_user_id() === 41;
    }
    function wp_insert_post(array $data, bool $error = false): int
    {
        sdk_write(); SdkWorld::$events[] = 'insert'; SdkWorld::$firstInsert = $data;
        SdkWorld::$posts[101] = $data + ['ID' => 101, 'post_name' => 'example-delegators', 'post_excerpt' => '', 'post_date_gmt' => '', 'post_modified_gmt' => ''];
        foreach ($data['meta_input'] ?? [] as $key => $value) { add_post_meta(101, $key, $value, true); }
        return 101;
    }
    function wp_update_post(array $data, bool $error = false): int
    {
        sdk_write(); SdkWorld::$events[] = ($data['post_status'] ?? '') === 'publish' ? 'publish' : 'update';
        $data = apply_filters('wp_insert_post_data', $data);
        SdkWorld::$posts[$data['ID']] = $data + SdkWorld::$posts[$data['ID']]; return $data['ID'];
    }
    function wp_delete_post(int $id, bool $force = false): object { sdk_write(); SdkWorld::$events[] = 'delete'; unset(SdkWorld::$posts[$id]); return (object) ['ID' => $id]; }
    function get_posts(array $args): array { $id = $args['include'][0] ?? 0; return isset(SdkWorld::$posts[$id]) ? [(object) SdkWorld::$posts[$id]] : []; }
    function get_post_meta(int $id, string $key, bool $single = false): mixed { return SdkWorld::$meta[$id][$key] ?? ''; }
    function add_post_meta(int $id, string $key, mixed $value, bool $unique = false): bool { sdk_write(); if ($unique && isset(SdkWorld::$meta[$id][$key])) { return false; } SdkWorld::$meta[$id][$key] = $value; return true; }
    function update_post_meta(int $id, string $key, mixed $value): bool { sdk_write(); SdkWorld::$meta[$id][$key] = $value; return true; }
    function wp_unique_post_slug(string $slug, mixed ...$args): string { return $slug; }
    function sanitize_title_with_dashes(string $name): string { return strtolower(str_replace(' ', '-', $name)); }
    final class PeepSo
    {
        public const ACCESS_PUBLIC = 10;
        public static function ready(string $version): bool { return false; }
        public static function get_option_new(string $key): bool { return false; }
        public static function get_option(string $key, mixed $default = false): mixed { return $default; }
        public static function is_admin(): bool { return false; }
        public static function get_peepso_dir(): string { return 'sdkfixture://storage/'; }
    }
    final class PeepSoUser { public const TABLE = 'peepso_users'; }
    final class PeepSoError { public function __construct(string $message) {} }
    final class PeepSoSharePhotos { public const MODULE_ID = 4; public const ALBUM_AVATARS = 1; public const ALBUM_COVERS = 2; public const ALBUM_STREAM = 3; }
    final class PeepSoPhotosAlbumModel
    {
        public const TABLE = 'peepso_photos_album';
        public function get_photo_album_id(mixed ...$args): false { return false; }
    }
    final class PeepSoPhotosModel { public const TABLE = 'peepso_photos'; }
    final class PeepSoActivity
    {
        public static function get_instance(): self { return new self(); }
        public function add_post(mixed ...$args): never { ++SdkWorld::$personalActivities; throw new \LogicException('A fresh group must not create an upgrade activity.'); }
    }
    // Directory probes succeed without creating files; image-file probes fail,
    // so the native fresh-group hook has no upgrade activity to publish.
    final class SdkStorage
    {
        public mixed $context;
        public function url_stat(string $path, int $flags): array|false { return str_contains($path, '.jpg') ? false : ['mode' => 0040755]; }
    }
    stream_wrapper_register('sdkfixture', SdkStorage::class);
    final class SdkDatabase
    {
        public string $prefix = 'wp_';
        public string $posts = 'wp_posts';
        public string $postmeta = 'wp_postmeta';
        public string $last_error = '';
        public mixed $last_result = [];
        public int $insert_id = 0;
        private array $prepared = [];
        public function prepare(string $sql, mixed ...$args): string
        {
            if (count($args) === 1 && is_array($args[0])) { $args = $args[0]; }
            $token = 'prepared_' . count($this->prepared); $this->prepared[$token] = [$sql, $args]; return $token;
        }
        public function query(string $token): int
        {
            [$sql, $args] = $this->prepared[$token];
            $this->last_error = '';
            if (str_contains($sql, 'SELECT ID, post_author')) {
                $this->last_result = isset(SdkWorld::$posts[$args[0]]) ? [(object) SdkWorld::$posts[$args[0]]] : [];
            } elseif (str_contains($sql, 'SELECT gm_group_id, gm_user_id')) {
                $this->last_result = [];
                foreach (SdkWorld::$members[$args[0]] ?? [] as $id => $status) { $this->last_result[] = (object) ['gm_group_id' => $args[0], 'gm_user_id' => $id, 'gm_user_status' => $status]; }
            } elseif (str_contains($sql, 'AS strictest')) {
                $this->last_result = [(object) ['post_id' => 101, 'strictest' => SdkWorld::$meta[101]['peepso_group_privacy'] ?? 0]];
            } else { throw new \LogicException('Unexpected repository query.'); }
            return count($this->last_result);
        }
        public function get_row(string $token, string $format = ''): object|array|null
        {
            if (str_contains($token, 'SELECT COUNT')) { return ['members_count' => count(SdkWorld::$members[101] ?? [])]; }
            [$sql, $args] = $this->prepared[$token];
            if (!str_contains($sql, 'gm_group_id')) { throw new \LogicException('Unexpected native membership lookup.'); }
            $status = SdkWorld::$members[$args[0]][$args[1]] ?? null;
            return $status === null ? null : (object) ['gm_user_status' => $status, 'gm_joined' => '', 'gm_invited_by_id' => null, 'gm_accepted_by_id' => null];
        }
        public function insert(string $table, array $data, mixed ...$formats): int
        {
            sdk_write();
            if ($table === 'wp_peepso_group_members') { SdkWorld::$members[$data['gm_group_id']][$data['gm_user_id']] = $data['gm_user_status']; }
            elseif ($table === 'wp_peepso_photos_album') { SdkWorld::$albums[] = $data; }
            else { throw new \LogicException('Unexpected native insert.'); }
            $this->insert_id = 200 + count(SdkWorld::$albums); return 1;
        }
        public function update(string $table, array $data, array $where, mixed ...$formats): int
        {
            sdk_write();
            if ($table === 'wp_peepso_group_members') { SdkWorld::$members[$where['gm_group_id']][$where['gm_user_id']] = $data['gm_user_status']; }
            elseif ($table !== 'wp_peepso_photos') { throw new \LogicException('Unexpected native update.'); }
            return 1;
        }
        public function delete(string $table, array $where): int { sdk_write(); unset(SdkWorld::$members[$where['gm_group_id']][$where['gm_user_id']]); return 1; }
    }
    $sdkRoot = $argv[1];
    $coreRoot = $argv[2];
    require $coreRoot . '/tests/bootstrap.php';
    $GLOBALS['wpdb'] = new SdkDatabase();
    require $sdkRoot . '/peepso-groups/groups.php';
    foreach (['groupprivacy', 'groupusers', 'groupuser', 'group'] as $model) { require $sdkRoot . '/peepso-groups/classes/models/' . $model . '.php'; }
    // Exercise the installed album-hook method with its normal fresh-group
    // album definitions. Full plugin init and unrelated services are not booted.
    $plugin = PeepSoGroupsPlugin::get_instance();
    $albums = new \ReflectionProperty($plugin, 'photo_group_system_album');
    $albums->setValue($plugin, array_map(static fn(int $suffix): array => ['is_system' => (int) ('8' . $suffix), 'albumname_acc' => 10, 'albumname' => 'Example album'], [1, 2, 3]));
    add_action('peepso_action_group_create', [$plugin, 'action_setup_group_album']);
    if (($argv[3] ?? '') === 'publication-privacy-change') {
        add_filter('wp_insert_post_data', static function (array $data): array {
            if (($data['post_status'] ?? '') === 'publish') { update_post_meta($data['ID'], 'peepso_group_privacy', 0); }
            return $data;
        });
    }
    if (($argv[3] ?? '') === 'slug-reload-owner-change') {
        add_filter('wp_insert_post_data', static function (array $data): array {
            // Publication leaves an empty slug, invoking the installed
            // constructor's canonical slug repair on its published reload.
            if (($data['post_status'] ?? '') === 'publish') { $data['post_name'] = ''; }
            elseif (isset($data['post_name']) && (SdkWorld::$posts[$data['ID']]['post_status'] ?? '') === 'publish') { $data['post_author'] = 71; }
            return $data;
        });
    }
    $_GET = $_POST = $_REQUEST = ['fixture_request' => 'present'];
    $before = [$_GET, $_POST, $_REQUEST];
    $result = \BCC\Core\PeepSo\PeepSoGroupWriter::createClosedGroupForOwner(41, 51, 'Example delegators', 'Example description', static function (int $id): bool {
        SdkWorld::$events[] = 'configure'; return (SdkWorld::$posts[$id]['post_status'] ?? '') === 'draft';
    });
    echo json_encode([
        'result' => $result, 'first_insert' => SdkWorld::$firstInsert,
        'final_post' => SdkWorld::$posts[101], 'members' => SdkWorld::$members[101] ?? [], 'actor' => get_current_user_id(),
        'create_hook_count' => SdkWorld::$hookCount, 'pinned_during_writes' => SdkWorld::$pinned,
        'request_restored' => $before === [$_GET, $_POST, $_REQUEST],
        'configured_before_publication' => array_search('configure', SdkWorld::$events, true) < array_search('publish', SdkWorld::$events, true),
        'member_count' => SdkWorld::$meta[101]['peepso_group_members_count'] ?? null, 'albums' => SdkWorld::$albums,
        'personal_activities' => SdkWorld::$personalActivities,
        'deletion_count' => count(array_filter(SdkWorld::$events, static fn(string $event): bool => $event === 'delete')),
        'native_methods' => ['PeepSoGroup', 'PeepSoGroupUser', 'PeepSoGroupUsers', 'PeepSoGroupsPlugin::action_setup_group_album'],
    ], JSON_THROW_ON_ERROR);
}
