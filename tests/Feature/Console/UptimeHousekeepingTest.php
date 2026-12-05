<?php

declare(strict_types=1);

use App\Enums\UptimeIncidentEndReason;
use App\Enums\UptimeStatus;
use App\Models\Project;
use App\Models\ProjectUptimeIncident;
use App\Models\ProjectUptimeState;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-05 08:00:00', 'UTC'));
    config(['sakala.uptime.enabled' => true]);
    Notification::fake();
});

/** A state of $status whose last check was $secondsAgo before now, with an open incident when down. */
function uptimeSweepState(UptimeStatus $status, int $secondsAgo): ProjectUptimeState
{
    $project = Project::factory()->create();
    $incident = $status === UptimeStatus::Down
        ? ProjectUptimeIncident::factory()->for($project)->create(['started_at' => now()->subMinutes(20), 'notified_at' => now()->subMinutes(18)])
        : null;

    return ProjectUptimeState::factory()->for($project)->create([
        'status' => $status,
        'consecutive_failures' => $status === UptimeStatus::Down ? 9 : 0,
        'last_checked_at' => now()->subSeconds($secondsAgo),
        'open_incident_id' => $incident?->id,
    ]);
}

test('uptime:sweep stops monitoring states without a recent check and ends their incident without an email', function (): void {
    $staleDown = uptimeSweepState(UptimeStatus::Down, 301);
    $freshDown = uptimeSweepState(UptimeStatus::Down, 299);
    $staleUnknown = uptimeSweepState(UptimeStatus::Unknown, 400);
    // An up state stores its check time only every 5 minutes, so it gets 5 minutes more.
    $quietUp = uptimeSweepState(UptimeStatus::Up, 500);
    $staleUp = uptimeSweepState(UptimeStatus::Up, 601);
    $incident = ProjectUptimeIncident::query()->findOrFail($staleDown->open_incident_id);

    $this->artisan('uptime:sweep')->expectsOutput('3 projects are no longer monitored.')->assertSuccessful();

    expect($staleDown->fresh())
        ->status->toBe(UptimeStatus::NotMonitored)
        ->consecutive_failures->toBe(0)
        ->open_incident_id->toBeNull()
        ->and($incident->fresh())
        ->ended_reason->toBe(UptimeIncidentEndReason::NotMonitored)
        ->ended_at->toIso8601ZuluString()->toBe('2026-12-05T08:00:00Z')
        ->and($freshDown->fresh()->status)->toBe(UptimeStatus::Down)
        ->and($staleUnknown->fresh()->status)->toBe(UptimeStatus::NotMonitored)
        ->and($quietUp->fresh()->status)->toBe(UptimeStatus::Up)
        ->and($staleUp->fresh()->status)->toBe(UptimeStatus::NotMonitored);
    Notification::assertNothingSent();
});

test('uptime:sweep does nothing while uptime alerts are off', function (): void {
    config(['sakala.uptime.enabled' => false]);
    $stale = uptimeSweepState(UptimeStatus::Down, 3600);

    $this->artisan('uptime:sweep')->assertSuccessful();

    expect($stale->fresh()->status)->toBe(UptimeStatus::Down);
});

test('uptime:prune deletes incidents ended more than 30 days ago and keeps open ones', function (bool $enabled): void {
    config(['sakala.uptime.enabled' => $enabled]);
    $old = ProjectUptimeIncident::factory()->recovered(5)->create(['started_at' => now()->subDays(31)]);
    $recent = ProjectUptimeIncident::factory()->recovered(5)->create(['started_at' => now()->subDays(29)]);
    $open = ProjectUptimeIncident::factory()->create(['started_at' => now()->subDays(40)]);

    $this->artisan('uptime:prune')->expectsOutput('Pruned 1 uptime incidents.')->assertSuccessful();

    expect(ProjectUptimeIncident::query()->find($old->id))->toBeNull()
        ->and(ProjectUptimeIncident::query()->find($recent->id))->not->toBeNull()
        ->and(ProjectUptimeIncident::query()->find($open->id))->not->toBeNull();
})->with(['on' => true, 'off' => false]);

test('the scheduler sweeps every minute and prunes daily', function (): void {
    $events = collect(app(Schedule::class)->events());
    $find = fn (string $command): ?Event => $events->first(fn (Event $event): bool => str_contains((string) $event->command, $command));

    expect($find('uptime:sweep')?->expression)->toBe('* * * * *')
        ->and($find('uptime:prune')?->expression)->toBe('0 0 * * *');
});
