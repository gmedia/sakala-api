<?php

declare(strict_types=1);

use App\Enums\AbuseReportCategory;
use App\Enums\AbuseReportEventType;
use App\Enums\AbuseReportSource;
use App\Enums\AbuseReportStatus;
use App\Models\AbuseReport;
use App\Models\AuditEvent;
use App\Models\Project;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    enableAbuseReports();
    $this->freezeSecond();
    $this->admin = adminApiAdmin(['name' => 'Admin Satu']);
    $this->actingAs($this->admin, 'web');
});

test('the list filters, searches, and never names the reporter', function (): void {
    $project = Project::factory()->create(['slug' => 'toko-palsu']);
    $new = AbuseReport::factory()->about($project)->from('Rani', 'rani@example.test')->create();
    $closed = AbuseReport::factory()->closed()->create(['category' => AbuseReportCategory::Spam, 'source' => AbuseReportSource::Email, 'created_at' => now()->subDay()]);
    $ids = fn (string $query): array => array_column($this->getJson('/api/v1/admin/abuse-reports'.$query)->assertOk()->json('data'), 'id');

    expect($ids(''))->toBe([$new->id, $closed->id])
        ->and($ids('?status=new'))->toBe([$new->id])
        ->and($ids('?open=1'))->toBe([$new->id])
        ->and($ids('?open=0'))->toBe([$closed->id])
        ->and($ids('?source=email'))->toBe([$closed->id])
        ->and($ids('?category=phishing'))->toBe([$new->id])
        ->and($ids('?matched=1'))->toBe([$new->id])
        ->and($ids('?matched=0'))->toBe([$closed->id])
        ->and($ids('?project_id='.$project->id))->toBe([$new->id])
        ->and($ids('?search='.strtolower($closed->reference)))->toBe([$closed->id])
        ->and($ids('?search=toko-palsu'))->toBe([$new->id])
        ->and($ids('?search=rani'))->toBe([]);

    $response = $this->getJson('/api/v1/admin/abuse-reports')
        ->assertJsonPath('data.0.has_reporter_contact', true)
        ->assertJsonPath('data.0.project.slug', 'toko-palsu')
        ->assertJsonPath('data.1.has_reporter_contact', false)
        ->assertJsonPath('meta.total', 2);
    expect($response->getContent())->not->toContain('rani@example.test');

    $this->getJson('/api/v1/admin/abuse-reports?status=x')->assertUnprocessable()->assertJsonValidationErrors('status');
});

test('the detail has the reporter, the timeline, and everything the actions can reach', function (): void {
    ['workspace' => $team, 'owner' => $owner] = databaseTeam();
    $project = Project::factory()->inWorkspace($team, $owner)->create(['slug' => 'toko-palsu']);
    $personal = Project::factory()->for($owner)->create();
    $elsewhere = Project::factory()->create();
    $domain = projectDomain($project, verified: true);
    $bucket = bucketIn($team, storageNode());
    $report = AbuseReport::factory()->about($project)->from('Rani', 'rani@example.test')->create();

    $response = $this->getJson(abuseReportUrl($report))->assertOk()
        ->assertJsonPath('data.report.reference', $report->reference)
        ->assertJsonPath('data.reporter', ['name' => 'Rani', 'email' => 'rani@example.test'])
        ->assertJsonPath('data.reason_template', AbuseReportCategory::Phishing->reasonTemplate())
        ->assertJsonPath('data.workspace.id', $team->id)
        ->assertJsonPath('data.domains.0.id', $domain->id)
        ->assertJsonPath('data.buckets.0.id', $bucket->id)
        ->assertJsonPath('data.valkeys', [])
        ->assertJsonPath('data.owners.0.id', $owner->id);

    expect(array_column($response->json('data.owners.0.projects'), 'id'))
        ->toEqualCanonicalizing([$project->id, $personal->id])
        ->not->toContain($elsewhere->id);
});

test('an admin types in an email report; the same key gives the same report', function (): void {
    Notification::fake();
    $project = Project::factory()->create(['slug' => 'toko-palsu']);
    $body = ['source' => 'email', 'category' => 'malware', 'severity' => 'high', 'target_url' => 'toko-palsu.sakala.app/a.exe', 'description' => 'Dari email.', 'reporter_email' => 'rani@example.test'];

    $first = $this->postJson('/api/v1/admin/abuse-reports', $body, ['Idempotency-Key' => 'k1'])->assertCreated()
        ->assertJsonPath('data.report.project.id', $project->id)
        ->assertJsonPath('data.report.source', 'email')
        ->assertJsonPath('data.events.0.type', 'recorded')
        ->assertJsonPath('data.events.0.actor.name', 'Admin Satu');
    $again = $this->postJson('/api/v1/admin/abuse-reports', $body, ['Idempotency-Key' => 'k1'])->assertCreated();

    expect($again->json('data.report.id'))->toBe($first->json('data.report.id'))
        ->and(AbuseReport::query()->count())->toBe(1);

    // Another admin's key is another key.
    $this->actingAs(adminApiAdmin(), 'web')->postJson('/api/v1/admin/abuse-reports', $body, ['Idempotency-Key' => 'k1'])->assertCreated();
    expect(AbuseReport::query()->count())->toBe(2);

    Notification::assertNothingSent();
    $audit = AuditEvent::query()->where('action', 'abuse_report.recorded')->firstOrFail();
    expect($audit->actor_id)->toBe((string) $this->admin->id)
        ->and(json_encode($audit->metadata))->not->toContain('rani')->not->toContain('Dari email');
});

test('a typed-in report needs an address or a project, and a source for people', function (): void {
    $this->postJson('/api/v1/admin/abuse-reports', ['source' => 'detector_cpu', 'category' => 'mining'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['source', 'target_url']);

    $deleted = Project::factory()->create();
    $deleted->delete();
    $this->postJson('/api/v1/admin/abuse-reports', ['source' => 'admin', 'category' => 'mining', 'project_id' => $deleted->id])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('project_id');

    $project = Project::factory()->create();
    $this->postJson('/api/v1/admin/abuse-reports', ['source' => 'admin', 'category' => 'mining', 'project_id' => $project->id])
        ->assertCreated()
        ->assertJsonPath('data.report.target_url', null)
        ->assertJsonPath('data.report.project.id', $project->id);
});

test('triage takes the report, corrects it, and matches a project', function (): void {
    $project = Project::factory()->create();
    $report = AbuseReport::factory()->create();

    $this->postJson(abuseReportUrl($report, '/triage'), ['category' => 'malware', 'severity' => 'high', 'project_id' => $project->id, 'note' => 'Bucket milik proyek ini.'])
        ->assertOk()
        ->assertJsonPath('data.report.status', 'triaging')
        ->assertJsonPath('data.report.category', 'malware')
        ->assertJsonPath('data.report.severity', 'high')
        ->assertJsonPath('data.report.project.id', $project->id)
        ->assertJsonPath('data.report.workspace_id', $project->workspace_id)
        ->assertJsonPath('data.report.assigned_to.id', $this->admin->id)
        ->assertJsonPath('data.events.0.note', 'Bucket milik proyek ini.');

    // Taking over with an empty body keeps the rest.
    $second = adminApiAdmin();
    $this->actingAs($second, 'web')->postJson(abuseReportUrl($report, '/triage'))
        ->assertOk()
        ->assertJsonPath('data.report.assigned_to.id', $second->id)
        ->assertJsonPath('data.report.category', 'malware');

    $this->postJson(abuseReportUrl($report, '/triage'), ['project_id' => (string) Str::uuid()])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('project_id');
});

test("a detector's category and project stay as found", function (): void {
    $report = AbuseReport::factory()->about(Project::factory()->create())->create(['source' => AbuseReportSource::DetectorCpu, 'category' => AbuseReportCategory::Mining]);

    $this->postJson(abuseReportUrl($report, '/triage'), ['category' => 'other'])->assertUnprocessable()->assertJsonValidationErrors('category');
    $this->postJson(abuseReportUrl($report, '/triage'), ['severity' => 'low'])->assertOk();
});

test('closing happens once, and the second admin hears how', function (string $action, array $body, AbuseReportStatus $status): void {
    $report = AbuseReport::factory()->create();

    $this->postJson(abuseReportUrl($report, "/{$action}"), $body)
        ->assertOk()
        ->assertJsonPath('data.report.status', $status->value)
        ->assertJsonPath('data.resolution', 'Selesai.')
        ->assertJsonPath('data.resolved_by.id', $this->admin->id)
        ->assertJsonPath('data.report.resolved_at', now()->toAtomString());

    foreach (['resolve', 'dismiss', 'triage'] as $next) {
        $this->postJson(abuseReportUrl($report, "/{$next}"), ['note' => 'Lagi.'])
            ->assertConflict()
            ->assertJsonPath('code', 'ABUSE_REPORT_CLOSED')
            ->assertJsonPath('status', $status->value);
    }

    // A late answer can still be noted, and changes nothing else.
    $this->postJson(abuseReportUrl($report, '/notes'), ['note' => 'Pelapor membalas.'])
        ->assertOk()
        ->assertJsonPath('data.report.status', $status->value)
        ->assertJsonPath('data.events.1.type', AbuseReportEventType::NoteAdded->value);

    expect(AuditEvent::query()->where('subject_id', $report->id)->pluck('metadata')->toJson())->not->toContain('Selesai')->not->toContain('membalas');
})->with([
    ['resolve', ['note' => 'Selesai.'], AbuseReportStatus::Actioned],
    ['dismiss', ['note' => 'Selesai.'], AbuseReportStatus::Dismissed],
]);

test('a duplicate points to an original that is not a duplicate itself', function (): void {
    [$original, $report, $third] = AbuseReport::factory()->count(3)->create();
    $url = abuseReportUrl($report, '/duplicate');

    foreach ([$report->id, (string) Str::uuid()] as $wrong) {
        $this->postJson($url, ['duplicate_of' => $wrong])->assertUnprocessable()->assertJsonValidationErrors('duplicate_of');
    }

    $this->postJson($url, ['duplicate_of' => $original->id])
        ->assertOk()
        ->assertJsonPath('data.report.status', 'duplicate')
        ->assertJsonPath('data.duplicate_of.reference', $original->reference);

    $this->postJson(abuseReportUrl($third, '/duplicate'), ['duplicate_of' => $report->id])->assertUnprocessable();
    $this->postJson($url, ['duplicate_of' => $original->id])->assertConflict()->assertJsonPath('code', 'ABUSE_REPORT_CLOSED');
});

test('with the flag off the queue is not there', function (): void {
    $report = AbuseReport::factory()->create();
    enableAbuseReports(false);

    $this->getJson('/api/v1/admin/abuse-reports')->assertNotFound();
    $this->getJson(abuseReportUrl($report))->assertNotFound();
    $this->postJson(abuseReportUrl($report, '/triage'))->assertNotFound();
    $this->getJson('/api/v1/app/pilot-limits')->assertOk()->assertJsonPath('data.abuse_reports.enabled', false);
});

test('an admin whose double click loses the race gets the report of the first', function (): void {
    $winner = null;
    // The other request commits right after this one looked for its key.
    DB::listen(function (QueryExecuted $query) use (&$winner): void {
        if ($winner === null && str_starts_with($query->sql, 'select') && str_contains($query->sql, 'submission_key')) {
            $winner = AbuseReport::factory()->make(['submission_key' => $query->bindings[0]]);
            $winner->save();
        }
    });

    $this->postJson('/api/v1/admin/abuse-reports', ['source' => 'admin', 'category' => 'spam', 'target_url' => 'contoh.example'], ['Idempotency-Key' => 'k1'])
        ->assertCreated()
        ->assertJsonPath('data.report.id', $winner->id);

    expect(AbuseReport::query()->count())->toBe(1);
});
