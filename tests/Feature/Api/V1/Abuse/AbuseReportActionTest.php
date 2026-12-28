<?php

declare(strict_types=1);

use App\Enums\AgentCommandType;
use App\Enums\BucketStatus;
use App\Enums\CustomDomainStatus;
use App\Enums\ProjectStatus;
use App\Models\AbuseReport;
use App\Models\AbuseReportEvent;
use App\Models\AuditEvent;
use App\Models\Project;
use App\Models\ProjectControlRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    enableAbuseReports();
    $this->admin = adminApiAdmin();
    $this->actingAs($this->admin, 'web');
    $this->project = Project::factory()->create(['slug' => 'toko-palsu', 'status' => ProjectStatus::Active]);
    $this->report = AbuseReport::factory()->about($this->project)->from('Rani Pelapor', 'rani@example.test')->create();
});

test('suspending from a report suspends the project and writes it down once', function (): void {
    $send = fn () => $this->postJson(abuseReportUrl($this->report, '/suspend-project'), ['project_id' => $this->project->id, 'reason' => 'Halaman phishing.'], ['Idempotency-Key' => 'k1']);

    $send()->assertOk()
        ->assertJsonPath('data.report.status', 'triaging')
        ->assertJsonPath('data.report.project.status', 'suspended')
        ->assertJsonPath('data.report.assigned_to.id', $this->admin->id)
        ->assertJsonPath('data.events.0.type', 'project_suspended');
    $send()->assertOk();

    $request = ProjectControlRequest::query()->sole();
    expect($this->report->fresh()->project_control_request_id)->toBe($request->id)
        ->and($request->reason)->toBe('Halaman phishing.')
        ->and(AbuseReportEvent::query()->count())->toBe(1)
        ->and(AuditEvent::query()->where('action', 'abuse_report.project_suspended')->count())->toBe(1);

    $this->postJson(abuseReportUrl($this->report, '/suspend-project'), ['project_id' => $this->project->id, 'reason' => 'Lagi.'])->assertConflict();
});

test('a reason naming the reporter is refused and nothing happens', function (string $reason): void {
    projectDomain($this->project, verified: true);
    enableCustomDomains();
    $owner = $this->project->user_id;

    foreach (['/suspend-project' => ['project_id' => $this->project->id], '/suspend-owner-projects' => ['user_id' => $owner], '/disable-domain' => ['domain_id' => $this->project->domains()->value('id')]] as $path => $body) {
        $this->postJson(abuseReportUrl($this->report, $path), ['reason' => $reason, ...$body])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'ABUSE_REASON_NAMES_REPORTER');
    }

    expect($this->project->fresh()->status)->toBe(ProjectStatus::Active)
        ->and(ProjectControlRequest::query()->exists())->toBeFalse()
        ->and($this->project->domains()->sole()->status)->toBe(CustomDomainStatus::Verified)
        ->and(AbuseReportEvent::query()->exists())->toBeFalse();
})->with(['Dilaporkan RANI@example.test.', 'Menurut rani pelapor ini phishing.']);

test('a closed or unmatched report acts on nothing', function (): void {
    $closed = AbuseReport::factory()->about($this->project)->closed()->create();
    $unmatched = AbuseReport::factory()->create();
    $bucket = bucketIn($this->project->workspace, storageNode());

    foreach (['/suspend-project' => ['project_id' => $this->project->id], '/suspend-owner-projects' => ['user_id' => $this->project->user_id], '/lock-bucket' => ['bucket_id' => $bucket->id]] as $path => $body) {
        $this->postJson(abuseReportUrl($closed, $path), ['reason' => 'x', ...$body])->assertConflict()->assertJsonPath('code', 'ABUSE_REPORT_CLOSED');
        $this->postJson(abuseReportUrl($unmatched, $path), ['reason' => 'x', ...$body])->assertConflict()->assertJsonPath('code', 'ABUSE_REPORT_NOT_MATCHED');
    }

    expect($this->project->fresh()->status)->toBe(ProjectStatus::Active)
        ->and($bucket->openCommand(AgentCommandType::LockBucket))->toBeNull();
});

test('suspending an owner covers every workspace they own and nothing else', function (): void {
    $owner = $this->project->user;
    ['workspace' => $team] = databaseTeam();
    $team->members()->create(['user_id' => $owner->id, 'role' => 'member']);
    $second = Project::factory()->for($owner)->create(['status' => ProjectStatus::Active]);
    $before = Project::factory()->for($owner)->create(['status' => ProjectStatus::Suspended]);
    $memberOnly = Project::factory()->inWorkspace($team, $owner)->create(['status' => ProjectStatus::Active]);
    $send = fn () => $this->postJson(abuseReportUrl($this->report, '/suspend-owner-projects'), ['reason' => 'Jaringan phishing.', 'user_id' => $owner->id], ['Idempotency-Key' => 'k1'])->assertOk();

    $outcomes = array_column($send()->json('data'), 'outcome', 'project_id');
    expect($outcomes)->toEqualCanonicalizing([$this->project->id => 'suspended', $second->id => 'suspended', $before->id => 'already_suspended'])
        ->and($second->fresh()->status)->toBe(ProjectStatus::Suspended)
        ->and($memberOnly->fresh()->status)->toBe(ProjectStatus::Active)
        ->and($this->report->fresh()->project_control_request_id)->toBe(ProjectControlRequest::query()->where('project_id', $this->project->id)->value('id'))
        ->and(AbuseReportEvent::query()->count())->toBe(2);

    expect(array_unique(array_column($send()->json('data'), 'outcome')))->toBe(['already_suspended'])
        ->and(AbuseReportEvent::query()->count())->toBe(2);

    $this->postJson(abuseReportUrl($this->report, '/suspend-owner-projects'), ['reason' => 'x', 'user_id' => $this->admin->id])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('user_id');
});

test('a custom domain of the project is disabled once', function (): void {
    enableCustomDomains();
    $domain = projectDomain($this->project, verified: true);
    $other = projectDomain(Project::factory()->create(), verified: true);
    $send = fn (string $id) => $this->postJson(abuseReportUrl($this->report, '/disable-domain'), ['domain_id' => $id, 'reason' => 'Phishing.']);

    $send($other->id)->assertUnprocessable()->assertJsonValidationErrors('domain_id');
    $send($domain->id)->assertOk()->assertJsonPath('data.domains.0.admin_disabled', true)->assertJsonPath('data.events.0.type', 'domain_disabled');
    $send($domain->id)->assertConflict()->assertJsonPath('code', 'ABUSE_TARGET_STATE')->assertJsonPath('target_status', 'disabled');

    expect($other->fresh()->status)->toBe(CustomDomainStatus::Verified);

    enableCustomDomains(false);
    $send($domain->id)->assertNotFound();
});

test('a bucket and a Valkey store of the workspace are locked once', function (): void {
    enableValkey();
    $workspace = $this->project->workspace;
    $bucket = bucketIn($workspace, storageNode());
    $valkey = valkeyIn($workspace, valkeyNode());
    $foreign = bucketIn(databaseTeam()['workspace'], $bucket->node);

    $lockBucket = fn (string $id) => $this->postJson(abuseReportUrl($this->report, '/lock-bucket'), ['bucket_id' => $id, 'reason' => 'Phishing.']);
    $lockBucket($foreign->id)->assertUnprocessable()->assertJsonValidationErrors('bucket_id');
    $lockBucket($bucket->id)->assertOk()->assertJsonPath('data.events.0.type', 'bucket_lock_requested');
    $lockBucket($bucket->id)->assertConflict()->assertJsonPath('code', 'ABUSE_TARGET_STATE')->assertJsonPath('target_status', BucketStatus::Ready->value);

    $this->postJson(abuseReportUrl($this->report, '/lock-valkey'), ['valkey_id' => $valkey->id, 'reason' => 'Phishing.'])
        ->assertOk()
        ->assertJsonPath('data.events.1.type', 'valkey_lock_requested');

    expect($bucket->openCommand(AgentCommandType::LockBucket))->not->toBeNull()
        ->and($valkey->openCommand(AgentCommandType::LockValkey))->not->toBeNull()
        ->and($foreign->openCommand(AgentCommandType::LockBucket))->toBeNull();
});

test("nothing the project's people can read says there was a report, or by whom", function (): void {
    enableCustomDomains();
    $domain = projectDomain($this->project, verified: true);
    $this->postJson(abuseReportUrl($this->report, '/disable-domain'), ['domain_id' => $domain->id, 'reason' => 'Halaman phishing.'])->assertOk();
    $this->postJson(abuseReportUrl($this->report, '/suspend-project'), ['project_id' => $this->project->id, 'reason' => 'Halaman phishing.'])->assertOk();

    $owner = $this->project->user;
    $this->actingAs($owner, 'web');
    $visible = DB::table('notifications')->get()->toJson()
        .$this->getJson("/api/v1/app/projects/{$this->project->id}")->assertOk()->getContent()
        .$this->getJson(domainsUrl($this->project))->assertOk()->getContent()
        .$this->getJson('/api/v1/auth/account/export')->assertOk()->getContent();

    expect($visible)->toContain('Halaman phishing.');

    foreach (['Rani', 'rani@example.test', $this->report->id, $this->report->reference, $this->report->description, 'abuse_report', 'dilaporkan'] as $secret) {
        expect($visible)->not->toContain($secret);
    }

    $this->getJson(abuseReportUrl($this->report))->assertForbidden();
});

test('a report matched to another project since the admin opened it suspends nothing', function (): void {
    $other = Project::factory()->create(['status' => ProjectStatus::Active]);
    $this->postJson(abuseReportUrl($this->report, '/triage'), ['project_id' => $other->id])->assertOk();

    $this->postJson(abuseReportUrl($this->report, '/suspend-project'), ['project_id' => $this->project->id, 'reason' => 'Phishing.'])
        ->assertConflict()
        ->assertJsonPath('code', 'ABUSE_REPORT_MATCH_CHANGED');

    expect(ProjectControlRequest::query()->exists())->toBeFalse();
});
