<?php

declare(strict_types=1);

use App\Events\Deployment\DeploymentLogCreated;
use App\Events\Deployment\DeploymentUpdated;
use App\Models\Deployment;
use App\Models\DeploymentLog;
use App\Services\Realtime\DeliverBroadcast;
use App\Services\Realtime\ReverbAvailability;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Request as PsrRequest;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Broadcasting\BroadcastException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\RequestInterface;

// Every control plane deploy restarts Reverb. These tests run queued broadcasts
// through the real worker and the real `database` queue; only the two HTTP
// clients, Pusher's and the health probe's, are stand-ins.

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->freezeSecond();
    $this->reverbUp = true;
    $this->refusal = null;
    $this->sent = [];
    $this->connects = 0;

    $handler = function (RequestInterface $request, array $options): PsrResponse {
        $this->connects++;
        $this->clientOptions = $options;

        if (! $this->reverbUp) {
            throw new ConnectException('cURL error 7: Failed to connect to reverb port 8080', new PsrRequest('POST', '/'));
        }

        if ($this->refusal !== null) {
            return new PsrResponse($this->refusal, [], 'refused');
        }

        $this->sent[] = json_decode((string) $request->getBody(), true)['name'];

        return new PsrResponse(200, [], '{}');
    };

    config([
        'queue.default' => 'database',
        'broadcasting.default' => 'reverb',
        'broadcasting.connections.reverb.key' => 'key',
        'broadcasting.connections.reverb.secret' => 'secret',
        'broadcasting.connections.reverb.app_id' => 'app',
        'broadcasting.connections.reverb.options.host' => 'reverb',
        'broadcasting.connections.reverb.options.port' => 8080,
        'broadcasting.connections.reverb.options.scheme' => 'http',
        'broadcasting.connections.reverb.options.useTLS' => false,
        // Never empties, unlike a fixed list of responses.
        'broadcasting.connections.reverb.client_options.handler' => static fn (RequestInterface $request, array $options) => (new MockHandler([$handler]))($request, $options),
    ]);
    Broadcast::purge('reverb');
    Http::preventStrayRequests();
    Http::fake(['http://reverb:8080/up' => fn () => $this->reverbUp ? Http::response(['health' => 'OK']) : Http::failedConnection()]);
});

function announceUpdate(): void
{
    DeploymentUpdated::dispatch(['deployment_id' => 'd', 'sequence' => 1], 'd');
}

function announceLogLine(): void
{
    DeploymentLogCreated::dispatch(DeploymentLog::factory()->for(Deployment::factory())->create(), 1);
}

/**
 * Lets one worker take every job that is ready now. The memory limit is that of
 * the whole test process, which a worker with the default 128 MB would stop for.
 */
function workQueue(): void
{
    Artisan::call('queue:work', ['connection' => 'database', '--stop-when-empty' => true, '--sleep' => 0, '--tries' => 3, '--memory' => 4096]);
}

/** @return array{waiting: int, failed: int} */
function queueCounts(): array
{
    return ['waiting' => DB::table('jobs')->count(), 'failed' => DB::table('failed_jobs')->count()];
}

test('a broadcast during a Reverb restart arrives once Reverb is back', function (): void {
    $exceptions = Exceptions::fake();
    $this->reverbUp = false;
    announceUpdate();
    announceLogLine();

    workQueue();
    expect(queueCounts())->toBe(['waiting' => 2, 'failed' => 0]);

    $this->travel(5)->seconds();
    workQueue();
    expect($this->sent)->toBe([]);

    $this->reverbUp = true;
    $this->travel(10)->seconds();
    workQueue();

    expect($this->sent)->toBe(['deployment.updated', 'deployment.log.created'])
        ->and(queueCounts())->toBe(['waiting' => 0, 'failed' => 0]);
    $exceptions->assertNothingReported();
});

test('a long outage drops broadcasts after about a minute without a failed job', function (): void {
    $this->reverbUp = false;
    announceUpdate();
    announceLogLine();

    foreach ([0, 5, 10, 20] as $seconds) {
        $this->travel($seconds)->seconds();
        workQueue();
        expect(queueCounts())->toBe(['waiting' => 2, 'failed' => 0]);
    }

    $this->travel(30)->seconds();
    workQueue();

    expect(queueCounts())->toBe(['waiting' => 0, 'failed' => 0]);
});

test('the retries outlast the time a broadcast is kept, or an outage would fail jobs', function (): void {
    $event = new DeploymentUpdated([], 'd');

    expect($event->tries)->toBe(count($event->backoff) + 1)
        ->and(array_sum($event->backoff))->toBeGreaterThanOrEqual(DeliverBroadcast::RETRY_FOR_SECONDS);
});

test('one failure speaks for the other broadcasts, and later jobs are not held up', function (): void {
    $this->reverbUp = false;
    foreach (range(1, 20) as $ignored) {
        announceUpdate();
    }
    dispatch(static fn () => cache()->put('other-job-ran', true));

    workQueue();

    expect($this->connects)->toBe(1)
        ->and(cache('other-job-ran'))->toBeTrue();
    Http::assertSentCount(1);

    $this->travel(ReverbAvailability::REMEMBER_DOWN_SECONDS + 1)->seconds();
    workQueue();
    expect($this->connects)->toBe(2);
});

test('a broadcast that a healthy Reverb refuses becomes a failed job', function (int $status): void {
    $exceptions = Exceptions::fake();
    $this->refusal = $status;
    announceUpdate();

    foreach ([0, 5, 10, 20, 30] as $seconds) {
        $this->travel($seconds)->seconds();
        workQueue();
    }

    expect(queueCounts())->toBe(['waiting' => 0, 'failed' => 1]);
    $exceptions->assertReported(BroadcastException::class);
})->with(['wrong credentials' => 401, 'payload too large' => 413]);

test('a log line that is minutes old is dropped, a status change is still sent', function (): void {
    announceLogLine();
    announceUpdate();
    $this->travel(120)->seconds();
    announceLogLine();
    $this->travel(1)->seconds();

    workQueue();

    expect($this->sent)->toBe(['deployment.updated', 'deployment.log.created'])
        ->and(queueCounts())->toBe(['waiting' => 0, 'failed' => 0]);
});

test('an unreachable Reverb costs the worker seconds, not half a minute', function (): void {
    announceUpdate();
    workQueue();

    expect($this->clientOptions['connect_timeout'])->toBe(2)
        ->and($this->clientOptions['timeout'])->toBe(5);
});

test('a broadcast queued by the release before this one is delivered, or dropped while Reverb is down', function (bool $reverbUp, array $sent): void {
    $this->reverbUp = $reverbUp;
    announceUpdate();
    $row = DB::table('jobs')->first();
    $payload = json_decode($row->payload, true);
    // That release recorded no time, and set no tries or backoff.
    $payload['maxTries'] = $payload['backoff'] = null;
    $payload['data']['command'] = preg_replace('/s:14:"\0\*\0announcedAt";i:\d+;/', 's:14:"'."\0*\0".'announcedAt";N;', $payload['data']['command'], count: $replaced);
    expect($replaced)->toBe(1);
    DB::table('jobs')->update(['payload' => json_encode($payload)]);

    workQueue();

    expect($this->sent)->toBe($sent)
        ->and(queueCounts())->toBe(['waiting' => 0, 'failed' => 0]);
})->with(['up' => [true, ['deployment.updated']], 'down' => [false, []]]);

test('without Reverb a broadcast is handed to the configured driver', function (): void {
    config(['broadcasting.default' => 'null']);
    announceUpdate();

    workQueue();

    expect(queueCounts())->toBe(['waiting' => 0, 'failed' => 0]);
    Http::assertNothingSent();
});
