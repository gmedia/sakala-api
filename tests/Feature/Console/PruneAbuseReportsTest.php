<?php

declare(strict_types=1);

use App\Actions\Abuse\DecideSuspensionAppealAction;
use App\Actions\Abuse\SubmitSuspensionAppealAction;
use App\Enums\AbuseReportEventType;
use App\Enums\AbuseReportStatus;
use App\Models\AbuseReport;
use App\Models\AbuseReportEvent;
use App\Models\Project;
use App\Services\Abuse\AbuseReportJournal;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('closed reports go twelve months after closing, with their timeline, also with the flag off', function (): void {
    config(['sakala.abuse_reports.enabled' => false]);
    $this->freezeSecond();
    $old = AbuseReport::factory()->closed()->create(['resolved_at' => now()->subMonthsNoOverflow(12)->subSecond()]);
    app(AbuseReportJournal::class)->record($old, null, AbuseReportEventType::Submitted);
    $duplicate = AbuseReport::factory()->closed(AbuseReportStatus::Duplicate)->create(['duplicate_of' => $old->id]);
    $kept = AbuseReport::factory()->closed()->create(['resolved_at' => now()->subMonthsNoOverflow(12)]);
    $open = AbuseReport::factory()->create(['created_at' => now()->subYears(3)]);

    $this->artisan('abuse:prune')->expectsOutput('Pruned 1 abuse reports.')->assertSuccessful();

    expect(AbuseReport::query()->pluck('id')->all())->toEqualCanonicalizing([$duplicate->id, $kept->id, $open->id])
        ->and($duplicate->fresh()->duplicate_of)->toBeNull()
        ->and(AbuseReportEvent::query()->exists())->toBeFalse();
});

test('the report behind a suspension stays while its appeal is open', function (): void {
    enableAbuseReports();
    $admin = adminApiAdmin();
    $project = Project::factory()->create();
    $report = AbuseReport::factory()->about($project)->create();
    suspendedProject($admin, $project, $report);
    $report->refresh()->update(['status' => AbuseReportStatus::Actioned, 'resolved_at' => now()->subYears(2)]);
    $appeal = app(SubmitSuspensionAppealAction::class)->handle($project->user, $project, 'Tolong ditinjau.');

    $this->artisan('abuse:prune')->expectsOutput('Pruned 0 abuse reports.');

    app(DecideSuspensionAppealAction::class)->uphold($admin, $appeal, 'Tetap ditangguhkan.');
    $this->artisan('abuse:prune')->expectsOutput('Pruned 1 abuse reports.');

    expect(AbuseReport::query()->pluck('id')->all())->toBe([$appeal->id]);
});
