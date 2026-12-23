<?php

declare(strict_types=1);

namespace BCC\Core\Tests\Stubs;

use BCC\Core\Repositories\PeepSoGroupRepository;

/**
 * `$wpdb` double for the one read GroupSyndicationGate::allows() makes: which
 * of these groups are published. Any other statement is a LogicException.
 *
 * `$status` is the posts table: group id => post_status; an id that is not in
 * it has no row. Installed by {@see install()}, which also forgets what the
 * request already read.
 */
final class GroupStatusWpdb
{
    public string $posts      = 'wp_posts';
    public string $postmeta   = 'wp_postmeta';
    public string $prefix     = 'wp_';
    public string $last_error = '';
    /** @var list<object> */
    public array $last_result = [];

    /** The read fails: query() false, `last_error` set. */
    public bool $fail = false;

    /** @var list<string> every read, rendered */
    public array $reads = [];

    /** @param array<int, string> $status */
    public function __construct(public array $status)
    {
    }

    /** @param array<int, string> $status */
    public static function install(array $status): self
    {
        (new \ReflectionProperty(PeepSoGroupRepository::class, 'publishedMemo'))->setValue(null, []);

        return $GLOBALS['wpdb'] = new self($status);
    }

    /** @param int|string ...$args */
    public function prepare(string $sql, ...$args): string
    {
        return vsprintf(str_replace('%s', "'%s'", $sql), $args);
    }

    public function query(string $sql): int|false
    {
        if (preg_match("/p\.post_type = 'peepso-group' AND p\.post_status = 'publish' AND p\.ID IN \(([\d,]+)\)/", $sql, $m) !== 1) {
            throw new \LogicException('GroupStatusWpdb answers only the published-groups read; got: ' . $sql);
        }
        $this->reads[] = $sql;
        if ($this->fail) {
            $this->last_error = 'simulated failure';

            return false;
        }
        $this->last_result = [];
        foreach (array_map('intval', explode(',', $m[1])) as $id) {
            if (($this->status[$id] ?? null) === 'publish') {
                $this->last_result[] = (object) [
                    'id' => (string) $id, 'post_name' => 'g' . $id, 'post_title' => 'Group ' . $id,
                    'post_type' => 'peepso-group', 'post_status' => 'publish',
                ];
            }
        }

        return count($this->last_result);
    }
}
