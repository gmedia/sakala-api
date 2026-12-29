<?php

declare(strict_types=1);

use App\Actions\Agent\ExpireAgentCommandsAction;
use App\Enums\AgentCommandType;
use App\Enums\DatabaseExportStatus;
use App\Enums\ProjectStatus;
use App\Enums\UserRole;
use App\Models\AgentCommand;
use App\Models\AuditEvent;
use App\Models\DatabaseExport;
use App\Models\Project;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Agent\AgentCommandPayloadMaterializer;
use App\Services\Database\DatabaseCommandService;
use App\Services\Database\DatabaseExportStorage;
use App\Support\Database\DatabaseAudit;
use App\Support\Database\DatabaseExportFailure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Queue\Events\JobQueued;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

/*
 * What happens to an export after it was asked for: the node's reports,
 * suspensions, deletions, and the sweep that has the last word.
 */

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->bucket = enableDatabaseExports();
    $this->team = databaseTeam();
    $this->database = databaseIn($this->team['workspace'], exportNode(), ['name' => 'Toko Buku']);
    Notification::fake();
});

/** An export asked for by the owner. */
function askedExport(object $test): DatabaseExport
{
    requestExport($test->database, $test->team['owner'])->assertAccepted();

    return DatabaseExport::query()->open()->sole();
}

/** A ready export whose object is in the bucket. */
function storedExport(object $test, array $state = []): DatabaseExport
{
    $export = DatabaseExport::factory()->of($test->database)->create(['created_at' => now()->subHour(), ...$state]);
    $test->bucket->keys[$export->object_key] = true;

    return $export;
}

test('a finished export is ready, and nothing keeps the URL it was uploaded with', function (): void {
    $export = askedExport($this);
    claimExport($export);
    expect($export->refresh()->status)->toBe(DatabaseExportStatus::Running)->and($export->started_at)->not->toBeNull();

    $command = completeExport($export);

    expect($export->refresh()->status)->toBe(DatabaseExportStatus::Ready)
        ->and($export->size_bytes)->toBe(184_123_456)
        ->and($export->sha256)->toBe(str_repeat('ab', 32))
        ->and($command->payload)->not->toHaveKey(AgentCommandPayloadMaterializer::UPLOAD_URL_KEY)
        ->and(AuditEvent::query()->where('action', DatabaseAudit::EXPORT_READY)->sole()->metadata)->toMatchArray(['export_id' => $export->id]);
});

test('only the node that was asked can report, and only with the matching object', function (array $result): void {
    $export = askedExport($this);
    $command = claimExport($export);
    $this->bucket->keys[$export->object_key] = true;

    $this->withHeaders(databaseNodeHeaders(exportNode()))
        ->postJson("/api/agent/v1/commands/{$command->id}/complete", ['result' => []])
        ->assertConflict();
    expect($export->refresh()->status)->toBe(DatabaseExportStatus::Running);

    completeExport($export, $result);

    expect($export->refresh()->status)->toBe(DatabaseExportStatus::Failed)
        ->and($export->error_code)->toBe(DatabaseExportFailure::RESULT_INVALID)
        ->and($this->bucket->keys)->toBe([]);
})->with([
    'another object' => [['object_key' => 'e1798498800-'.str_repeat('a', 32).'.dump']],
    'another database' => [['database' => 'p_other']],
    'too large' => [['size_bytes' => 536_870_913]],
    'empty' => [['size_bytes' => 0]],
    'no checksum' => [['sha256' => 'abc']],
]);

test('every failure an agent can report ends the export with a message of its own language', function (array $report): void {
    $export = askedExport($this);
    claimExport($export);

    $command = failExport($export, $report['error_code'], $report['error_message']);
    $export->refresh();

    expect($export->status)->toBe(DatabaseExportStatus::Failed)
        ->and($export->error_code)->toBe($report['error_code'])
        // An attempt whose dump never ran does not count.
        ->and($export->started_at === null)->toBe(DatabaseExportFailure::dumpNeverRan($report['error_code']))
        ->and($command->payload)->not->toHaveKey(AgentCommandPayloadMaterializer::UPLOAD_URL_KEY);

    exportSession($this->team['owner']);
    $message = $this->getJson(exportsUrl($this->database))->assertJsonPath('data.export.status', 'failed')->json('data.export.failure.message');
    expect($message)->toBe(DatabaseExportFailure::message($report['error_code']))->not->toContain($report['error_message']);
})->with(fn (): array => collect(json_decode((string) file_get_contents(dirname(__DIR__, 4).'/Fixtures/agent-protocol-v4/failures/database-export-failures.json'), true))
    ->mapWithKeys(static fn (array $failure): array => [$failure['body']['error_code'] => [$failure['body']]])->all());

test('an export no node claims, or whose node goes silent, ends by itself', function (bool $claimed): void {
    $export = askedExport($this);
    if ($claimed) {
        claimExport($export);
    }

    $this->travel(2)->hours();
    app(ExpireAgentCommandsAction::class)->handle();

    expect($export->refresh()->status)->toBe(DatabaseExportStatus::Failed)
        ->and($export->started_at === null)->toBe(! $claimed)
        ->and(exportCommand($export)->payload)->not->toHaveKey(AgentCommandPayloadMaterializer::UPLOAD_URL_KEY);
})->with(['never claimed' => false, 'silent node' => true]);

test('a result that comes after the export was deleted brings nothing back, and its object goes', function (): void {
    $export = askedExport($this);
    claimExport($export);
    exportSession($this->team['owner']);
    $this->deleteJson(exportsUrl($this->database, "/{$export->id}"))->assertOk();

    // The upload finished just before the node saw the cancellation.
    $this->bucket->keys[$export->object_key] = true;
    completeExport($export);

    expect($export->refresh()->status)->toBe(DatabaseExportStatus::Deleted)->and($this->bucket->keys)->toBe([]);
});

test('the upload URL and its signature are redacted from what the node reports', function (): void {
    $export = askedExport($this);
    $command = claimExport($export);
    $url = app(DatabaseCommandService::class)->uploadUrlOf($command);
    parse_str((string) parse_url((string) $url, PHP_URL_QUERY), $query);

    $this->withHeaders(databaseNodeHeaders($command->agentNode))
        ->postJson("/api/agent/v1/commands/{$command->id}/logs", ['logs' => [[
            'stream' => 'stderr',
            'message' => "PUT {$url} failed; signature {$query['X-Amz-Signature']}",
            'recorded_at' => now()->toIso8601String(),
        ]]])
        ->assertOk();
    failExport($export, 'database_export_upload_failed', "PUT {$url}");

    $written = json_encode([
        DB::table('agent_command_reports')->get(),
        AgentCommand::query()->get(),
        AuditEvent::query()->get(),
        $export->refresh(),
    ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

    expect($written)->toContain('[REDACTED]')->not->toContain($query['X-Amz-Signature'])->not->toContain((string) $url);
});

test('neither URL reaches a queue payload or the log', function (): void {
    $seen = [];
    Notification::swap(app(ChannelManager::class));
    Event::listen(JobQueued::class, function (JobQueued $event) use (&$seen): void {
        $seen[] = $event->payload;
    });
    Log::listen(function ($message) use (&$seen): void {
        $seen[] = $message->message.json_encode($message->context);
    });
    config()->set('queue.default', 'database');

    $export = askedExport($this);
    $command = exportCommand($export);
    $upload = (string) app(DatabaseCommandService::class)->uploadUrlOf($command);
    claimExport($export);
    completeExport($export);
    $this->travel(1)->minutes();
    exportSession($this->team['owner']);
    $link = $this->postJson(exportsUrl($this->database, "/{$export->id}/link"))->assertOk()->json('data.url');
    $this->deleteJson(exportsUrl($this->database, "/{$export->id}"))->assertOk();

    $all = implode("\n", array_map('strval', $seen)).json_encode(DB::table('jobs')->get());
    foreach ([$upload, $link] as $url) {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        expect($all)->not->toContain($query['X-Amz-Signature']);
    }
    expect($all)->toContain('DeleteDatabaseExportObjectJob')->not->toContain($export->object_key);
});

test('suspending a project closes the exports of its workspace, whatever they are doing', function (): void {
    $admin = $this->team['admin'];
    $ready = storedExport($this);
    $project = Project::factory()->inWorkspace($this->team['workspace'])->create();
    suspendedProject($admin, $project);
    exportSession($this->team['owner']);

    $this->postJson(exportsUrl($this->database))->assertConflict()->assertJsonPath('code', 'DATABASE_EXPORTS_SUSPENDED');
    $this->postJson(exportsUrl($this->database, "/{$ready->id}/link"))->assertConflict()->assertJsonPath('code', 'DATABASE_EXPORTS_SUSPENDED');
    $this->getJson(exportsUrl($this->database))->assertJsonPath('data.refusal.code', 'DATABASE_EXPORTS_SUSPENDED');

    // Deleting the project is no way around it.
    $project->refresh()->delete();
    $this->postJson(exportsUrl($this->database, "/{$ready->id}/link"))->assertConflict();
});

test('an export that finishes after the suspension is not kept', function (): void {
    $export = askedExport($this);
    claimExport($export);
    $this->bucket->keys[$export->object_key] = true;
    suspendedProject($this->team['admin'], Project::factory()->inWorkspace($this->team['workspace'])->create());

    completeExport($export);

    expect($export->refresh()->error_code)->toBe(DatabaseExportFailure::BLOCKED)->and($this->bucket->keys)->toBe([]);
});

test('lifting the last suspension opens the exports again, an earlier one does not', function (): void {
    $admin = User::factory()->create(['role' => UserRole::Admin]);
    $projects = Project::factory()->count(2)->inWorkspace($this->team['workspace'])->create()->each(fn (Project $project) => suspendedProject($admin, $project));
    exportSession($admin);
    $blocked = fn (): bool => $this->team['workspace']->refresh()->database_exports_blocked_at !== null;

    $this->postJson("/api/v1/admin/projects/{$projects[0]->id}/unsuspend", ['reason' => 'Sudah bersih.'])->assertAccepted();
    expect($blocked())->toBeTrue();
    $this->postJson("/api/v1/admin/projects/{$projects[1]->id}/unsuspend", ['reason' => 'Sudah bersih.'])->assertAccepted();
    expect($blocked())->toBeFalse();
});

test('an operator opens them when the suspended project is gone', function (): void {
    $workspace = $this->team['workspace'];
    $workspace->forceFill(['database_exports_blocked_at' => now()])->save();

    $this->artisan('database-exports:unblock', ['workspace' => $workspace->id])->assertFailed();
    $this->artisan('database-exports:unblock', ['workspace' => (string) Str::uuid7(), '--reason' => 'x'])->assertFailed();

    // A suspension still in place is lifted, not gone around.
    $suspended = Project::factory()->create(['workspace_id' => $workspace->id, 'status' => ProjectStatus::Suspended]);
    $this->artisan('database-exports:unblock', ['workspace' => $workspace->id, '--reason' => 'x'])->assertFailed();
    expect($workspace->refresh()->database_exports_blocked_at)->not->toBeNull();

    $suspended->delete();
    $this->artisan('database-exports:unblock', ['workspace' => $workspace->id, '--reason' => 'Banding diterima'])->assertSuccessful();
    expect($workspace->refresh()->database_exports_blocked_at)->toBeNull()
        ->and(AuditEvent::query()->where('action', DatabaseAudit::EXPORTS_UNBLOCKED)->sole()->metadata)->toMatchArray(['reason' => 'Banding diterima']);
});

test('deleting the database takes its file along and stops a running export', function (): void {
    $running = askedExport($this);
    claimExport($running);
    $ready = storedExport($this);
    exportSession($this->team['owner']);

    $this->deleteJson("/api/v1/app/workspaces/{$this->database->workspace_id}/databases/{$this->database->id}", ['name' => $this->database->name])->assertSuccessful();

    expect($ready->refresh()->deletion_reason?->value)->toBe('database_deleted')
        ->and($running->refresh()->deletion_reason?->value)->toBe('database_deleted')
        ->and(exportCommand($running)->cancel_requested_at)->not->toBeNull()
        ->and($this->bucket->keys)->toBe([]);

    // What the stopped export still uploads goes too, after the database itself is gone.
    $this->bucket->keys[$running->object_key] = true;
    completeExport($running);
    expect($this->bucket->keys)->toBe([]);
});

test('moving a project out of a class seat ends the exports of its database, and keeps a block', function (): void {
    Http::fake();
    config(['sakala.learn.enabled' => true]);
    $teacher = User::factory()->create();
    $classroom = learnClassroom($teacher, learnHost($teacher));
    $participant = User::factory()->create();
    $seat = learnJoin($participant, learnJoinToken($teacher, $classroom));
    $personal = Workspace::query()->where('personal_user_id', $participant->id)->sole();
    $project = learnRunningProject($seat, $participant);
    $this->database = databaseIn($seat, $this->database->node, ['size_bytes' => 1]);
    attachDatabase($this->database, $project);
    $ready = storedExport($this);
    $seat->forceFill(['database_exports_blocked_at' => now()])->save();
    exportSession($participant);

    $this->postJson("/api/v1/app/projects/{$project->id}/move-to-personal")->assertOk();

    expect($this->database->refresh()->workspace_id)->toBe($personal->id)
        ->and($ready->refresh()->deletion_reason?->value)->toBe('database_moved')
        ->and($this->bucket->keys)->toBe([])
        ->and($personal->refresh()->database_exports_blocked_at)->not->toBeNull();
});

test('the staff of a class cannot export the database of a seat', function (): void {
    config(['sakala.learn.enabled' => true]);
    $teacher = User::factory()->create();
    $classroom = learnClassroom($teacher, learnHost($teacher));
    $participant = User::factory()->create();
    $database = databaseIn(learnJoin($participant, learnJoinToken($teacher, $classroom)), $this->database->node);
    $export = DatabaseExport::factory()->of($database)->create(['created_at' => now()->subHour()]);

    exportSession($teacher);
    $this->postJson(exportsUrl($database))->assertForbidden();
    $this->postJson(exportsUrl($database, "/{$export->id}/link"))->assertForbidden();
});

test('the sweep deletes files past their time and objects nobody knows, with the feature off and the node gone', function (): void {
    config()->set('sakala.database_exports.enabled', false);
    $this->travelTo(now()->startOfSecond());
    $expired = storedExport($this, ['expires_at' => now()->subMinute()]);
    $kept = storedExport($this);
    $failed = storedExport($this, ['status' => DatabaseExportStatus::Failed, 'error_code' => 'database_export_timeout', 'updated_at' => now()->subMinute()]);
    $stray = DatabaseExportStorage::newKey(now()->addHour()->toImmutable());
    $this->bucket->keys[$stray] = true;
    $this->database->node->update(['last_seen_at' => now()->subDay()]);

    $this->artisan('database-exports:sweep')->assertSuccessful();

    expect(array_keys($this->bucket->keys))->toBe([$kept->object_key])
        ->and($expired->refresh()->deletion_reason?->value)->toBe('expired')
        ->and($expired->object_deleted_at)->not->toBeNull()
        ->and($failed->refresh()->object_deleted_at)->not->toBeNull()
        ->and($kept->refresh()->status)->toBe(DatabaseExportStatus::Ready);
});

test('a bucket that does not answer loses nothing: the next sweep deletes the file', function (): void {
    $export = storedExport($this);
    $this->bucket->down = true;
    exportSession($this->team['owner']);

    // The owner's request does not depend on the bucket.
    $this->deleteJson(exportsUrl($this->database, "/{$export->id}"))->assertOk()->assertJsonPath('data.status', 'deleted');
    expect($export->refresh()->object_deleted_at)->toBeNull()->and($this->bucket->keys)->toHaveCount(1);

    $this->bucket->down = false;
    $this->travel(15)->minutes();
    $this->artisan('database-exports:sweep')->assertSuccessful();
    expect($export->refresh()->object_deleted_at)->not->toBeNull()->and($this->bucket->keys)->toBe([]);
});

test('old rows are pruned only once their object is known to be gone', function (): void {
    $gone = storedExport($this, ['status' => DatabaseExportStatus::Deleted, 'deletion_reason' => 'expired', 'object_deleted_at' => now()->subDays(100)]);
    $unknown = storedExport($this, ['status' => DatabaseExportStatus::Deleted, 'deletion_reason' => 'expired', 'updated_at' => now()->subDays(100)]);

    $this->artisan('database-exports:sweep')->assertSuccessful();

    expect(DatabaseExport::query()->pluck('id')->all())->toBe([$unknown->id])->and($gone->fresh())->toBeNull();
});

test('before a downgrade every file and command goes, once the feature is off', function (): void {
    $this->artisan('database-exports:delete-all', ['--force' => true])->assertFailed();

    $export = askedExport($this);
    claimExport($export);
    storedExport($this);
    config()->set('sakala.database_exports.enabled', false);

    // The node still runs one: it is asked to stop, and the command says to run again.
    $this->artisan('database-exports:delete-all', ['--force' => true])->assertFailed();
    expect($this->bucket->keys)->toBe([])->and(exportCommand($export)->cancel_requested_at)->not->toBeNull();

    failExport($export, 'AGENT_COMMAND_CANCELLED');
    $this->artisan('database-exports:delete-all', ['--force' => true])->assertSuccessful();
    expect(AgentCommand::query()->where('type', AgentCommandType::ExportDatabase)->exists())->toBeFalse()
        ->and(DatabaseExport::query()->whereNotIn('status', ['deleted', 'failed'])->exists())->toBeFalse();
});

test('the personal data export names the databases, without their contents or credentials', function (): void {
    $user = User::factory()->create();
    $personal = Workspace::query()->where('personal_user_id', $user->id)->first() ?? Workspace::factory()->ownedBy($user)->create(['personal_user_id' => $user->id]);
    $database = databaseIn($personal, $this->database->node, ['size_bytes' => 4_096]);
    exportSession($user);

    $response = $this->getJson('/api/v1/auth/account/export')->assertOk();

    expect($response->json('data.databases'))->toHaveCount(1)
        ->and($response->json('data.databases.0'))->toMatchArray(['id' => $database->id, 'name' => $database->name, 'size_bytes' => 4_096])
        ->and($response->getContent())->not->toContain((string) $database->password);
});
