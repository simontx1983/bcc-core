<?php

declare(strict_types=1);

/**
 * A web server on 127.0.0.1 for tests that need real answers. Prints its port
 * and runs until it is stopped, or for a minute at most.
 *
 *   /good    200 with a small JSON body
 *   /none    404
 *   /big     200 with 200,000 bytes
 *   /cut     200 that promises more than it sends
 *   /silent  takes the request and never answers
 */

$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
if ($server === false) {
    fwrite(STDERR, $error);
    exit(1);
}
echo (int) substr((string) strrchr((string) stream_socket_get_name($server, false), ':'), 1), "\n";

$answer = static fn (string $status, string $body, ?int $length = null): string =>
    "HTTP/1.1 {$status}\r\nContent-Length: " . ($length ?? strlen($body)) . "\r\nConnection: close\r\n\r\n{$body}";

$silent = [];
$end    = time() + 60;
while (time() < $end) {
    $client = @stream_socket_accept($server, 1.0);
    if ($client === false) {
        continue;
    }
    stream_set_timeout($client, 2);
    $path = explode(' ', (string) fgets($client))[1] ?? '';
    while (!in_array(fgets($client), ["\r\n", false], true)) {
        // Read to the end of the request.
    }
    if ($path === '/silent') {
        $silent[] = $client;
        continue;
    }
    @fwrite($client, match ($path) {
        '/good'  => $answer('200 OK', '{"ok":true}'),
        '/big'   => $answer('200 OK', str_repeat('x', 200000)),
        '/cut'   => $answer('200 OK', '{"ok":', 500),
        default  => $answer('404 Not Found', '{}'),
    });
    fclose($client);
}
