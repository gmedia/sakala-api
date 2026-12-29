<?php

declare(strict_types=1);

use App\Actions\Abuse\CloseAbuseReportAction;
use App\Actions\Abuse\DecideSuspensionAppealAction;
use App\Actions\Abuse\SubmitPublicAbuseReportAction;
use App\Actions\Abuse\SubmitSuspensionAppealAction;
use App\Actions\Abuse\SuspendReportedProjectAction;
use App\Actions\Abuse\TriageAbuseReportAction;
use App\Actions\Admin\UnsuspendProjectAction;
use App\Data\Abuse\PublicAbuseReportData;
use App\Data\Abuse\TriageAbuseReportData;
use App\Data\Admin\ProjectControlData;
use App\Enums\AbuseReportCategory;
use App\Enums\AbuseReportFormError;
use App\Enums\AbuseReportSource;
use App\Enums\AbuseReportStatus;
use App\Enums\AppealDecision;
use App\Enums\ProjectStatus;
use App\Exceptions\Abuse\AbuseReportClosedException;
use App\Exceptions\Abuse\AbuseReportMatchChangedException;
use App\Exceptions\Abuse\AppealAlreadyOpenException;
use App\Exceptions\Abuse\AppealNotAvailableException;
use App\Models\AbuseReport;
use App\Models\Project;
use App\Models\ProjectControlRequest;
use App\Models\User;
use App\Support\Abuse\ReportedUrl;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

beforeEach(function (): void {
    concurrencyRequiresPostgres();

    $this->artisan('migrate:fresh');
    enableAbuseReports();
    fakeTurnstile();
    Notification::fake();
    $this->admin = adminApiAdmin();
    $this->second = adminApiAdmin();
    $this->project = Project::factory()->create(['status' => ProjectStatus::Active]);
});

test('two admins closing one report at once: the second is told how it was closed', function (): void {
    $report = AbuseReport::factory()->create();
    $action = app(CloseAbuseReportAction::class);

    $blocked = whileTransactionHoldsLocks(
        fn () => $action->resolve($this->admin, $report, 'Selesai.'),
        fn () => $action->dismiss($this->second, $report, 'Bukan pelanggaran.'),
    );

    expect(lockTimeoutTable($blocked))->toBe('abuse_reports')
        ->and(fn () => $action->dismiss($this->second, $report, 'Bukan pelanggaran.'))->toThrow(AbuseReportClosedException::class)
        ->and($report->fresh())->status->toBe(AbuseReportStatus::Actioned)->resolution->toBe('Selesai.')
        ->and($report->events()->count())->toBe(1);
});

test('two reports marked as each other\'s duplicate at once: one stays open', function (): void {
    [$a, $b] = AbuseReport::factory()->count(2)->create();
    $action = app(CloseAbuseReportAction::class);

    whileTransactionHoldsLocks(
        fn () => $action->duplicate($this->admin, $a, $b->id, null),
        fn () => $action->duplicate($this->second, $b, $a->id, null),
    );

    expect(fn () => $action->duplicate($this->second, $b, $a->id, null))->toThrow(ValidationException::class)
        ->and($b->fresh()->status)->toBe(AbuseReportStatus::New);
});

test('suspending while the report is being closed: the suspension waits, then is undone', function (): void {
    $report = AbuseReport::factory()->about($this->project)->create();
    $suspend = fn () => app(SuspendReportedProjectAction::class)->handle($this->second, $report, $this->project->id, new ProjectControlData('Phishing.', 'k1'));

    $blocked = whileTransactionHoldsLocks(
        fn () => app(CloseAbuseReportAction::class)->dismiss($this->admin, $report, 'Bukan pelanggaran.'),
        $suspend,
    );

    // The project first, the report last (AbuseReportJournal).
    expect(lockTimeoutTable($blocked))->toBe('abuse_reports')
        ->and($suspend)->toThrow(AbuseReportClosedException::class)
        ->and($this->project->fresh()->status)->toBe(ProjectStatus::Active)
        ->and(ProjectControlRequest::query()->exists())->toBeFalse();
});

test('a double click on suspend suspends and records once', function (): void {
    $report = AbuseReport::factory()->about($this->project)->create();
    $suspend = fn () => app(SuspendReportedProjectAction::class)->handle($this->admin, $report, $this->project->id, new ProjectControlData('Phishing.', 'k1'));

    $blocked = whileTransactionHoldsLocks($suspend, $suspend);
    $suspend();

    expect(lockTimeoutTable($blocked))->toBe('workspaces')
        ->and(ProjectControlRequest::query()->count())->toBe(1)
        ->and($report->events()->count())->toBe(1);
});

test('matching a project waits for the project before it takes the report', function (): void {
    $report = AbuseReport::factory()->create();
    $triage = fn () => app(TriageAbuseReportAction::class)->handle($this->admin, $report, new TriageAbuseReportData(null, null, $this->project->id, null));

    $blocked = whileTransactionHoldsLocks(
        fn () => Project::query()->whereKey($this->project->id)->lockForUpdate()->firstOrFail(),
        $triage,
    );

    expect(lockTimeoutTable($blocked))->toBe('projects')
        ->and($triage()->project_id)->toBe($this->project->id);
});

test('a double submit of the public form at once keeps one report', function (): void {
    $submit = fn () => app(SubmitPublicAbuseReportAction::class)->handle(new PublicAbuseReportData(
        ReportedUrl::parse('https://contoh.example/'), AbuseReportCategory::Phishing, 'Phishing.', null, null, 'token',
    ));
    $first = null;

    whileTransactionHoldsLocks(function () use ($submit, &$first): void {
        $first = $submit();
    }, function () use ($submit): void {
        // Waits on the first one's uncommitted index entry; a wait that ends in an error is an answer too.
        expect($submit()->error)->toBe(AbuseReportFormError::Unavailable);
        AbuseReport::factory()->create(['submission_key' => hash('sha256', 'token')]);
    });

    expect($submit()->reference)->toBe($first->reference)
        ->and(AbuseReport::query()->count())->toBe(1);
});

test('the database keeps one open report per project and category for a detector only', function (): void {
    $detector = ['source' => AbuseReportSource::DetectorCpu, 'category' => AbuseReportCategory::Mining];
    $first = AbuseReport::factory()->about($this->project)->create($detector);

    expect(fn () => AbuseReport::factory()->about($this->project)->create($detector))->toThrow(UniqueConstraintViolationException::class);

    AbuseReport::factory()->about($this->project)->create(['source' => AbuseReportSource::DetectorEgress, 'category' => AbuseReportCategory::Mining]);
    AbuseReport::factory()->about($this->project)->count(2)->create();
    app(CloseAbuseReportAction::class)->resolve($this->admin, $first, 'Selesai.');
    AbuseReport::factory()->about($this->project)->create($detector);

    expect(AbuseReport::query()->count())->toBe(5);
});

test('two people appealing one suspension at once: one appeal', function (): void {
    ['workspace' => $team, 'owner' => $owner, 'member' => $member] = databaseTeam();
    $project = suspendedProject($this->admin, Project::factory()->inWorkspace($team, $owner)->create());
    $action = app(SubmitSuspensionAppealAction::class);

    $blocked = whileTransactionHoldsLocks(
        fn () => $action->handle($owner, $project, 'Dari owner.'),
        fn () => $action->handle($member, $project, 'Dari anggota.'),
    );

    expect(lockTimeoutTable($blocked))->toBe('projects')
        ->and(fn () => $action->handle($member, $project, 'Dari anggota.'))->toThrow(AppealAlreadyOpenException::class)
        ->and(AbuseReport::query()->count())->toBe(1);

    // Whatever path writes it, the database refuses a second one.
    expect(fn () => AbuseReport::query()->sole()->replicate()->fill(['reference' => 'LP-LAIN'])->save())->toThrow(UniqueConstraintViolationException::class);
});

test('lifting a suspension from the project page while an appeal arrives leaves no open appeal', function (): void {
    $project = suspendedProject($this->admin, $this->project);
    $appeal = fn () => app(SubmitSuspensionAppealAction::class)->handle($project->user, $project, 'Tolong ditinjau.');

    $blocked = whileTransactionHoldsLocks(
        fn () => app(UnsuspendProjectAction::class)->handle($project, $this->admin, new ProjectControlData('Sudah bersih.', null)),
        $appeal,
    );

    expect(lockTimeoutTable($blocked))->toBe('projects')
        ->and($appeal)->toThrow(AppealNotAvailableException::class)
        ->and(AbuseReport::query()->exists())->toBeFalse();
});

test('one admin lifting and another upholding an appeal at once: the first decision stands', function (bool $liftFirst): void {
    $project = suspendedProject($this->admin, $this->project);
    $appeal = app(SubmitSuspensionAppealAction::class)->handle($project->user, $project, 'Tolong ditinjau.');
    $lift = fn () => app(DecideSuspensionAppealAction::class)->lift($this->admin, $appeal, new ProjectControlData('Diterima.', null));
    $uphold = fn () => app(DecideSuspensionAppealAction::class)->uphold($this->second, $appeal, 'Ditolak.');
    [$first, $second] = $liftFirst ? [$lift, $uphold] : [$uphold, $lift];

    $blocked = whileTransactionHoldsLocks($first, $second);
    $appeal->refresh();

    expect(lockTimeoutTable($blocked))->toBe('projects')
        ->and($second)->toThrow(AbuseReportClosedException::class)
        ->and($appeal->fresh()->appeal_decision)->toBe($liftFirst ? AppealDecision::Lifted : AppealDecision::Upheld)
        ->and($project->fresh()->status === ProjectStatus::Suspended)->toBe(! $liftFirst);
})->with(['lift first' => true, 'uphold first' => false]);

test('an appeal waits for the account that sends it, as deleting the account does', function (): void {
    $project = suspendedProject($this->admin, $this->project);

    $blocked = whileTransactionHoldsLocks(
        fn () => User::query()->whereKey($project->user_id)->lockForUpdate()->firstOrFail(),
        fn () => app(SubmitSuspensionAppealAction::class)->handle($project->user, $project, 'Tolong ditinjau.'),
    );

    expect(lockTimeoutTable($blocked))->toBe('users');
});

test('suspending while the report is matched to another project: neither is suspended', function (): void {
    $report = AbuseReport::factory()->about($this->project)->create()->load('project');
    $other = Project::factory()->create(['status' => ProjectStatus::Active]);
    $suspend = fn () => app(SuspendReportedProjectAction::class)->handle($this->second, $report, $this->project->id, new ProjectControlData('Phishing.', null));

    $blocked = whileTransactionHoldsLocks(
        fn () => app(TriageAbuseReportAction::class)->handle($this->admin, $report, new TriageAbuseReportData(null, null, $other->id, null)),
        $suspend,
    );

    // $report still has the old project in memory, as a request that started earlier would.
    expect(lockTimeoutTable($blocked))->toBe('abuse_reports')
        ->and($suspend)->toThrow(AbuseReportMatchChangedException::class)
        ->and(ProjectControlRequest::query()->exists())->toBeFalse();
});
