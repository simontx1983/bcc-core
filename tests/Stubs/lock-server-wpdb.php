<?php
/**
 * Two wpdb connections to one database server, for AdvisoryLockSiteNameTest.
 *
 * The server knows a lock only by the name it is sent, refuses a name of more
 * than 64 characters with NULL and an error, and frees a lock only for the
 * connection that holds it, one release for one acquire. `dbname` is protected
 * and read through __get() / __isset(), as in WordPress.
 */

declare(strict_types=1);

final class BccLockServer
{
    /** @var array<string, array{owner: int, count: int}> name => holder */
    public array $locks = [];

    /** @var list<string> every name the server was sent, in order */
    public array $names = [];
}

final class BccLockServerWpdb
{
    public string $last_error = '';

    private static int $connections = 0;

    private int $connection;

    public function __construct(
        private BccLockServer $server,
        protected ?string $dbname,
        public string $prefix
    ) {
        $this->connection = ++self::$connections;
    }

    public function __get(string $name): mixed
    {
        return $this->$name;
    }

    public function __isset(string $name): bool
    {
        return isset($this->$name);
    }

    /** @return array{string, list<string|int>} */
    public function prepare(string $query, string|int ...$args): array
    {
        return [$query, array_values($args)];
    }

    /** @param array{string, list<string|int>} $prepared */
    public function get_var(array $prepared): ?string
    {
        [$query, $args]        = $prepared;
        $name                  = (string) $args[0];
        $this->last_error      = '';
        $this->server->names[] = $name;

        if (mb_strlen($name) > 64) {
            $this->last_error = 'Incorrect user-level lock name';
            return null;
        }

        $held = $this->server->locks[$name] ?? null;
        if (str_contains($query, 'SELECT GET_LOCK(')) {
            if ($held !== null && $held['owner'] !== $this->connection) {
                return '0';
            }
            $this->server->locks[$name] = ['owner' => $this->connection, 'count' => ($held['count'] ?? 0) + 1];
            return '1';
        }
        if (str_contains($query, 'SELECT RELEASE_LOCK(')) {
            if ($held === null) {
                return null;
            }
            if ($held['owner'] !== $this->connection) {
                return '0';
            }
            if ($held['count'] > 1) {
                $this->server->locks[$name]['count']--;
            } else {
                unset($this->server->locks[$name]);
            }
            return '1';
        }

        throw new \LogicException('Unexpected SQL: ' . $query);
    }
}
