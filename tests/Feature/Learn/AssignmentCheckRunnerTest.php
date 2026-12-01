<?php

declare(strict_types=1);

use App\Services\Learn\AssignmentCheckRunner;
use App\Services\Learn\AssignmentRules;

// The check request against a real local socket, not Http::fake(): the time
// limit and the unread body are properties of the transport (review of PR
// #234). The server is a PHP script on a port the OS picks, so the test needs
// no fixed port and no other runtime. The runner gets a 2-second limit here
// instead of 10 so the suite stays fast; the code path is the same.

/**
 * @return array{0: resource, 1: int, 2: array<int, resource>}
 */
function startSlowServer(string $mode): array
{
    $process = proc_open(
        [PHP_BINARY, base_path('tests/Fixtures/learn/slow-http-server.php'), $mode],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
    );

    if (! is_resource($process)) {
        throw new RuntimeException('The slow HTTP server did not start.');
    }

    $port = (int) trim((string) fgets($pipes[1]));
    stream_set_blocking($pipes[2], false);

    return [$process, $port, $pipes];
}

/** @param array<int, resource> $pipes */
function stopSlowServer(mixed $process, array $pipes): string
{
    proc_terminate($process);
    $requests = (string) stream_get_contents($pipes[2]);
    proc_close($process);

    return $requests;
}

test('regression: a server dripping headers is cut off by the limit on the whole request', function (): void {
    [$process, $port, $pipes] = startSlowServer('drip');
    $started = microtime(true);

    $result = (new AssignmentCheckRunner(timeoutSeconds: 2, connectTimeoutSeconds: 1))->run("http://127.0.0.1:{$port}/health");
    $elapsed = microtime(true) - $started;
    stopSlowServer($process, $pipes);

    // A limit per read (Guzzle's stream handler) never fires: a header line arrives every 300 ms for 30 seconds.
    expect($result->result->value)->toBe('unreachable')
        ->and($result->httpStatus)->toBeNull()
        ->and($elapsed)->toBeLessThan(3.0)
        ->and($result->durationMs)->toBeLessThan(3000);
});

test('regression: the status is taken from the headers and the body is never downloaded', function (): void {
    [$process, $port, $pipes] = startSlowServer('body');
    $memory = memory_get_usage();
    $started = microtime(true);

    $result = (new AssignmentCheckRunner(timeoutSeconds: 2, connectTimeoutSeconds: 1))->run("http://127.0.0.1:{$port}/health");
    $elapsed = microtime(true) - $started;
    stopSlowServer($process, $pipes);

    expect($result->result->value)->toBe('passed')
        ->and($result->httpStatus)->toBe(200)
        ->and($elapsed)->toBeLessThan(1.0)
        ->and(memory_get_usage() - $memory)->toBeLessThan(5 * 1024 * 1024);
});

test('a redirect from a real server is the result and is not followed', function (): void {
    [$process, $port, $pipes] = startSlowServer('redirect');

    $result = (new AssignmentCheckRunner(timeoutSeconds: 2, connectTimeoutSeconds: 1))->run("http://127.0.0.1:{$port}/health");
    $requests = stopSlowServer($process, $pipes);

    expect($result->result->value)->toBe('failed')
        ->and($result->httpStatus)->toBe(302)
        ->and(substr_count($requests, 'REQ '))->toBe(1);
});

test('outside tests the runner uses the 10-second and 3-second limits', function (): void {
    $runner = app(AssignmentCheckRunner::class);
    $limits = (new ReflectionClass($runner))->getConstructor()?->getParameters();

    expect(AssignmentRules::CHECK_TIMEOUT_SECONDS)->toBe(10)
        ->and(AssignmentRules::CHECK_CONNECT_TIMEOUT_SECONDS)->toBe(3)
        ->and((new ReflectionProperty($runner, 'timeoutSeconds'))->getValue($runner))->toEqual(10.0)
        ->and((new ReflectionProperty($runner, 'connectTimeoutSeconds'))->getValue($runner))->toEqual(3.0)
        ->and($limits)->toHaveCount(2);
});
