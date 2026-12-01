<?php

declare(strict_types=1);

/*
 * A misbehaving HTTP server for AssignmentCheckRunnerTest, on 127.0.0.1 and a
 * port the OS picks (printed as the first line of stdout). One mode per run:
 *
 * - drip: sends the status line, then one header line every 300 ms for 30
 *   seconds, never finishing the headers. A limit per read never fires.
 * - body: answers 200 at once with a 1 GB Content-Length and keeps sending.
 * - redirect: answers 302 to /elsewhere.
 *
 * Every request line is appended to stderr so a test can count requests.
 */

$mode = $argv[1] ?? 'drip';
$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);

if ($server === false) {
    fwrite(STDERR, "listen failed: {$error}\n");
    exit(1);
}

fwrite(STDOUT, explode(':', (string) stream_socket_get_name($server, false))[1]."\n");
fflush(STDOUT);

while (($client = @stream_socket_accept($server, 60)) !== false) {
    fwrite(STDERR, 'REQ '.trim((string) fgets($client))."\n");

    match ($mode) {
        'drip' => (function () use ($client): void {
            @fwrite($client, "HTTP/1.1 200 OK\r\n");
            for ($i = 0; $i < 100; $i++) {
                usleep(300_000);
                if (@fwrite($client, "X-Drip: {$i}\r\n") === false) {
                    return;
                }
            }
        })(),
        'body' => (function () use ($client): void {
            @fwrite($client, "HTTP/1.1 200 OK\r\nContent-Length: 1000000000\r\n\r\n");
            $chunk = str_repeat('x', 65536);
            for ($i = 0; $i < 15000; $i++) {
                if (@fwrite($client, $chunk) === false) {
                    return;
                }
            }
        })(),
        default => @fwrite($client, "HTTP/1.1 302 Found\r\nLocation: /elsewhere\r\nContent-Length: 0\r\n\r\n"),
    };

    fclose($client);
}
