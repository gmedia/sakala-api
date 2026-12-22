<?php

declare(strict_types=1);

use App\Enums\DeploymentStatus;
use App\Models\AgentCommand;
use App\Models\Deployment;
use App\Models\DeploymentEvent;
use App\Models\DeploymentLog;
use App\Models\ScheduleRun;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/*
 * Every cursor-paginated list accepts exactly the cursors it hands out
 * (KeysetCursor): both directions work, anything else is a 422 on `cursor`
 * instead of a 500 or a silent restart from the first page.
 */

uses(LazilyRefreshDatabase::class);

/** Three rows for each list, and the URL of one of them, with an admin signed in (every list is open to one). */
function keysetCursorUrl(string $list): string
{
    Queue::fake();
    enableWorkersAndSchedules();
    ['team' => $team, 'project' => $project, 'node' => $node] = workerProject();
    $deployment = Deployment::factory()->for($project)->create(['status' => DeploymentStatus::Succeeded, 'sequence' => 1, 'agent_node_id' => $node->id]);
    $schedule = scheduleFor($project);
    $runs = collect([3, 2, 1])->map(fn (int $minutes): ScheduleRun => ScheduleRun::factory()->for($schedule, 'schedule')->create([
        'project_id' => $project->id,
        'deployment_id' => $deployment->id,
        'scheduled_for' => now()->subMinutes($minutes)->startOfMinute(),
        'created_at' => now()->subMinutes($minutes),
    ]));
    $commandId = AgentCommand::factory()->create(['project_id' => $project->id, 'agent_node_id' => $node->id])->id;
    $runs->first()->update(['agent_command_id' => $commandId]);

    foreach ([1, 2, 3] as $sequence) {
        DeploymentLog::factory()->for($deployment)->create(['sequence' => $sequence, 'agent_command_id' => $commandId]);
        DeploymentEvent::factory()->for($deployment)->create(['sequence' => $sequence]);
    }

    test()->actingAs($team['admin'], 'web');

    return match ($list) {
        'logs' => "/api/v1/app/projects/{$project->id}/deployments/{$deployment->id}/logs",
        'logs, newest first' => "/api/v1/app/projects/{$project->id}/deployments/{$deployment->id}/logs?order=desc",
        'events' => "/api/v1/app/projects/{$project->id}/deployments/{$deployment->id}/events",
        'admin logs' => "/api/v1/admin/deployments/{$deployment->id}/logs",
        'admin events' => "/api/v1/admin/deployments/{$deployment->id}/events",
        'schedule runs' => "/api/v1/app/projects/{$project->id}/schedules/{$schedule->id}/runs",
        'schedule run logs' => "/api/v1/app/projects/{$project->id}/schedules/{$schedule->id}/runs/{$runs->first()->id}/logs",
    };
}

/** @param  array<string, string|int>  $query */
function keysetCursorPage(string $url, array $query): TestResponse
{
    return test()->getJson($url.(str_contains($url, '?') ? '&' : '?').http_build_query($query));
}

dataset('cursor lists', ['logs', 'logs, newest first', 'events', 'admin logs', 'admin events', 'schedule runs', 'schedule run logs']);

test('the cursors a list hands out walk forward and back', function (string $list): void {
    $url = keysetCursorUrl($list);

    $first = keysetCursorPage($url, ['per_page' => 2])->assertOk()->assertJsonCount(2, 'data');
    $second = keysetCursorPage($url, ['per_page' => 2, 'cursor' => $first->json('meta.next_cursor')])->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('meta.next_cursor', null);
    $back = keysetCursorPage($url, ['per_page' => 2, 'cursor' => $second->json('meta.prev_cursor')])->assertOk();

    expect($back->json('data'))->toBe($first->json('data'))
        ->and($first->json('data'))->not->toContain($second->json('data.0'));
})->with('cursor lists');

test('any other cursor is a 422', function (string $list): void {
    $url = keysetCursorUrl($list);
    $time = '2026-12-22 03:00:00';
    $valid = $list === 'schedule runs' ? ['created_at' => $time, 'id' => (string) Str::uuid()] : ['sequence' => 1, 'id' => 1];
    $lead = array_key_first($valid);

    keysetCursorPage($url, ['cursor' => (new Cursor($valid))->encode()])->assertOk();

    $bad = [
        'not-a-cursor',
        base64_encode('[]'),
        base64_encode("\xff"),
        base64_encode((string) json_encode([...$valid, '_pointsToNextItems' => 'yes'])),
        base64_encode((string) json_encode($valid)),
        (new Cursor(['recorded_at' => $time, 'id' => 1]))->encode(),
        (new Cursor([$lead => $valid[$lead]]))->encode(),
        (new Cursor(array_reverse($valid)))->encode(),
        (new Cursor([...$valid, 'extra' => 1]))->encode(),
        (new Cursor([...$valid, $lead => 'x']))->encode(),
        (new Cursor([...$valid, $lead => null]))->encode(),
        (new Cursor([...$valid, $lead => [1]]))->encode(),
        (new Cursor([...$valid, $lead => '0000-01-01 00:00:00']))->encode(),
        (new Cursor([...$valid, $lead => '+1 day']))->encode(),
        (new Cursor([...$valid, 'id' => 'x']))->encode(),
        // Beyond bigint: JSON reads it as a float.
        base64_encode('{"'.$lead.'":'.json_encode($valid[$lead]).',"id":99999999999999999999,"_pointsToNextItems":true}'),
    ];

    foreach ($bad as $cursor) {
        keysetCursorPage($url, ['cursor' => $cursor])->assertUnprocessable()->assertJsonValidationErrors('cursor');
    }
})->with('cursor lists');
