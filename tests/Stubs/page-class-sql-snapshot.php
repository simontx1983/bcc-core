<?php

declare(strict_types=1);

namespace BCC\Core\Tests\Stubs;

use PHPUnit\Framework\TestCase;

/** Keep unrelated legacy SQL snapshots exact around the intentional class extension. */
final class PageClassSqlSnapshot
{
    public static function withoutClassProof(string $sql): string
    {
        $sql = preg_replace("/, CASE WHEN NOT .*? ELSE 'invalid' END AS bcc_page_class/s", '', $sql, -1, $select);
        $sql = preg_replace("/ AND \\(CASE WHEN NOT .*? ELSE 'invalid' END\\) <> 'invalid'/s", '', (string) $sql, -1, $where);
        TestCase::assertSame(1, $select, 'exactly one selected class extension');
        TestCase::assertSame(1, $where, 'exactly one pre-limit class refusal');
        return (string) $sql;
    }
}
