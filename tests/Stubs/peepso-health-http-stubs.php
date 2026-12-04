<?php

declare(strict_types=1);

namespace BCC\Core\Support;

/** No network or license checks: record the nested WordPress HTTP request. */
final class PeepSoHealthHttpStub
{
    /** @var list<array{url: string, args: array<string, mixed>}> */
    public static array $requests = [];

    /** @var array<string, mixed>|\WP_Error */
    public static array|\WP_Error $response = ['response' => ['code' => 200], 'body' => '{"success":true}'];
}

/** @param array<string, mixed> $args */
function wp_remote_request(string $url, array $args): array|\WP_Error
{
    PeepSoHealthHttpStub::$requests[] = ['url' => $url, 'args' => $args];
    if (count(PeepSoHealthHttpStub::$requests) > 1) {
        throw new \RuntimeException('The health-check reroute must not recurse.');
    }

    // WordPress applies pre_http_request again to the nested request.
    $preempt = HeadlessOrigin::routePeepSoHealthCheck(false, $args, $url);
    if ($preempt !== false) {
        return $preempt;
    }

    return PeepSoHealthHttpStub::$response;
}
