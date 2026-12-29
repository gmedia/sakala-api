<?php

declare(strict_types=1);

use App\Actions\Auth\DeleteAccountAction;
use App\Actions\Project\DeleteProjectAction;
use App\Enums\AbuseReportCategory;
use App\Enums\AbuseReportSource;
use App\Enums\AbuseReportStatus;
use App\Enums\AppealDecision;
use App\Enums\ProjectStatus;
use App\Enums\WorkspaceRole;
use App\Exceptions\Runtime\ProjectSuspendedException;
use App\Models\AbuseReport;
use App\Models\AuditEvent;
use App\Models\Project;
use App\Models\User;
use App\Notifications\Abuse\SuspensionAppealDecidedNotification;
use App\Notifications\Project\ProjectSuspendedNotification;
use App\Notifications\UserAlertNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    enableAbuseReports();
    $this->admin = adminApiAdmin(['name' => 'Admin Satu']);
    ['workspace' => $this->team, 'owner' => $this->owner, 'member' => $this->member, 'viewer' => $this->viewer] = databaseTeam();
    $this->project = Project::factory()->inWorkspace($this->team, $this->owner)->create(['status' => ProjectStatus::Active]);
});

/** An appeal the owner sent against the current suspension. */
function sentAppeal(Project $project, User $user, string $message = 'Ini tugas kuliah.'): AbuseReport
{
    test()->actingAs($user, 'web')->postJson(appealsUrl($project), ['message' => $message])->assertCreated();

    return AbuseReport::query()->where('source', AbuseReportSource::Appeal)->latest('created_at')->latest('id')->firstOrFail();
}

test('a member appeals once, and everyone who manages the project can follow it', function (): void {
    $report = AbuseReport::factory()->about($this->project)->from('Rani', 'rani@example.test')->create(['category' => AbuseReportCategory::Malware]);
    suspendedProject($this->admin, $this->project, $report);

    $response = $this->actingAs($this->member, 'web')->postJson(appealsUrl($this->project), ['message' => 'Ini tugas kuliah.'])
        ->assertCreated()
        ->assertJsonPath('data.decision', null)
        ->assertJsonPath('data.message', 'Ini tugas kuliah.')
        ->assertJsonPath('data.appellant.id', $this->member->id);
    $this->postJson(appealsUrl($this->project), ['message' => 'Lagi.'])->assertConflict()->assertJsonPath('code', 'APPEAL_ALREADY_OPEN');

    $this->actingAs($this->owner, 'web')->getJson(appealsUrl($this->project))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $response->json('data.id'));

    $appeal = AbuseReport::query()->where('source', AbuseReportSource::Appeal)->sole();
    expect($appeal)
        ->status->toBe(AbuseReportStatus::New)
        ->category->toBe(AbuseReportCategory::Malware)
        ->project_control_request_id->toBe($report->fresh()->project_control_request_id)
        ->and($response->getContent())->not->toContain('Rani')->not->toContain($report->reference)->not->toContain('malware');
});

test('only the people who manage a suspended project can appeal', function (): void {
    $this->actingAs($this->owner, 'web')->postJson(appealsUrl($this->project), ['message' => 'x'])->assertConflict()->assertJsonPath('code', 'APPEAL_NOT_AVAILABLE');

    suspendedProject($this->admin, $this->project);

    foreach ([$this->viewer, User::factory()->create()] as $user) {
        $this->actingAs($user, 'web')->postJson(appealsUrl($this->project), ['message' => 'x'])->assertForbidden();
        $this->getJson(appealsUrl($this->project))->assertForbidden();
    }

    // An admin reaches every project, but does not appeal for others.
    $this->actingAs($this->admin, 'web')->postJson(appealsUrl($this->project), ['message' => 'x'])->assertForbidden();

    $this->actingAs($this->owner, 'web')->postJson(appealsUrl($this->project), ['message' => str_repeat('a', 2001)])->assertUnprocessable()->assertJsonValidationErrors('message');
    expect(AbuseReport::query()->exists())->toBeFalse();
});

test('lifting from the appeal unsuspends, answers, and works once', function (): void {
    suspendedProject($this->admin, $this->project);
    $appeal = sentAppeal($this->project, $this->owner);
    Notification::fake();
    $second = adminApiAdmin();
    $send = fn (string $key) => $this->actingAs($second, 'web')->postJson(abuseReportUrl($appeal, '/lift-suspension'), ['message' => 'Terima kasih, sudah jelas.'], ['Idempotency-Key' => $key]);

    foreach (['k1', 'k1'] as $key) {
        $send($key)->assertOk()
            ->assertJsonPath('data.report.status', 'actioned')
            ->assertJsonPath('data.appeal.decision', 'lifted')
            ->assertJsonPath('data.report.project.status', 'draft');
    }

    $send('k2')->assertConflict()->assertJsonPath('code', 'ABUSE_REPORT_CLOSED');

    Notification::assertSentToTimes($this->owner, SuspensionAppealDecidedNotification::class, 1);
    Notification::assertSentToTimes($this->member, SuspensionAppealDecidedNotification::class, 1);
    Notification::assertNotSentTo($this->viewer, SuspensionAppealDecidedNotification::class);
    Notification::assertSentTo($this->owner, UserAlertNotification::class, fn (UserAlertNotification $notice): bool => str_contains($notice->message, 'Terima kasih, sudah jelas.'));

    expect($this->project->fresh()->status)->toBe(ProjectStatus::Draft)
        ->and(AuditEvent::query()->where('action', 'abuse_report.appeal_lifted')->sole())
        ->actor_id->toBe((string) $second->id)
        ->metadata->toMatchArray(['decider_suspended' => false, 'decider_is_appellant' => false]);

    $this->actingAs($this->owner, 'web')->getJson(appealsUrl($this->project))
        ->assertJsonPath('data.0.decision', 'lifted')
        ->assertJsonPath('data.0.decision_message', 'Terima kasih, sudah jelas.');
});

test('the email about a refused appeal points to a new appeal only while the flag is on', function (bool $enabled): void {
    enableAbuseReports($enabled);
    $text = html_entity_decode(strip_tags((string) (new SuspensionAppealDecidedNotification($this->project->id, $this->project->name, false, 'Halamannya masih ada.'))
        ->toMail($this->owner)->render()));

    expect(str_contains($text, 'ajukan banding dari halaman proyeknya di Console.'))->toBe($enabled)
        ->and($text)->toContain('abuse@sakala.test');
})->with(['on' => true, 'off' => false]);

test('upholding keeps the suspension, and the project can appeal again', function (): void {
    suspendedProject($this->admin, $this->project);
    $appeal = sentAppeal($this->project, $this->owner);
    Notification::fake();

    $this->actingAs($this->admin, 'web')->getJson(abuseReportUrl($appeal))
        ->assertJsonPath('data.appeal.suspended_by_you', true)
        ->assertJsonPath('data.appeal.suspension.suspended_by.name', 'Admin Satu')
        ->assertJsonPath('data.appeal.suspension.reason', 'Halaman phishing.')
        ->assertJsonPath('data.appeal.appellant.id', $this->owner->id);
    $this->postJson(abuseReportUrl($appeal, '/uphold-suspension'), ['message' => 'Halamannya masih ada.'])
        ->assertOk()
        ->assertJsonPath('data.report.status', 'dismissed')
        ->assertJsonPath('data.appeal.decision', 'upheld');
    $this->postJson(abuseReportUrl($appeal, '/uphold-suspension'), ['message' => 'Lagi.'])->assertConflict()->assertJsonPath('code', 'ABUSE_REPORT_CLOSED');

    Notification::assertSentToTimes($this->owner, SuspensionAppealDecidedNotification::class, 1);
    expect($this->project->fresh()->status)->toBe(ProjectStatus::Suspended)
        ->and(AuditEvent::query()->where('action', 'abuse_report.appeal_upheld')->sole()->metadata)->toMatchArray(['decider_suspended' => true]);

    $visible = $this->actingAs($this->owner, 'web')->getJson(appealsUrl($this->project))->assertOk()->getContent();
    expect($visible)->not->toContain('Admin Satu');

    sentAppeal($this->project, $this->owner, 'Sudah dihapus.');
});

test('the audit event says when an admin decides their own appeal', function (): void {
    addWorkspaceMember($this->team, $this->admin, WorkspaceRole::Member);
    suspendedProject($this->admin, $this->project);
    $appeal = sentAppeal($this->project, $this->admin);

    $this->postJson(abuseReportUrl($appeal, '/lift-suspension'), ['message' => 'Sudah bersih.'])->assertOk();

    expect(AuditEvent::query()->where('action', 'abuse_report.appeal_lifted')->sole()->metadata)->toMatchArray(['decider_is_appellant' => true]);
});

test('an answer that names the reporter is refused, also after suspending the whole owner', function (bool $wholeOwner): void {
    $report = AbuseReport::factory()->about($this->project)->from('Rani Pelapor', 'rani@example.test')->create();
    $project = $this->project;

    if ($wholeOwner) {
        $project = Project::factory()->inWorkspace($this->team, $this->owner)->create();
        $this->actingAs($this->admin, 'web')->postJson(abuseReportUrl($report, '/suspend-owner-projects'), ['reason' => 'Phishing.', 'user_id' => $this->owner->id])->assertOk();
    } else {
        suspendedProject($this->admin, $project, $report);
    }

    $appeal = sentAppeal($project->refresh(), $this->owner);
    $this->actingAs($this->admin, 'web');

    foreach (['/lift-suspension', '/uphold-suspension'] as $path) {
        $this->postJson(abuseReportUrl($appeal, $path), ['message' => 'Menurut Rani Pelapor begitu.'])->assertUnprocessable()->assertJsonPath('code', 'ABUSE_REASON_NAMES_REPORTER');
    }

    expect($appeal->fresh()->status)->toBe(AbuseReportStatus::New)
        ->and($project->fresh()->status)->toBe(ProjectStatus::Suspended);
})->with(['one project' => false, 'whole owner' => true]);

test('acting from an appeal may not name the reporter behind it either, nor may the answer to an appeal that follows', function (): void {
    $report = AbuseReport::factory()->about($this->project)->from('Rani Pelapor', 'rani@example.test')->create();
    $other = Project::factory()->inWorkspace($this->team, $this->owner)->create();
    enableCustomDomains();
    $domain = projectDomain($this->project, verified: true);
    suspendedProject($this->admin, $this->project, $report);
    $appeal = sentAppeal($this->project, $this->owner);
    $this->actingAs($this->admin, 'web');
    $body = ['user_id' => $this->owner->id, 'domain_id' => $domain->id];

    foreach (['/suspend-owner-projects', '/disable-domain'] as $path) {
        $this->postJson(abuseReportUrl($appeal, $path), [...$body, 'reason' => 'Dilaporkan oleh Rani Pelapor.'])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'ABUSE_REASON_NAMES_REPORTER');
    }

    expect($other->fresh()->status)->not->toBe(ProjectStatus::Suspended);

    // The other project's suspension comes from the appeal, and through it from the report.
    $this->postJson(abuseReportUrl($appeal, '/suspend-owner-projects'), [...$body, 'reason' => 'Phishing.'])->assertOk();
    $next = sentAppeal($other->refresh(), $this->owner);

    $this->actingAs($this->admin, 'web')
        ->postJson(abuseReportUrl($next, '/uphold-suspension'), ['message' => 'Menurut rani@example.test begitu.'])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'ABUSE_REASON_NAMES_REPORTER');
});

test('an appeal is decided, not closed as a report, and a report is not an appeal', function (): void {
    suspendedProject($this->admin, $this->project);
    $appeal = sentAppeal($this->project, $this->owner);
    $report = AbuseReport::factory()->about($this->project)->create();
    $this->actingAs($this->admin, 'web');

    foreach (['/resolve' => ['note' => 'x'], '/dismiss' => ['note' => 'x'], '/duplicate' => ['duplicate_of' => $report->id]] as $path => $body) {
        $this->postJson(abuseReportUrl($appeal, $path), $body)->assertConflict()->assertJsonPath('code', 'ABUSE_REPORT_IS_APPEAL');
    }

    $this->postJson(abuseReportUrl($report, '/duplicate'), ['duplicate_of' => $appeal->id])->assertUnprocessable();
    $this->postJson(abuseReportUrl($appeal, '/triage'), ['project_id' => $this->project->id])->assertUnprocessable();
    $this->postJson(abuseReportUrl($appeal, '/triage'))->assertOk()->assertJsonPath('data.report.status', 'triaging');

    foreach (['/lift-suspension', '/uphold-suspension'] as $path) {
        $this->postJson(abuseReportUrl($report, $path), ['message' => 'x'])->assertConflict()->assertJsonPath('code', 'ABUSE_REPORT_NOT_APPEAL');
    }

    $this->getJson(abuseReportUrl($report))->assertOk()->assertJsonPath('data.appeal', null);
});

test('unsuspending from the project page answers the appeal, and deleting the project withdraws it', function (): void {
    suspendedProject($this->admin, $this->project);
    $appeal = sentAppeal($this->project, $this->owner);
    $this->actingAs($this->admin, 'web')->postJson("/api/v1/admin/projects/{$this->project->id}/unsuspend", ['reason' => 'Sudah bersih.'])->assertAccepted();
    expect($appeal->fresh())->appeal_decision->toBe(AppealDecision::Lifted)->resolution->toBeNull();

    suspendedProject($this->admin, $this->project->refresh());
    $second = sentAppeal($this->project, $this->owner);
    app(DeleteProjectAction::class)->handle($this->project, $this->owner);
    expect($second->fresh())->appeal_decision->toBe(AppealDecision::Withdrawn)->status->toBe(AbuseReportStatus::Dismissed)
        ->and($appeal->fresh()->appeal_decision)->toBe(AppealDecision::Lifted);
});

test('a deleted account takes the text of its own appeals and leaves the team its appeal', function (): void {
    $personal = suspendedProject($this->admin, Project::factory()->for($this->member)->create());
    suspendedProject($this->admin, $this->project);
    $own = sentAppeal($personal, $this->member, 'Milik pribadi.');
    $teams = sentAppeal($this->project, $this->member, 'Milik tim.');

    $this->getJson('/api/v1/auth/account/export')
        ->assertOk()
        ->assertJsonCount(2, 'data.suspension_appeals')
        ->assertJsonFragment(['message' => 'Milik pribadi.', 'decision' => null]);

    app(DeleteAccountAction::class)->handle($this->member);

    expect($own->fresh())->description->toBeNull()->appellant_id->toBeNull()->appeal_decision->toBe(AppealDecision::Withdrawn)
        ->and($teams->fresh())->description->toBe('Milik tim.')->appellant_id->toBeNull()->status->toBe(AbuseReportStatus::New);
});

test('the suspension texts point to the appeal only while the flag is on', function (bool $enabled): void {
    enableAbuseReports($enabled);
    Notification::fake();
    suspendedProject($this->admin, $this->project);

    Notification::assertSentTo($this->owner, UserAlertNotification::class, function (UserAlertNotification $notice) use ($enabled): bool {
        expect(str_contains($notice->message, 'ajukan banding'))->toBe($enabled)
            ->and($notice->message)->toContain('kirim email ke abuse@sakala.test.');

        return true;
    });
    Notification::assertSentTo($this->owner, ProjectSuspendedNotification::class, function (ProjectSuspendedNotification $mail) use ($enabled): bool {
        $text = html_entity_decode(strip_tags((string) $mail->toMail($this->owner)->render()));

        expect(str_contains($text, 'ajukan banding'))->toBe($enabled)->and($text)->toContain('abuse@sakala.test');

        return true;
    });

    expect((new ProjectSuspendedException)->getMessage())->toContain($enabled ? 'dari halaman proyeknya' : 'Kirim email ke abuse@sakala.test');

    if (! $enabled) {
        $this->actingAs($this->owner, 'web')->postJson(appealsUrl($this->project), ['message' => 'x'])->assertNotFound();
        $this->getJson(appealsUrl($this->project))->assertNotFound();
    }
})->with(['on' => true, 'off' => false]);
