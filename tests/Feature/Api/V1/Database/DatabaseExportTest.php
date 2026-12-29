<?php

declare(strict_types=1);

use App\Actions\Auth\ChangePasswordAction;
use App\Actions\Workspace\ChangeWorkspaceMemberRoleAction;
use App\Actions\Workspace\RespondToWorkspaceInvitationAction;
use App\Enums\AgentCommandType;
use App\Enums\DatabaseExportStatus;
use App\Enums\DatabaseStatus;
use App\Enums\WorkspaceRole;
use App\Models\AgentCommand;
use App\Models\AuditEvent;
use App\Models\DatabaseExport;
use App\Models\ManagedDatabase;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceInvitation;
use App\Models\WorkspaceMember;
use App\Notifications\Database\DatabaseExportAccessNotification;
use App\Notifications\Database\DatabaseExportNotification;
use App\Services\Agent\AgentCommandPayloadMaterializer;
use App\Services\Auth\SessionGeneration;
use App\Services\Database\DatabaseExportEligibility;
use App\Services\Database\DatabaseExportStorage;
use App\Support\Database\DatabaseAudit;
use App\Support\Formatting\ByteSize;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Notification;

/*
 * "Unduh isi database": who may ask for a file and take a link, and what a
 * request is refused for. What the node does with it is in
 * DatabaseExportLifecycleTest.
 */

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->bucket = enableDatabaseExports();
    $this->team = databaseTeam();
    $this->database = databaseIn($this->team['workspace'], exportNode(), ['name' => 'Toko Buku']);
    Notification::fake();
});

/** @return array<string, string> the signed query of a presigned URL */
function presignedQuery(string $url): array
{
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

    return $query;
}

test('an owner asks for an export, and the node gets a URL for that one object', function (): void {
    $this->freezeSecond();

    $response = requestExport($this->database, $this->team['owner'])
        ->assertAccepted()
        ->assertJsonPath('data.status', 'queued')
        ->assertJsonPath('data.size_bytes', null)
        ->assertJsonPath('data.requested_by.name', $this->team['owner']->name)
        ->assertJsonPath('data.expires_at', now()->addDay()->toAtomString())
        ->assertJsonPath('data.last_link', null);

    $export = DatabaseExport::query()->sole();
    $command = exportCommand($export);

    expect($command->type)->toBe(AgentCommandType::ExportDatabase)
        ->and($command->agent_node_id)->toBe($this->database->node_id)
        ->and($command->expires_at?->equalTo(now()->addHour()))->toBeTrue()
        ->and(DatabaseExportStorage::expiryOf($export->object_key))->toBe($export->expires_at->getTimestamp())
        // Encrypted at rest, and in no response.
        ->and((string) json_encode($command->payload))->not->toContain('X-Amz-Signature')
        ->and($response->getContent())->not->toContain($export->object_key);

    $payload = $this->withHeaders(databaseNodeHeaders($this->database->node))
        ->getJson('/api/agent/v1/commands')
        ->assertOk()
        ->json('data.0.payload');
    $fixture = json_decode((string) file_get_contents(base_path('tests/Fixtures/agent-protocol-v4/commands/export-database.json')), true)['data'][0]['payload'];

    expect(array_keys($payload))->toEqualCanonicalizing(array_keys($fixture))
        ->and($payload['limits'])->toBe($fixture['limits'])
        ->and($payload['database'])->toBe($this->database->pg_database)
        ->and($payload['role'])->toBe($this->database->pg_role)
        ->and($payload['upload_url'])->toStartWith(EXPORT_ENDPOINT.'/x-database-exports/'.$export->object_key.'?');

    $query = presignedQuery($payload['upload_url']);

    // The agent sends no other header, so nothing else may be signed.
    expect($query['X-Amz-SignedHeaders'])->toBe('host')
        ->and((int) $query['X-Amz-Expires'])->toBeBetween(5395, 5400)
        ->and(array_keys($query))->toEqualCanonicalizing(array_keys(presignedQuery($fixture['upload_url'])));
});

test('only an owner of the workspace asks for an export or takes a link, also not an admin', function (string $role, int $status, int $request, int $link, int $delete): void {
    $export = DatabaseExport::factory()->of($this->database)->create(['created_at' => now()->subMinute()]);
    exportSession($this->team[$role]);

    $this->getJson(exportsUrl($this->database))->assertStatus($status);
    $this->postJson(exportsUrl($this->database, "/{$export->id}/link"))->assertStatus($link);
    $this->postJson(exportsUrl($this->database))->assertStatus($request);

    $target = DatabaseExport::factory()->of($this->database)->create();
    $this->deleteJson(exportsUrl($this->database, "/{$target->id}"))->assertStatus($delete);
})->with([
    'owner' => ['owner', 200, 202, 200, 200],
    'member' => ['member', 200, 403, 403, 403],
    'viewer' => ['viewer', 403, 403, 403, 403],
    'outsider' => ['outsider', 403, 403, 403, 403],
    'admin who is no owner' => ['admin', 200, 403, 403, 200],
]);

test('the status says what the account may do', function (string $role, bool $canRequest, bool $canDelete): void {
    DatabaseExport::factory()->of($this->database)->create();
    exportSession($this->team[$role]);

    $this->getJson(exportsUrl($this->database))
        ->assertOk()
        ->assertJsonPath('data.can_request', $canRequest)
        ->assertJsonPath('data.can_delete', $canDelete)
        ->assertJsonPath('data.refusal', null)
        ->assertJsonPath('data.export.status', 'ready')
        ->assertJsonPath('data.limits', [
            'max_database_bytes' => 1_073_741_824,
            'max_file_bytes' => 536_870_912,
            'max_per_database' => 3,
            'max_per_workspace' => 5,
            'lifetime_hours' => 24,
        ]);
})->with([['owner', true, true], ['member', false, false], ['admin', false, true]]);

test('an access token never reaches the exports, whatever role its account has', function (): void {
    enableApiTokens();
    $token = $this->team['owner']->createToken('ci', ['*'])->plainTextToken;
    $export = DatabaseExport::factory()->of($this->database)->create();

    foreach ([['get', ''], ['post', ''], ['post', "/{$export->id}/link"], ['delete', "/{$export->id}"]] as [$method, $suffix]) {
        expect($this->withToken($token)->json($method, exportsUrl($this->database, $suffix))->status())->toBeIn([401, 403]);
    }

    expect($export->refresh()->status)->toBe(DatabaseExportStatus::Ready)
        ->and(DatabaseExport::query()->count())->toBe(1);
});

test('an export of another database is not found, and neither is a database of another workspace', function (): void {
    $other = databaseIn($this->team['workspace'], $this->database->node);
    $export = DatabaseExport::factory()->of($other)->create();
    $foreign = databaseIn(databaseTeam()['workspace'], $this->database->node);
    exportSession($this->team['owner']);

    $this->postJson(exportsUrl($this->database, "/{$export->id}/link"))->assertNotFound();
    $this->deleteJson(exportsUrl($this->database, "/{$export->id}"))->assertNotFound();
    $this->postJson("/api/v1/app/workspaces/{$this->database->workspace_id}/databases/{$foreign->id}/exports")->assertNotFound();
});

test('asking needs a recent confirmation', function (?int $secondsAgo): void {
    exportSession($this->team['owner'], $secondsAgo);

    $this->postJson(exportsUrl($this->database))
        ->assertForbidden()
        ->assertJsonPath('code', 'REAUTHENTICATION_REQUIRED')
        ->assertJsonPath('methods', ['password']);

    expect(DatabaseExport::query()->count())->toBe(0)
        ->and(AgentCommand::query()->count())->toBe(0);
})->with(['never confirmed' => null, 'too long ago' => 16 * 60]);

test('a link needs a confirmation made after the export was asked for, so a fresh stolen session gets none', function (): void {
    $this->travelTo(now()->startOfSecond());
    // The thief's session signed in a moment ago, which is enough to ask.
    requestExport($this->database, $this->team['owner'])->assertAccepted();
    $export = DatabaseExport::query()->sole();
    claimExport($export);
    completeExport($export);

    $this->travel(2)->minutes();
    exportSession($this->team['owner'], 120);
    $this->postJson(exportsUrl($this->database, "/{$export->id}/link"))
        ->assertForbidden()
        ->assertJsonPath('code', 'REAUTHENTICATION_REQUIRED');

    expect(AuditEvent::query()->where('action', DatabaseAudit::EXPORT_LINK_ISSUED)->exists())->toBeFalse()
        ->and($export->refresh()->last_link_at)->toBeNull();

    $this->actingAs($this->team['owner'])->postJson('/api/v1/auth/confirm', ['password' => 'password'])->assertOk();
    $this->postJson(exportsUrl($this->database, "/{$export->id}/link"))->assertOk();
});

/** Creates a way to confirm the account from inside `$user`'s session, as whoever holds that session could. */
dataset('credentials made inside a session', [
    'a first password on a GitHub or Google account' => [
        static function (User $user): void {
            $user->forceFill(['password' => null])->save();
        },
        static function (): array {
            test()->putJson('/api/v1/auth/password', ['password' => 'Kata-Sandi-Pencuri-9', 'password_confirmation' => 'Kata-Sandi-Pencuri-9'])->assertSuccessful();
            Notification::assertSentTo(auth()->user(), DatabaseExportAccessNotification::class);

            return ['password' => 'Kata-Sandi-Pencuri-9'];
        },
    ],
    'an authenticator of their own' => [
        static function (User $user): void {},
        static function (): null {
            $secret = test()->postJson('/api/v1/auth/two-factor')->assertSuccessful()->json('data.secret');
            // Marks the session as confirmed by itself.
            test()->postJson('/api/v1/auth/two-factor/confirm', ['code' => totpCode($secret)])->assertOk();

            return null;
        },
    ],
    'new recovery codes' => [
        static function (User $user): void {
            enrolInTwoFactor($user);
        },
        static fn (): array => ['recovery_code' => test()->postJson('/api/v1/auth/two-factor/recovery-codes')->assertOk()->json('data.recovery_codes.0')],
    ],
]);

test('a confirmation with a credential made inside the session gets no export for a day', function (Closure $prepare, Closure $create): void {
    $this->travelTo(now()->startOfSecond());
    $owner = $this->team['owner'];
    $prepare($owner);
    $owner = $owner->fresh();
    $export = DatabaseExport::factory()->of($this->database)->create(['requested_by' => $owner->id]);
    $this->travel(1)->minutes();
    exportSession($owner, 30);

    $confirmation = $create();
    $this->travel(1)->minutes();
    Auth::forgetGuards();
    session()->forget('password_hash_web');
    $this->actingAs($owner->fresh())->withSession([SessionGeneration::SESSION_KEY => $owner->fresh()->session_generation]);

    if ($confirmation !== null) {
        $this->postJson('/api/v1/auth/confirm', $confirmation)->assertOk();
    }

    $retryAt = $owner->fresh()->credentials_added_at?->addDay()->toAtomString();
    expect($retryAt)->not->toBeNull();

    $this->postJson(exportsUrl($this->database, "/{$export->id}/link"))
        ->assertConflict()
        ->assertJsonPath('code', 'DATABASE_EXPORT_CREDENTIALS_NEW')
        ->assertJsonPath('retry_at', $retryAt);
    $this->postJson(exportsUrl($this->database))->assertConflict()->assertJsonPath('code', 'DATABASE_EXPORT_CREDENTIALS_NEW');
    $this->getJson(exportsUrl($this->database))
        ->assertOk()
        ->assertJsonPath('data.refusal.code', 'DATABASE_EXPORT_CREDENTIALS_NEW')
        ->assertJsonPath('data.refusal.retry_at', $retryAt);

    expect(AuditEvent::query()->whereIn('action', [DatabaseAudit::EXPORT_REQUESTED, DatabaseAudit::EXPORT_LINK_ISSUED])->exists())->toBeFalse();

    // Another owner is not held up, and this one only for a day.
    $rules = app(DatabaseExportEligibility::class);
    expect($rules->accountRefusal(User::factory()->create(), $this->team['workspace']))->toBeNull()
        ->and($rules->accountRefusal($owner->fresh(), $this->team['workspace']))->not->toBeNull();
    $this->travel(24)->hours();
    expect($rules->accountRefusal($owner->fresh(), $this->team['workspace']))->toBeNull();
})->with('credentials made inside a session');

test('an account that another owner made an owner waits a day', function (Closure $makeOwner): void {
    $this->travelTo(now()->startOfSecond());
    config()->set('sakala.email_delivery_enabled', true);
    $second = User::factory()->create();
    addWorkspaceMember($this->team['workspace'], $second, WorkspaceRole::Owner);
    $account = User::factory()->create();
    $makeOwner($this->team['workspace'], $this->team['owner'], $account);
    // The day is for the others to act, so they all hear of it, whoever's session did it.
    Notification::assertSentTo([$this->team['owner'], $second], DatabaseExportAccessNotification::class, static fn (DatabaseExportAccessNotification $notice, array $channels): bool => in_array('mail', $channels, true) && $notice->ownerName === $account->name);
    Notification::assertNotSentTo($account, DatabaseExportAccessNotification::class);

    $export = DatabaseExport::factory()->of($this->database)->create(['created_at' => now()->subHour()]);
    exportSession($account);

    foreach (['', "/{$export->id}/link"] as $path) {
        $this->postJson(exportsUrl($this->database, $path))
            ->assertConflict()
            ->assertJsonPath('code', 'DATABASE_EXPORT_OWNER_NEW')
            ->assertJsonPath('retry_at', now()->addDay()->toAtomString());
    }

    $this->getJson(exportsUrl($this->database))->assertOk()->assertJsonPath('data.refusal.code', 'DATABASE_EXPORT_OWNER_NEW');
    expect(AuditEvent::query()->whereIn('action', [DatabaseAudit::EXPORT_REQUESTED, DatabaseAudit::EXPORT_LINK_ISSUED])->exists())->toBeFalse();

    $this->travel(24)->hours();
    exportSession($account);
    $this->getJson(exportsUrl($this->database))->assertOk()->assertJsonPath('data.refusal', null);
})->with([
    'by invitation' => [static function (Workspace $workspace, User $owner, User $account): void {
        $invitation = WorkspaceInvitation::query()->create([
            'workspace_id' => $workspace->id,
            'invited_by' => $owner->id,
            'email' => $account->email,
            'role' => WorkspaceRole::Owner,
            'token_hash' => WorkspaceInvitation::hashToken('undangan'),
            'expires_at' => now()->addDay(),
        ]);
        app(RespondToWorkspaceInvitationAction::class)->accept($account, $invitation, null);
    }],
    'by promotion' => [static function (Workspace $workspace, User $owner, User $account): void {
        $member = addWorkspaceMember($workspace, $account, WorkspaceRole::Member);
        app(ChangeWorkspaceMemberRoleAction::class)->handle($owner, $workspace, $member, WorkspaceRole::Owner);
    }],
]);

test('the notices about who can export later stay off with exports', function (): void {
    config()->set('sakala.database_exports.enabled', false);
    $account = User::factory()->create();
    $member = addWorkspaceMember($this->team['workspace'], $account, WorkspaceRole::Member);
    app(ChangeWorkspaceMemberRoleAction::class)->handle($this->team['owner'], $this->team['workspace'], $member, WorkspaceRole::Owner);
    app(ChangePasswordAction::class)->handle(User::factory()->create(['password' => null]), 'Kata-Sandi-Baru-9');

    Notification::assertSentTimes(DatabaseExportAccessNotification::class, 0);
    // The wait itself counts from here, also when exports are turned on later.
    expect($member->fresh()->owner_since)->not->toBeNull();
});

test('changing an existing password does not hold up exports', function (): void {
    exportSession($this->team['owner']);
    $this->putJson('/api/v1/auth/password', ['current_password' => 'password', 'password' => 'Kata-Sandi-Baru-9', 'password_confirmation' => 'Kata-Sandi-Baru-9'])->assertSuccessful();

    expect($this->team['owner']->fresh()->credentials_added_at)->toBeNull();
});

test('no link leads to a file the storage does not have or cannot serve', function (): void {
    $export = DatabaseExport::factory()->of($this->database)->create(['created_at' => now()->subHour()]);
    exportSession($this->team['owner']);

    $this->bucket->down = true;
    $this->postJson(exportsUrl($this->database, "/{$export->id}/link"))
        ->assertServiceUnavailable()
        ->assertJsonPath('code', 'DATABASE_EXPORT_STORAGE_UNAVAILABLE');

    $this->bucket->down = false;
    $this->bucket->lost = [$export->object_key];
    $this->postJson(exportsUrl($this->database, "/{$export->id}/link"))
        ->assertGone()
        ->assertJsonPath('code', 'DATABASE_EXPORT_GONE');

    expect($export->refresh()->first_link_at)->toBeNull()
        ->and(AuditEvent::query()->where('action', DatabaseAudit::EXPORT_LINK_ISSUED)->exists())->toBeFalse();
    Notification::assertNothingSent();
});

test('the link downloads one file for five minutes, and is recorded without being written down', function (): void {
    $this->travelTo(now()->startOfSecond());
    $second = User::factory()->create();
    addWorkspaceMember($this->team['workspace'], $second, WorkspaceRole::Owner);
    $export = DatabaseExport::factory()->of($this->database)->create(['created_at' => now()->subHour(), 'requested_by' => $second->id]);
    exportSession($this->team['owner']);

    $response = $this->postJson(exportsUrl($this->database, "/{$export->id}/link"))
        ->assertOk()
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertJsonPath('data.expires_at', now()->addMinutes(5)->toAtomString())
        ->assertJsonPath('data.sha256', $export->sha256);
    $url = $response->json('data.url');
    $query = presignedQuery($url);

    expect($url)->toStartWith(EXPORT_ENDPOINT.'/x-database-exports/'.$export->object_key.'?')
        ->and((int) $query['X-Amz-Expires'])->toBeBetween(295, 300)
        ->and($query['response-content-disposition'])->toMatch('/^attachment; filename="toko-buku-\d{4}-\d{2}-\d{2}\.dump"$/');

    $audit = AuditEvent::query()->where('action', DatabaseAudit::EXPORT_LINK_ISSUED)->sole();
    expect($audit->actor_id)->toBe((string) $this->team['owner']->id)
        ->and($audit->metadata)->toMatchArray(['export_id' => $export->id, 'first' => true]);

    // Not in the audit trail, the export, or what the owners are told.
    $written = json_encode([AuditEvent::query()->get(), DatabaseExport::query()->get()], JSON_THROW_ON_ERROR);
    expect($written)->not->toContain($query['X-Amz-Signature'])->not->toContain($export->object_key);

    foreach ([$this->team['owner'], $second] as $owner) {
        Notification::assertSentTo($owner, DatabaseExportNotification::class, function (DatabaseExportNotification $notice) use ($owner, $export, $query): bool {
            $said = serialize($notice).json_encode($notice->toArray($owner)).$notice->toMail($owner)->render();

            return ! str_contains($said, $export->object_key) && ! str_contains($said, $query['X-Amz-Signature']) && str_contains($said, 'Toko Buku');
        });
    }
    Notification::assertNotSentTo($this->team['member'], DatabaseExportNotification::class);

    // A second link is recorded too, and tells nobody again.
    $this->postJson(exportsUrl($this->database, "/{$export->id}/link"))->assertOk();
    expect(AuditEvent::query()->where('action', DatabaseAudit::EXPORT_LINK_ISSUED)->count())->toBe(2);
    Notification::assertSentToTimes($second, DatabaseExportNotification::class, 1);

    $this->getJson(exportsUrl($this->database))->assertJsonPath('data.export.last_link.by.name', $this->team['owner']->name);
});

test('a link never outlives the file', function (): void {
    $this->travelTo(now()->startOfSecond());
    $export = DatabaseExport::factory()->of($this->database)->create(['created_at' => now()->subDay(), 'expires_at' => now()->addMinute()]);
    exportSession($this->team['owner']);

    $this->postJson(exportsUrl($this->database, "/{$export->id}/link"))
        ->assertOk()
        ->assertJsonPath('data.expires_at', $export->expires_at->toAtomString());
});

test('an owner who lost the role gets no link for the export they asked for', function (): void {
    $former = User::factory()->create();
    addWorkspaceMember($this->team['workspace'], $former, WorkspaceRole::Owner);
    $export = DatabaseExport::factory()->of($this->database)->create(['requested_by' => $former->id, 'created_at' => now()->subMinute()]);
    exportSession($former);
    WorkspaceMember::query()->where('user_id', $former->id)->where('workspace_id', $this->database->workspace_id)->delete();

    $this->postJson(exportsUrl($this->database, "/{$export->id}/link"))->assertForbidden();
});

test('there is no link for a file that is not there', function (array $state, int $status, string $code): void {
    $export = DatabaseExport::factory()->of($this->database)->create(['created_at' => now()->subHour(), ...$state]);
    exportSession($this->team['owner']);

    $this->postJson(exportsUrl($this->database, "/{$export->id}/link"))->assertStatus($status)->assertJsonPath('code', $code);
})->with([
    'queued' => [['status' => 'queued'], 409, 'DATABASE_EXPORT_NOT_READY'],
    'running' => [['status' => 'running'], 409, 'DATABASE_EXPORT_NOT_READY'],
    'failed' => [['status' => 'failed', 'error_code' => 'database_export_timeout'], 409, 'DATABASE_EXPORT_NOT_READY'],
    'deleted' => [['status' => 'deleted', 'deletion_reason' => 'requested'], 410, 'DATABASE_EXPORT_GONE'],
    'past its time, before the sweep' => [['expires_at' => '2026-01-01 00:00:00'], 410, 'DATABASE_EXPORT_GONE'],
]);

test('every owner is told that an export was asked for', function (): void {
    $second = User::factory()->create();
    addWorkspaceMember($this->team['workspace'], $second, WorkspaceRole::Owner);

    requestExport($this->database, $this->team['owner'])->assertAccepted();

    Notification::assertSentTo([$this->team['owner'], $second], DatabaseExportNotification::class);
    Notification::assertNotSentTo([$this->team['member'], $this->team['viewer'], $this->team['admin']], DatabaseExportNotification::class);
});

test('a workspace has one export at a time', function (): void {
    $other = databaseIn($this->team['workspace'], $this->database->node);
    requestExport($this->database, $this->team['owner'])->assertAccepted();

    requestExport($this->database, $this->team['owner'])->assertConflict()->assertJsonPath('code', 'DATABASE_EXPORT_IN_PROGRESS');
    requestExport($other, $this->team['owner'])->assertConflict()->assertJsonPath('code', 'DATABASE_EXPORT_IN_PROGRESS');
    expect(AgentCommand::query()->count())->toBe(1);

    // Another workspace is not affected.
    $elsewhere = databaseTeam();
    requestExport(databaseIn($elsewhere['workspace'], $this->database->node), $elsewhere['owner'])->assertAccepted();
});

test('a new export replaces the file the workspace has, also of another database', function (): void {
    $other = databaseIn($this->team['workspace'], $this->database->node);
    $previous = DatabaseExport::factory()->of($other)->create();
    $this->bucket->keys = [$previous->object_key => true];

    requestExport($this->database, $this->team['owner'])->assertAccepted();

    expect($previous->refresh()->status)->toBe(DatabaseExportStatus::Deleted)
        ->and($previous->deletion_reason?->value)->toBe('replaced')
        ->and($previous->object_deleted_at)->not->toBeNull()
        ->and($this->bucket->keys)->toBe([]);
});

test('three attempts of a database and five of a workspace in 24 hours, also failed ones whose dump ran', function (): void {
    $this->travelTo(now()->startOfSecond());
    $attempt = fn (ManagedDatabase $database, int $hoursAgo, array $state = []) => DatabaseExport::factory()->of($database)->create([
        'status' => DatabaseExportStatus::Failed,
        'error_code' => 'database_export_timeout',
        'created_at' => now()->subHours($hoursAgo),
        'object_deleted_at' => now(),
        ...$state,
    ]);
    // Neither out of the window nor never started counts.
    $attempt($this->database, 25);
    $attempt($this->database, 3, ['started_at' => null, 'error_code' => 'database_admin_unavailable']);
    $attempt($this->database, 20);
    $attempt($this->database, 10);
    exportSession($this->team['owner']);
    $this->getJson(exportsUrl($this->database))->assertJsonPath('data.refusal', null);

    $attempt($this->database, 5);
    requestExport($this->database, $this->team['owner'])
        ->assertStatus(429)
        ->assertJsonPath('code', 'DATABASE_EXPORT_LIMIT_REACHED')
        ->assertJsonPath('scope', 'database')
        ->assertJsonPath('limit', 3)
        ->assertJsonPath('retry_at', now()->addHours(4)->toAtomString());

    $second = databaseIn($this->team['workspace'], $this->database->node);
    requestExport($second, $this->team['owner'])->assertAccepted();
    DatabaseExport::query()->open()->delete();

    $attempt($second, 2);
    $attempt($second, 1);
    requestExport($second, $this->team['owner'])->assertStatus(429)->assertJsonPath('scope', 'workspace')->assertJsonPath('limit', 5);
});

test('space for the largest file is reserved for every export that runs', function (): void {
    foreach (range(1, 3) as $_) {
        $database = databaseIn(databaseTeam()['workspace'], $this->database->node);
        $running = DatabaseExport::factory()->of($database)->queued()->create();
    }

    requestExport($this->database, $this->team['owner'])->assertConflict()->assertJsonPath('code', 'DATABASE_EXPORT_STORAGE_FULL');

    // A finished one takes only its own size.
    $running->update(['status' => DatabaseExportStatus::Ready, 'size_bytes' => 1]);
    requestExport($this->database, $this->team['owner'])->assertConflict();
    $running->update(['size_bytes' => 0]);
    requestExport($this->database, $this->team['owner'])->assertAccepted();
});

test('the size, the status, and the node of the database are checked first', function (array $database, string $code): void {
    $this->database->update($database);

    requestExport($this->database, $this->team['owner'])->assertConflict()->assertJsonPath('code', $code);
    $this->getJson(exportsUrl($this->database))->assertJsonPath('data.refusal.code', $code);
    expect(AgentCommand::query()->count())->toBe(0);
})->with([
    'being created' => [['status' => DatabaseStatus::Provisioning], 'DATABASE_NOT_READY'],
    'being deleted' => [['status' => DatabaseStatus::Deleting], 'DATABASE_NOT_READY'],
    'too large' => [['size_bytes' => 1300 * ByteSize::BYTES_PER_MEGABYTE], 'DATABASE_EXPORT_TOO_LARGE'],
]);

test('a locked database can be exported, and one that is also too large says whom to ask', function (): void {
    $this->database->update(['status' => DatabaseStatus::Locked, 'size_bytes' => 1025 * ByteSize::BYTES_PER_MEGABYTE]);
    $message = requestExport($this->database, $this->team['owner'])->assertConflict()->assertJsonPath('locked', true)->json('message');
    expect($message)->toContain('Hubungi admin Sakala');

    $this->database->update(['size_bytes' => 513 * ByteSize::BYTES_PER_MEGABYTE]);
    requestExport($this->database, $this->team['owner'])->assertAccepted();
});

test('nothing is asked of a node that cannot export, or whose storage is not the one the key is for', function (array $node): void {
    $this->database->node->update($node);

    requestExport($this->database, $this->team['owner'])->assertConflict()->assertJsonPath('code', 'DATABASE_EXPORT_UNAVAILABLE');
    expect(AgentCommand::query()->count())->toBe(0);
})->with([
    'older agent' => [['capabilities' => [AgentCommandType::MANAGED_POSTGRES_CAPABILITY, AgentCommandType::MANAGED_S3_CAPABILITY]]],
    'no storage reported' => [['metadata' => []]],
    'another endpoint' => [['metadata' => ['object_storage' => ['endpoint' => 'https://s3.lain.test', 'region' => 'us-east-1', 'capacity_mb' => 10]]]],
]);

test('off, outside the pilot, or without two-factor authentication or a bucket, the endpoints do not exist', function (array $config): void {
    config($config);
    $export = DatabaseExport::factory()->of($this->database)->create();
    exportSession($this->team['owner']);

    $this->getJson(exportsUrl($this->database))->assertNotFound();
    $this->postJson(exportsUrl($this->database))->assertNotFound();
    $this->postJson(exportsUrl($this->database, "/{$export->id}/link"))->assertNotFound();
    $this->getJson("/api/v1/app/pilot-limits?workspace_id={$this->database->workspace_id}")->assertOk()->assertJsonPath('data.database_exports.enabled', false);

    // A file that is still there can be deleted.
    $this->deleteJson(exportsUrl($this->database, "/{$export->id}"))->assertOk()->assertJsonPath('data.status', 'deleted');
})->with([
    'off' => [['sakala.database_exports.enabled' => false]],
    'another workspace is the pilot' => [['sakala.database_exports.workspace_ids' => '019a0000-0000-7000-8000-000000000099']],
    'two-factor off' => [['sakala.two_factor.enabled' => false]],
    'no key' => [['filesystems.disks.database_exports.secret' => null]],
]);

test('the pilot list opens the feature for its workspaces', function (): void {
    config()->set('sakala.database_exports.workspace_ids', '019a0000-0000-7000-8000-000000000099, '.$this->database->workspace_id);
    exportSession($this->team['owner']);

    $this->getJson(exportsUrl($this->database))->assertOk()->assertJsonPath('data.export', null);
    $this->getJson("/api/v1/app/pilot-limits?workspace_id={$this->database->workspace_id}")->assertJsonPath('data.database_exports.enabled', true);
});

test('deleting stops an export nobody claimed at once, and asks the node to stop one it runs', function (): void {
    requestExport($this->database, $this->team['owner'])->assertAccepted();
    $queued = DatabaseExport::query()->sole();

    $this->deleteJson(exportsUrl($this->database, "/{$queued->id}"))->assertOk()->assertJsonPath('data.deletion.reason', 'requested');
    expect(exportCommand($queued)->status->value)->toBe('Cancelled')
        ->and(exportCommand($queued)->payload)->not->toHaveKey(AgentCommandPayloadMaterializer::UPLOAD_URL_KEY);

    requestExport($this->database, $this->team['owner'])->assertAccepted();
    $running = DatabaseExport::query()->open()->sole();
    claimExport($running);
    exportSession($this->team['owner']);
    $this->deleteJson(exportsUrl($this->database, "/{$running->id}"))->assertOk();
    expect(exportCommand($running)->cancel_requested_at)->not->toBeNull();

    // Deleting again changes nothing.
    $audits = AuditEvent::query()->where('action', DatabaseAudit::EXPORT_DELETED)->count();
    $this->deleteJson(exportsUrl($this->database, "/{$running->id}"))->assertOk();
    expect(AuditEvent::query()->where('action', DatabaseAudit::EXPORT_DELETED)->count())->toBe($audits);
});

test('asking and taking links are limited per hour', function (): void {
    config()->set('sakala.rate_limits.database_export', 1);
    config()->set('sakala.rate_limits.database_export_link', 2);
    $export = DatabaseExport::factory()->of($this->database)->create(['created_at' => now()->subMinute()]);
    exportSession($this->team['owner']);

    $this->postJson(exportsUrl($this->database, "/{$export->id}/link"))->assertOk();
    $this->postJson(exportsUrl($this->database, "/{$export->id}/link"))->assertOk();
    $this->postJson(exportsUrl($this->database, "/{$export->id}/link"))->assertTooManyRequests();

    $this->postJson(exportsUrl($this->database))->assertAccepted();
    $this->postJson(exportsUrl($this->database))->assertTooManyRequests();
});
