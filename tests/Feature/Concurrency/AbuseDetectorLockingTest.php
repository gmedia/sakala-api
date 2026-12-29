<?php

declare(strict_types=1);

use App\Actions\Abuse\SuspendScanningProjectAction;
use App\Actions\Admin\SuspendProjectAction;
use App\Actions\Admin\UnsuspendProjectAction;
use App\Data\Admin\ProjectControlData;
use App\Enums\AbuseReportSeverity;
use App\Enums\AbuseReportStatus;
use App\Enums\AgentCommandStatus;
use App\Enums\ProjectStatus;
use App\Models\AbuseReport;
use App\Models\AgentCommand;
use App\Models\Project;
use App\Models\ProjectControlRequest;
use App\Models\WorkloadEgressMinute;
use App\Services\Abuse\DetectorReports;
use App\Services\Abuse\EgressClassifier;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;

beforeEach(function (): void {
    concurrencyRequiresPostgres();

    $this->artisan('migrate:fresh');
    enableEgressDetector(suspends: true);
    Notification::fake();
    $this->admin = adminApiAdmin();
    $this->node = idleSleepNode();
    [$this->project] = idleSleepProject($this->node);
    $at = CarbonImmutable::now()->startOfSecond();
    $this->finding = app(EgressClassifier::class)->classify([
        egressMinute($at->subMinutes(2), offWeb: 600),
        egressMinute($at->subMinute(), offWeb: 600),
        egressMinute($at, offWeb: 600),
    ]);
    $this->record = fn (): ?AbuseReport => app(DetectorReports::class)->record($this->project->id, $this->finding);
    $this->suspend = fn (AbuseReport $report): bool => app(SuspendScanningProjectAction::class)->handle($report, $this->project->fresh());
});

test('two findings at once become one report', function (): void {
    $blocked = whileTransactionHoldsLocks($this->record, $this->record);
    ($this->record)();

    expect(lockTimeoutTable($blocked))->toBe('projects')
        ->and(AbuseReport::query()->sole()->occurrences)->toBe(2);
});

test('an admin suspending at the same time: one suspension, theirs', function (): void {
    $report = ($this->record)();

    $blocked = whileTransactionHoldsLocks(
        fn () => app(SuspendProjectAction::class)->handle($this->project, $this->admin, new ProjectControlData('Pemindaian.', 'k1')),
        fn () => ($this->suspend)($report),
    );

    expect(lockTimeoutTable($blocked))->toBe('workspaces')
        ->and(($this->suspend)($report))->toBeFalse()
        ->and(ProjectControlRequest::query()->sole()->actor_id)->toEqual($this->admin->id)
        ->and($report->fresh()->project_control_request_id)->toBeNull();
});

test('an admin lifting at the same time: it stays lifted', function (): void {
    $report = ($this->record)();
    app(SuspendProjectAction::class)->handle($this->project, $this->admin, new ProjectControlData('Pemindaian.', 'k1'));
    AgentCommand::query()->update(['status' => AgentCommandStatus::Succeeded]);

    $blocked = whileTransactionHoldsLocks(
        fn () => app(UnsuspendProjectAction::class)->handle($this->project, $this->admin, new ProjectControlData('Sudah diperiksa.', 'k2')),
        // Read before the lift committed, so only the check under the lock can see it.
        fn () => ($this->suspend)($report),
    );

    expect(lockTimeoutTable($blocked))->toBe('workspaces')
        ->and(($this->suspend)($report))->toBeFalse()
        ->and($this->project->fresh()->status)->toBe(ProjectStatus::Active);
});

test('a report closed at the same time: the project is not suspended', function (): void {
    $report = ($this->record)();

    $blocked = whileTransactionHoldsLocks(
        fn () => AbuseReport::query()->whereKey($report->id)->lockForUpdate()->firstOrFail()->forceFill(['status' => AbuseReportStatus::Dismissed, 'resolved_at' => now()])->save(),
        fn () => ($this->suspend)($report),
    );

    // The project first, the report last (AbuseReportJournal).
    expect(lockTimeoutTable($blocked))->toBe('abuse_reports')
        ->and(($this->suspend)($report))->toBeFalse()
        ->and($this->project->fresh()->status)->toBe(ProjectStatus::Active)
        ->and(ProjectControlRequest::query()->exists())->toBeFalse();
});

test('a heartbeat with the third severe minute suspends the project, on PostgreSQL too', function (): void {
    foreach ([2, 1] as $ago) {
        WorkloadEgressMinute::query()->create([
            ...egressMinute(CarbonImmutable::now()->startOfSecond()->subMinutes($ago), offWeb: 600)->getAttributes(),
            'top_dst_ports' => [],
            'project_id' => $this->project->id,
            'agent_node_id' => $this->node->id,
        ]);
    }

    sendEgress($this->node, egressReport([egressItem($this->project, scanCounts())]))->assertOk();

    expect(WorkloadEgressMinute::query()->count())->toBe(3)
        ->and(AbuseReport::query()->sole()->severity)->toBe(AbuseReportSeverity::High)
        ->and(Project::query()->sole()->status)->toBe(ProjectStatus::Suspended);
});
