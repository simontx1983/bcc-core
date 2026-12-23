<?php

declare(strict_types=1);

/** WordPress's esc_sql(), for a table name: nothing in it needs escaping. */

namespace BCC\Core\Repositories;

if (!function_exists(__NAMESPACE__ . '\esc_sql')) {
    function esc_sql(string $data): string
    {
        return addslashes($data);
    }
}
