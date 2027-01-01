<?php

declare(strict_types=1);

namespace BCC\Core\Tests\Stubs;

use PDO;

/**
 * A `$wpdb` that EXECUTES on PDO (SQLite or MySQL), reads and writes: enough
 * of `prepare()` / `query()` / `last_result` / `last_error` / `insert_id`
 * for ProbesReads and PostMetaRepository's writer to run unmodified.
 *
 * - `query()` returns the row count for a SELECT and the affected rows for
 *   anything else, as wpdb does; an INSERT sets `insert_id`.
 * - `$log` keeps every statement, in order, so a test can see what was
 *   (and was not) sent.
 * - `$failOn`: a statement matching this regex fails as a driver error
 *   would (false, `last_error` set) without reaching the engine.
 * - `$refuse`: `query()` answers false before it starts, as wpdb does after
 *   a lost connection: no error is set and `last_result` keeps the rows of
 *   the query before.
 * - `$insertIdOverride`: report this `insert_id` after an INSERT instead of
 *   the engine's.
 * - `$beforeQuery`: called with each statement just before it runs (after
 *   `$failOn`); a test can suspend a Fiber there to interleave two callers.
 *
 * The per-file PdoWpdb copies in the post-meta, user-meta and group-privacy
 * read tests predate this one and read only.
 */
final class PdoWpdb
{
    public string $prefix;
    public string $posts;
    public string $postmeta;
    public string $users;
    public string $last_error = '';
    /** @var list<object> */
    public array $last_result = [];
    public int $insert_id = 0;
    /** @var list<string> */
    public array $log = [];
    public ?string $failOn = null;
    public bool $refuse = false;
    public ?int $insertIdOverride = null;
    /** @var (\Closure(string): void)|null */
    public ?\Closure $beforeQuery = null;

    public function __construct(private PDO $pdo, string $prefix)
    {
        $this->prefix   = $prefix;
        $this->posts    = $prefix . 'posts';
        $this->postmeta = $prefix . 'postmeta';
        $this->users    = $prefix . 'users';
    }

    public function esc_like(string $text): string
    {
        return addcslashes($text, '_%\\');
    }

    /** @param mixed ...$args */
    public function prepare(string $query, ...$args): string
    {
        $next = 0;

        return (string) preg_replace_callback(
            '/%%|%[ds]/',
            function (array $m) use (&$next, $args): string {
                if ($m[0] === '%%') {
                    return '%';
                }
                $value = $args[$next++] ?? '';

                return $m[0] === '%d' ? (string) (int) $value : $this->pdo->quote((string) $value);
            },
            $query
        );
    }

    /** @return ($output is 'ARRAY_A' ? list<array<string, mixed>> : list<object>) [] after a failure, as wpdb answers */
    public function get_results(string $sql, string $output = 'OBJECT'): array
    {
        $this->query($sql);

        return $output === 'ARRAY_A' ? array_map('get_object_vars', $this->last_result) : $this->last_result;
    }

    /** @return list<mixed> the first column, of the last query's rows for null; [] after a failure, as wpdb answers */
    public function get_col(?string $sql = null): array
    {
        $rows = $sql === null ? $this->last_result : $this->get_results($sql);

        return array_map(static fn (object $row): mixed => current(get_object_vars($row)), $rows);
    }

    /** @return int|false */
    public function query(string $sql)
    {
        if ($this->refuse) {
            return false;
        }

        $flat              = trim((string) preg_replace('/\s+/', ' ', $sql));
        $this->last_error  = '';
        $this->last_result = [];

        if ($this->failOn !== null && preg_match($this->failOn, $flat) === 1) {
            $this->log[]      = $flat;
            $this->last_error = 'injected failure';

            return false;
        }
        if ($this->beforeQuery !== null) {
            ($this->beforeQuery)($flat);
        }
        // Logged as it RUNS (after a suspension in beforeQuery), so the log
        // is the order the engine saw.
        $this->log[] = $flat;

        // SQLite has no SHOW TABLES; the same question to its own catalogue.
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' && preg_match('/^SHOW TABLES LIKE (.+)$/', $flat, $m) === 1) {
            $sql = "SELECT name FROM sqlite_master WHERE type = 'table' AND name LIKE {$m[1]} ESCAPE '\\'";
        }

        // Nor CONVERT(... USING ...); its texts are utf-8 already.
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            $sql = (string) preg_replace('/\bCONVERT\((\w+) USING utf8mb4\)/', '$1', $sql);
            // A BINARY cast would make a number of a text; SQLite compares texts byte for byte already.
            $sql = (string) preg_replace('/\bCAST\(([\w.]+) AS BINARY\)/', '$1', $sql);
        }

        try {
            $statement = $this->pdo->query($sql);
        } catch (\PDOException $e) {
            $this->last_error = $e->getMessage();

            return false;
        }
        if ($statement === false) {
            $this->last_error = 'statement failed';

            return false;
        }
        if ($statement->columnCount() > 0) {
            $this->last_result = $statement->fetchAll(PDO::FETCH_OBJ);

            return count($this->last_result);
        }
        if (stripos($flat, 'INSERT') === 0) {
            $this->insert_id = $this->insertIdOverride ?? (int) $this->pdo->lastInsertId();
        }

        return $statement->rowCount();
    }

    /** The first column of the first row, as wpdb does; null for no row and for a failure. */
    public function get_var(string $sql): ?string
    {
        $this->query($sql);
        $row   = isset($this->last_result[0]) ? array_values((array) $this->last_result[0]) : [];
        $value = $row[0] ?? null;

        return $value === null ? null : (string) $value;
    }

    /** @return list<object> */
    public function get_results(string $sql): array
    {
        $this->query($sql);

        return $this->last_result;
    }
}
