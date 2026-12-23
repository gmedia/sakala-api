<?php

declare(strict_types=1);

use App\Actions\Admin\ResetUserTwoFactorAction;
use App\Actions\Auth\ExportAccountDataAction;
use App\Actions\Workspace\SetTwoFactorRequirementAction;
use App\Enums\ApiTokenScope;
use App\Enums\ClassroomStaffRole;
use App\Enums\NotificationCategory;
use App\Enums\UserRole;
use App\Enums\WorkspaceRole;
use App\Exceptions\TwoFactor\WorkspaceTwoFactorRequiredException;
use App\Models\AuditEvent;
use App\Models\Deployment;
use App\Models\Project;
use App\Models\User;
use App\Models\UserTwoFactor;
use App\Models\Workspace;
use App\Models\WorkspaceInvitation;
use App\Models\WorkspaceUsageDay;
use App\Notifications\UserAlertNotification;
use App\Notifications\Workspace\TwoFactorRequiredNotification;
use App\Services\Notification\UserNotifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\Support\ConsoleBrowser;

uses(RefreshDatabase::class);

const REQUIRED_CODE = 'WORKSPACE_TWO_FACTOR_REQUIRED';

beforeEach(function (): void {
    enableTwoFactor();
    config(['sakala.email_delivery_enabled' => true]);
});

function teamUrl(Workspace $team, string $path = ''): string
{
    return "/api/v1/app/workspaces/{$team->id}{$path}";
}

/** A browser past the login challenge of an account that enrolled. */
function signedInAs(User $user): ConsoleBrowser
{
    $browser = consoleBrowser();
    $browser->login($user->email)->assertStatus(202);
    $browser->json('POST', '/api/v1/auth/two-factor-challenge', ['code' => totpCode($user->twoFactor()->sole()->secret)])->assertOk();

    return $browser;
}

function loseTwoFactor(User $user): void
{
    UserTwoFactor::query()->whereKey($user->id)->delete();
}

// Turning it on and off

test('an owner with two-factor authentication requires it, and the others are told', function (): void {
    Notification::fake();
    $owner = User::factory()->create(['name' => 'Budi']);
    enrolInTwoFactor($owner);
    $without = User::factory()->create(['notification_preferences' => [NotificationCategory::Workspace->value => false]]);
    $with = User::factory()->create();
    enrolInTwoFactor($with);
    $team = teamWorkspace($owner, [[$without, WorkspaceRole::Member], [$with, WorkspaceRole::Viewer]], ['name' => 'Tim Kopi']);

    $this->actingAs($owner, 'web')->patchJson(teamUrl($team), ['require_two_factor' => true])
        ->assertOk()
        ->assertJsonPath('data.name', 'Tim Kopi')
        ->assertJsonPath('data.requires_two_factor', true)
        ->assertJsonPath('data.you_comply', true);

    $audit = AuditEvent::query()->where('subject_id', $team->id)->sole();
    expect($audit->action)->toBe('workspace.two_factor_requirement_enabled')
        ->and($audit->actor_id)->toBe((string) $owner->id)
        ->and($audit->metadata)->toBe([]);

    Notification::assertNotSentTo($owner, TwoFactorRequiredNotification::class);
    Notification::assertSentTo($without, TwoFactorRequiredNotification::class, static fn (TwoFactorRequiredNotification $notice, array $channels): bool => $notice->mustEnrol
        && $channels === ['database', 'broadcast', 'mail']
        && $notice->toArray($without)['workspace_id'] === $team->id
        && str_contains($notice->message(), 'Budi mewajibkan'));
    Notification::assertSentTo($with, TwoFactorRequiredNotification::class, static fn (TwoFactorRequiredNotification $notice, array $channels): bool => ! $notice->mustEnrol
        && $channels === ['database', 'broadcast']);
});

test('saying it again changes, records, and tells nothing', function (): void {
    Notification::fake();
    $owner = User::factory()->create();
    $team = requiringTeam($owner, [[User::factory()->create(), WorkspaceRole::Member]]);
    $since = $team->two_factor_required_at;
    $this->travel(1)->minutes();

    $this->actingAs($owner, 'web')->patchJson(teamUrl($team), ['require_two_factor' => true])->assertOk();

    expect($team->refresh()->two_factor_required_at->equalTo($since))->toBeTrue()
        ->and(AuditEvent::query()->where('subject_id', $team->id)->count())->toBe(0);
    Notification::assertNothingSent();
});

test('turning it off and on again emails the same member once an hour', function (): void {
    Notification::fake();
    $owner = User::factory()->create();
    $member = User::factory()->create();
    enrolInTwoFactor($owner);
    $team = teamWorkspace($owner, [[$member, WorkspaceRole::Member]]);
    $set = static fn (bool $required) => app(SetTwoFactorRequirementAction::class)->handle($owner, $team, $required);

    $set(true);
    $set(false);
    $set(true);
    $byEmail = static fn (): int => Notification::sent($member, TwoFactorRequiredNotification::class, static fn ($notice, array $channels): bool => in_array('mail', $channels, true))->count();

    expect(Notification::sent($member, TwoFactorRequiredNotification::class))->toHaveCount(2)
        ->and($byEmail())->toBe(1);

    $this->travel(61)->minutes();
    $set(false);
    $set(true);
    expect($byEmail())->toBe(2);
});

test('an owner without two-factor authentication cannot require it', function (): void {
    $owner = User::factory()->create();
    $team = teamWorkspace($owner);

    $this->actingAs($owner, 'web')->patchJson(teamUrl($team), ['require_two_factor' => true, 'name' => 'Nama Baru'])
        ->assertUnprocessable()
        ->assertExactJson([
            'message' => 'Aktifkan dulu verifikasi dua langkah di akunmu sebelum mewajibkannya untuk tim.',
            'code' => 'TWO_FACTOR_NEEDED_TO_REQUIRE',
        ]);

    expect($team->refresh()->two_factor_required_at)->toBeNull()
        ->and($team->name)->not->toBe('Nama Baru');
});

test('only owners set it, and only on a team', function (): void {
    $owner = User::factory()->create();
    enrolInTwoFactor($owner);
    $member = User::factory()->create();
    enrolInTwoFactor($member);
    $team = teamWorkspace($owner, [[$member, WorkspaceRole::Member]]);

    $this->actingAs($member, 'web')->patchJson(teamUrl($team), ['require_two_factor' => true])->assertForbidden();
    $this->actingAs($owner, 'web')->patchJson(teamUrl($owner->personalWorkspace()->sole()), ['require_two_factor' => true])
        ->assertJsonPath('code', 'WORKSPACE_IS_PERSONAL');
    $this->patchJson(teamUrl($team), ['require_two_factor' => 'mungkin'])->assertJsonValidationErrors('require_two_factor');
    $this->patchJson(teamUrl($team), ['require_two_factor' => null])->assertJsonValidationErrors('require_two_factor');
    $this->patchJson(teamUrl($team), [])->assertJsonValidationErrors('name');
    $this->patchJson(teamUrl($team), ['name' => 'Tim Teh'])->assertOk()->assertJsonPath('data.requires_two_factor', false);
});

test('no longer requiring it asks for a recent confirmation; requiring it does not', function (): void {
    $owner = User::factory()->create();
    $secret = enrolInTwoFactor($owner);
    $team = teamWorkspace($owner);
    $browser = signedInAs($owner);
    $this->travel(16)->minutes();

    $browser->json('PATCH', teamUrl($team), ['require_two_factor' => true])->assertOk();
    $browser->json('PATCH', teamUrl($team), ['require_two_factor' => false])->assertForbidden()->assertJsonPath('code', 'REAUTHENTICATION_REQUIRED');
    expect($team->refresh()->two_factor_required_at)->not->toBeNull();

    $browser->json('POST', '/api/v1/auth/confirm', ['code' => totpCode($secret)])->assertOk();
    $browser->json('PATCH', teamUrl($team), ['require_two_factor' => false])->assertOk()->assertJsonPath('data.requires_two_factor', false);
    expect(AuditEvent::query()->where('subject_id', $team->id)->orderByDesc('id')->first()->action)->toBe('workspace.two_factor_requirement_disabled');
});

// What a member without it can still do

test('a member without it sees the workspace, is told why, and gets in the moment they enrol', function (WorkspaceRole $role): void {
    $member = User::factory()->create();
    $team = requiringTeam(User::factory()->create(), [[$member, $role]], ['name' => 'Tim Kopi']);
    $project = Project::factory()->inWorkspace($team)->create();
    $own = Project::factory()->inWorkspace($member->personalWorkspace()->sole(), $member)->create();
    $this->actingAs($member, 'web');

    $listed = collect($this->getJson('/api/v1/app/workspaces')->assertOk()->json('data'))->keyBy('id');
    expect($listed[$team->id])->toMatchArray(['requires_two_factor' => true, 'you_comply' => false, 'role' => $role->value])
        ->and($listed[$own->workspace_id])->toMatchArray(['requires_two_factor' => false, 'you_comply' => true]);
    $this->getJson(teamUrl($team))->assertOk()->assertJsonPath('data.you_comply', false);

    $this->getJson("/api/v1/app/projects/{$project->id}")->assertForbidden()->assertExactJson([
        'message' => 'Tim Kopi mewajibkan verifikasi dua langkah. Aktifkan dulu di pengaturan akun, lalu coba lagi.',
        'code' => REQUIRED_CODE,
        'workspace_id' => $team->id,
        'workspace_name' => 'Tim Kopi',
    ]);
    expect($this->getJson('/api/v1/app/projects')->assertOk()->json('data.*.id'))->toBe([$own->id]);
    $this->getJson("/api/v1/app/projects?workspace_id={$team->id}")->assertForbidden()->assertJsonPath('code', REQUIRED_CODE);
    $this->getJson("/api/v1/app/pilot-limits?workspace_id={$team->id}")->assertForbidden()->assertJsonPath('code', REQUIRED_CODE);
    $this->getJson("/api/v1/app/projects/{$own->id}")->assertOk();

    enrolInTwoFactor($member);
    $this->getJson("/api/v1/app/projects/{$project->id}")->assertOk();
    $this->getJson(teamUrl($team))->assertJsonPath('data.you_comply', true);
    expect($this->getJson('/api/v1/app/projects')->json('data.*.id'))->toEqualCanonicalizing([$own->id, $project->id]);
})->with(WorkspaceRole::cases());

// The route sweep only reaches what the address names.
test('naming the team or its project in the body is refused too', function (): void {
    $member = User::factory()->create();
    $team = requiringTeam(User::factory()->create(), [[$member, WorkspaceRole::Member]]);
    $project = Project::factory()->inWorkspace($team)->create();
    $this->actingAs($member, 'web');

    $this->postJson('/api/v1/app/projects', ['workspace_id' => $team->id, 'name' => 'Toko'])->assertForbidden()->assertJsonPath('code', REQUIRED_CODE);
    $this->postJson('/api/v1/app/feedback', ['category' => 'bug', 'message' => 'Tidak bisa dibuka sama sekali.', 'consent' => true, 'project_id' => $project->id])
        ->assertForbidden()->assertJsonPath('code', REQUIRED_CODE);
    expect(Project::query()->count())->toBe(1);
});

test('a pending enrolment is not a second factor', function (): void {
    $member = User::factory()->create();
    $team = requiringTeam(User::factory()->create(), [[$member, WorkspaceRole::Member]]);
    UserTwoFactor::query()->create(['user_id' => $member->id, 'secret' => 'JBSWY3DPEHPK3PXP', 'pending_expires_at' => now()->addMinutes(15)]);

    $this->actingAs($member, 'web')->getJson(teamUrl($team, '/members'))->assertForbidden()->assertJsonPath('code', REQUIRED_CODE);
});

test('someone who is not a member learns nothing about the requirement', function (): void {
    $team = requiringTeam(User::factory()->create());
    $project = Project::factory()->inWorkspace($team)->create();
    $this->actingAs(User::factory()->create(), 'web');

    foreach ([teamUrl($team), teamUrl($team, '/members'), "/api/v1/app/projects/{$project->id}"] as $url) {
        expect($this->getJson($url)->assertForbidden()->json())->not->toHaveKeys(['code', 'workspace_id', 'workspace_name']);
    }
});

test('a member without it can leave the team', function (): void {
    $member = User::factory()->create();
    $team = requiringTeam(User::factory()->create(), [[$member, WorkspaceRole::Member]]);

    $this->actingAs($member, 'web')->postJson(teamUrl($team, '/leave'))->assertNoContent();

    expect($team->roleOf($member))->toBeNull();
});

test('listing workspaces costs the same however many require it', function (): void {
    $member = User::factory()->create();
    $this->actingAs($member, 'web');
    $count = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson('/api/v1/app/workspaces')->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    requiringTeam(User::factory()->create(), [[$member, WorkspaceRole::Member]]);
    $one = $count();

    foreach (range(1, 3) as $i) {
        requiringTeam(User::factory()->create(), [[$member, WorkspaceRole::Member]]);
    }

    expect($count())->toBe($one);
});

// Members list

test('owners see who has it on, without a query per member; others do not', function (): void {
    $owner = User::factory()->create();
    $member = User::factory()->create();
    enrolInTwoFactor($member);
    $team = requiringTeam($owner, [[$member, WorkspaceRole::Member], [User::factory()->create(), WorkspaceRole::Viewer]]);
    $this->actingAs($owner, 'web');
    $list = function () use ($team): array {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $enabled = $this->getJson(teamUrl($team, '/members'))->assertOk()->json('data.*.user.two_factor_enabled');
        DB::disableQueryLog();

        return [$enabled, count(DB::getQueryLog())];
    };

    [$enabled, $queries] = $list();
    expect($enabled)->toEqualCanonicalizing([true, true, false]);

    foreach (range(1, 4) as $i) {
        addWorkspaceMember($team, User::factory()->create(), WorkspaceRole::Member);
    }

    expect($list()[1])->toBe($queries);

    expect($this->actingAs($member, 'web')->getJson(teamUrl($team, '/members'))->assertOk()->json('data.0.user'))
        ->not->toHaveKeys(['two_factor_enabled', 'email']);

    config(['sakala.two_factor.enabled' => false]);
    expect($this->actingAs($owner, 'web')->getJson(teamUrl($team, '/members'))->json('data.0.user'))
        ->toHaveKey('email')
        ->not->toHaveKey('two_factor_enabled');
});

// Flag

test('with the flag off the requirement is kept and does nothing', function (): void {
    $owner = User::factory()->create();
    $member = User::factory()->create();
    $team = requiringTeam($owner, [[$member, WorkspaceRole::Member]]);
    $project = Project::factory()->inWorkspace($team)->create();
    config(['sakala.two_factor.enabled' => false]);

    $this->actingAs($member, 'web')->getJson("/api/v1/app/projects/{$project->id}")->assertOk();
    $this->getJson(teamUrl($team))->assertOk()->assertJsonPath('data.requires_two_factor', true)->assertJsonPath('data.you_comply', true);

    config(['sakala.two_factor.enabled' => true]);
    $this->getJson("/api/v1/app/projects/{$project->id}")->assertForbidden()->assertJsonPath('code', REQUIRED_CODE);
});

test('with the flag off nobody can start requiring it, but an owner can stop', function (): void {
    $owner = User::factory()->create();
    $team = requiringTeam($owner);
    config(['sakala.two_factor.enabled' => false]);
    loseTwoFactor($owner);

    $this->actingAs($owner, 'web')->patchJson(teamUrl($team), ['require_two_factor' => false])->assertOk()->assertJsonPath('data.requires_two_factor', false);
    $this->patchJson(teamUrl($team), ['require_two_factor' => true])->assertConflict()->assertJsonPath('code', 'TWO_FACTOR_UNAVAILABLE');
});

// Owners

test('an owner of a requiring team cannot turn two-factor authentication off; a member can and is shut out', function (): void {
    $owner = User::factory()->create();
    $member = User::factory()->create();
    enrolInTwoFactor($member);
    $team = requiringTeam($owner, [[$member, WorkspaceRole::Member]], ['name' => 'Tim Kopi']);

    $browser = signedInAs($owner);
    $browser->json('GET', '/api/v1/auth/two-factor')->assertJsonPath('data.required', true)->assertJsonPath('data.required_by', ['team_owner']);
    $browser->json('DELETE', '/api/v1/auth/two-factor')->assertConflict()->assertExactJson([
        'message' => 'Kamu pemilik tim yang mewajibkan verifikasi dua langkah (Tim Kopi), jadi tidak bisa dimatikan. Matikan dulu kewajibannya di pengaturan tim itu.',
        'code' => 'TWO_FACTOR_DISABLE_REFUSED',
        'required_by' => ['team_owner'],
        'workspaces' => [['id' => $team->id, 'name' => 'Tim Kopi', 'slug' => $team->slug]],
    ]);

    $browser = signedInAs($member);
    $browser->json('GET', '/api/v1/auth/two-factor')->assertJsonPath('data.required', false)->assertJsonPath('data.required_by', []);
    $browser->json('GET', teamUrl($team, '/members'))->assertOk();
    $browser->json('DELETE', '/api/v1/auth/two-factor')->assertNoContent();
    $browser->login($member->email)->assertOk();
    $browser->json('GET', teamUrl($team, '/members'))->assertForbidden()->assertJsonPath('code', REQUIRED_CODE);
});

test('resetting the only owner keeps the requirement, and the owner gets back in by enrolling', function (): void {
    $admin = User::factory()->create(['role' => UserRole::Admin]);
    enrolInTwoFactor($admin);
    $owner = User::factory()->create();
    $member = User::factory()->create();
    enrolInTwoFactor($member);
    $team = requiringTeam($owner, [[$member, WorkspaceRole::Member]]);

    app(ResetUserTwoFactorAction::class)->handle($admin, $owner, 'HP hilang');

    expect($team->refresh()->two_factor_required_at)->not->toBeNull();
    $this->actingAs($member, 'web')->getJson(teamUrl($team, '/members'))->assertOk();

    // Whoever holds only the password cannot drop the requirement first.
    $browser = consoleBrowser();
    $browser->login($owner->email)->assertOk();
    $browser->json('PATCH', teamUrl($team), ['require_two_factor' => false])->assertForbidden()->assertJsonPath('code', REQUIRED_CODE);

    $secret = $browser->json('POST', '/api/v1/auth/two-factor')->assertOk()->json('data.secret');
    $browser->json('POST', '/api/v1/auth/two-factor/confirm', ['code' => totpCode($secret)])->assertOk();
    $browser->json('PATCH', teamUrl($team), ['require_two_factor' => false])->assertOk();
});

// Admins

test('an admin without it is an ordinary member, and one with it keeps every power', function (): void {
    $admin = User::factory()->create(['role' => UserRole::Admin]);
    $outsideAdmin = User::factory()->create(['role' => UserRole::Admin]);
    enrolInTwoFactor($outsideAdmin);
    $team = requiringTeam(User::factory()->create(), [[$admin, WorkspaceRole::Member]]);
    $project = Project::factory()->inWorkspace($team)->create();

    $this->actingAs($admin, 'web')->getJson("/api/v1/app/projects/{$project->id}")->assertForbidden()->assertJsonPath('code', REQUIRED_CODE);
    $this->actingAs($outsideAdmin, 'web')->getJson("/api/v1/app/projects/{$project->id}")->assertOk();
});

// Invitations

test('the list of invitations says it like the opened invitation does, whatever the flag', function (bool $required, bool $enabled): void {
    $owner = User::factory()->create();
    $team = $required ? requiringTeam($owner) : teamWorkspace($owner);
    $invitee = User::factory()->create(['email' => 'rani@example.test']);
    $this->actingAs($owner, 'web')->postJson(teamUrl($team, '/invitations'), ['email' => 'rani@example.test', 'role' => 'member'])->assertCreated();
    $invitation = WorkspaceInvitation::query()->sole();
    config(['sakala.two_factor.enabled' => $enabled]);

    $this->actingAs($invitee, 'web');
    $listed = $this->getJson('/api/v1/app/workspace-invitations')->assertOk()->assertJsonCount(1, 'data')->json('data.0.workspace');

    expect($listed)->toBe(['id' => $team->id, 'name' => $team->name, 'slug' => $team->slug, 'requires_two_factor' => $required])
        ->and($this->getJson("/api/v1/app/workspace-invitations/{$invitation->id}")->assertOk()->json('data.workspace'))->toBe($listed);
})->with([[true, true], [true, false], [false, true]]);

test('a person without it may join, in any role, and the team opens once they enrol', function (WorkspaceRole $role): void {
    $owner = User::factory()->create();
    $team = requiringTeam($owner);
    $invitee = User::factory()->create(['email' => 'rani@example.test']);
    $this->actingAs($owner, 'web')->postJson(teamUrl($team, '/invitations'), ['email' => 'rani@example.test', 'role' => $role->value])->assertCreated();
    $invitation = WorkspaceInvitation::query()->sole();

    $this->actingAs($invitee, 'web')->getJson("/api/v1/app/workspace-invitations/{$invitation->id}")
        ->assertOk()
        ->assertJsonPath('data.can_accept', true)
        ->assertJsonPath('data.workspace.requires_two_factor', true);
    $this->postJson("/api/v1/app/workspace-invitations/{$invitation->id}/accept")
        ->assertOk()
        ->assertJsonPath('data.role', $role->value)
        ->assertJsonPath('data.you_comply', false);
    $this->getJson(teamUrl($team, '/members'))->assertForbidden()->assertJsonPath('code', REQUIRED_CODE);
    enrolInTwoFactor($invitee);
    $this->getJson(teamUrl($team, '/members'))->assertOk();
})->with([WorkspaceRole::Member, WorkspaceRole::Owner]);

test('an owner without it cannot invite, and invitations already sent stay valid', function (): void {
    $owner = User::factory()->create();
    $team = requiringTeam($owner);
    $invitee = User::factory()->create(['email' => 'rani@example.test']);
    $this->actingAs($owner, 'web')->postJson(teamUrl($team, '/invitations'), ['email' => 'rani@example.test', 'role' => 'member'])->assertCreated();
    loseTwoFactor($owner);

    $this->postJson(teamUrl($team, '/invitations'), ['email' => 'lain@example.test', 'role' => 'member'])->assertForbidden()->assertJsonPath('code', REQUIRED_CODE);
    $this->actingAs($invitee, 'web')->postJson('/api/v1/app/workspace-invitations/'.WorkspaceInvitation::query()->sole()->id.'/accept')->assertOk();
});

// Live events and notifications

test('the live channel of a deployment refuses a member without it', function (): void {
    $member = User::factory()->create();
    $team = requiringTeam(User::factory()->create(), [[$member, WorkspaceRole::Member]]);
    $deployment = Deployment::factory()->for(Project::factory()->inWorkspace($team)->create())->create();
    $subscribe = static fn () => Broadcast::getChannels()['deployment.{deploymentId}']($member, $deployment->id);

    expect($subscribe)->toThrow(WorkspaceTwoFactorRequiredException::class);
    enrolInTwoFactor($member);
    expect($subscribe())->toBeTrue()
        ->and(Broadcast::getChannels()['users.{userId}']($member, $member->id))->toBeTrue();
});

test('news about the team\'s projects still reaches the people responsible for them', function (): void {
    Notification::fake();
    $owner = User::factory()->create();
    $member = User::factory()->create();
    $team = requiringTeam($owner, [[$member, WorkspaceRole::Member]]);
    loseTwoFactor($owner);
    $project = Project::factory()->inWorkspace($team)->create();

    app(UserNotifier::class)->sendToProject($project, NotificationCategory::ProjectIssue, 'Aplikasi berhenti', 'Toko berhenti.');

    Notification::assertSentTo([$owner, $member], UserAlertNotification::class);
});

// API tokens

test('a token stops while its owner does not comply, and the same token works again', function (): void {
    tokenApiSetUp();
    $member = User::factory()->create();
    $team = requiringTeam(User::factory()->create(), [[$member, WorkspaceRole::Member]]);
    $subject = tokenApiProject($member, $team);
    $token = issueApiToken($member, $team);
    $ownToken = issueApiToken($member);
    $uri = tokenApiUri('projects/{project}', $subject);

    tokenApiCall($this, $token->plainTextToken, 'GET', $uri)->assertUnauthorized()->assertJsonPath('code', 'TOKEN_INVALID');
    tokenApiCall($this, $ownToken->plainTextToken, 'GET', '/api/token/v1/token')->assertOk();
    auth()->forgetGuards();
    $listed = collect($this->flushHeaders()->actingAs($member, 'web')->getJson('/api/v1/app/api-tokens')->assertOk()->json('data'))->pluck('awaiting_two_factor', 'id');
    expect($listed->all())->toEqualCanonicalizing([$token->token->id => true, $ownToken->token->id => false]);

    enrolInTwoFactor($member);
    tokenApiCall($this, $token->plainTextToken, 'GET', $uri)->assertOk();

    loseTwoFactor($member);
    tokenApiCall($this, $token->plainTextToken, 'GET', $uri)->assertUnauthorized();

    config(['sakala.two_factor.enabled' => false]);
    tokenApiCall($this, $token->plainTextToken, 'GET', $uri)->assertOk();
});

test('no token is made or renewed for a team that waits for the second factor', function (): void {
    enableApiTokens();
    $member = User::factory()->create();
    $team = requiringTeam(User::factory()->create(), [[$member, WorkspaceRole::Member]]);
    $token = issueApiToken($member, $team)->token;
    $hash = $token->token;
    $body = fn (Workspace $workspace): array => ['name' => 'ci', 'workspace_id' => $workspace->id, 'scopes' => [ApiTokenScope::ProjectsRead->value], 'expires_in_days' => 30];
    $this->actingAs($member, 'web');

    $this->postJson('/api/v1/app/api-tokens', $body($team))->assertForbidden()->assertJsonPath('code', REQUIRED_CODE);
    $this->postJson("/api/v1/app/api-tokens/{$token->id}/regenerate")->assertForbidden()->assertJsonPath('code', REQUIRED_CODE);
    $this->postJson('/api/v1/app/api-tokens', $body($member->personalWorkspace()->sole()))->assertCreated();
    expect($token->refresh()->token)->toBe($hash);

    // Revoking is always possible.
    $this->deleteJson("/api/v1/app/api-tokens/{$token->id}")->assertNoContent();
});

// Classes

describe('a class on a requiring team', function (): void {
    beforeEach(function (): void {
        config(['sakala.learn.enabled' => true]);
        $this->teacher = User::factory()->create();
        $this->participant = User::factory()->create();
        $this->mentor = User::factory()->create();
        $this->host = learnHost($this->teacher);
        addWorkspaceMember($this->host, $this->mentor, WorkspaceRole::Viewer);
        $this->classroom = learnClassroom($this->teacher, $this->host);
        addClassroomStaff($this->classroom, $this->mentor, ClassroomStaffRole::Mentor);
        $token = learnJoinToken($this->teacher, $this->classroom);
        $this->seat = learnJoin($this->participant, $token);
        $this->project = Project::factory()->inWorkspace($this->seat, $this->participant)->create();
        $this->assignment = learnAssignment($this->teacher, $this->classroom);
        enrolInTwoFactor($this->teacher);
        requireTwoFactorOf($this->host);
    });

    test('closes the class and its seats to staff without it', function (): void {
        $this->actingAs($this->mentor, 'web');

        foreach (["/api/v1/app/classrooms/{$this->classroom->id}", "/api/v1/app/assignments/{$this->assignment->id}", "/api/v1/app/projects/{$this->project->id}", teamUrl($this->seat, '/members'), teamUrl($this->host, '/classrooms')] as $url) {
            $this->getJson($url)->assertForbidden()->assertJsonPath('code', REQUIRED_CODE);
        }

        expect($this->getJson('/api/v1/app/projects')->json('data'))->toBe([]);
        $this->getJson(teamUrl($this->seat))->assertOk()->assertJsonPath('data.requires_two_factor', false)->assertJsonPath('data.you_comply', false);

        enrolInTwoFactor($this->mentor);
        $this->getJson("/api/v1/app/classrooms/{$this->classroom->id}")->assertOk();
        $this->getJson("/api/v1/app/projects/{$this->project->id}")->assertOk();
    });

    test('never asks the participants', function (): void {
        $this->actingAs($this->participant, 'web');

        $this->getJson("/api/v1/app/projects/{$this->project->id}")->assertOk();
        $this->getJson("/api/v1/app/assignments/{$this->assignment->id}")->assertOk();
        $this->getJson(teamUrl($this->seat))->assertOk()->assertJsonPath('data.you_comply', true);
        // Nor shows them who among the staff has it.
        expect($this->getJson(teamUrl($this->seat, '/members'))->assertOk()->json('data.0.user'))->not->toHaveKey('two_factor_enabled');
    });

    test('lets staff who also take part keep their own part', function (): void {
        $seat = learnJoin($this->mentor, learnJoinToken($this->teacher, $this->classroom));
        $own = Project::factory()->inWorkspace($seat, $this->mentor)->create();
        $this->actingAs($this->mentor, 'web');

        $this->getJson("/api/v1/app/projects/{$own->id}")->assertOk();
        $this->getJson("/api/v1/app/assignments/{$this->assignment->id}")->assertOk();
        $this->getJson("/api/v1/app/projects/{$this->project->id}")->assertForbidden()->assertJsonPath('code', REQUIRED_CODE);
    });

    test('a seat takes no requirement of its own', function (): void {
        enrolInTwoFactor($this->participant);

        $this->actingAs($this->participant, 'web')->patchJson(teamUrl($this->seat), ['require_two_factor' => true])->assertForbidden();
        expect($this->seat->refresh()->two_factor_required_at)->toBeNull();
    });
});

test('the account export leaves out the usage of a team that waits for the second factor', function (): void {
    $member = User::factory()->create();
    $team = requiringTeam(User::factory()->create(), [[$member, WorkspaceRole::Member]]);
    workspaceUsageRow($team, '2026-12-01');
    $export = static fn (): int => app(ExportAccountDataAction::class)->handle(User::query()->findOrFail($member->id))->workspaceUsageDays->count();

    expect(WorkspaceUsageDay::query()->count())->toBe(1)->and($export())->toBe(0);
    enrolInTwoFactor($member);
    expect($export())->toBe(1);
});
