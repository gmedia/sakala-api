<?php

declare(strict_types=1);

use App\Actions\Auth\ChangePasswordAction;
use App\Actions\Auth\DeleteAccountAction;
use App\Actions\Auth\ResetPasswordAction;
use App\Data\Auth\PasswordResetData;
use App\Enums\WorkspaceRole;
use App\Models\AuditEvent;
use App\Models\PersonalAccessToken;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Learn\ClassroomStaffAccess;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;

/*
 * Where tokens end without their owner revoking them (api #130, PR B):
 * leaving or losing a workspace, deleting it, changing or resetting the
 * password, deleting the account, and the daily prune. Every token audit
 * event is checked for the absence of an IP address and of the token.
 */

uses(LazilyRefreshDatabase::class);

beforeEach(function (): void {
    enableApiTokens();
    Notification::fake();
});

afterEach(function (): void {
    $events = AuditEvent::query()->where('action', 'like', 'api_token.%')->get();

    foreach ($events as $event) {
        expect($event->ip_address)->toBeNull($event->action)
            ->and($event->user_agent)->toBeNull($event->action)
            ->and(json_encode($event->metadata))->not->toContain('skl_pat_');
    }
});

test('a removed member loses their tokens for that workspace, audited as membership_ended, and keeps the others', function (): void {
    $owner = User::factory()->create();
    $member = User::factory()->create();
    $team = teamWorkspace($owner, [[$member, WorkspaceRole::Member]]);
    $teamToken = issueApiToken($member, $team)->token;
    $personalToken = issueApiToken($member)->token;
    $ownerToken = issueApiToken($owner, $team)->token;
    $membership = $team->members()->where('user_id', $member->id)->firstOrFail();

    $this->actingAs($owner, 'web')
        ->deleteJson("/api/v1/app/workspaces/{$team->id}/members/{$membership->id}")
        ->assertNoContent();

    expect(PersonalAccessToken::query()->orderBy('id')->pluck('id')->all())->toBe([$personalToken->id, $ownerToken->id]);

    $audit = AuditEvent::query()->where('action', 'api_token.revoked')->sole();

    expect($audit->actor_id)->toBe((string) $owner->id)
        ->and($audit->subject_id)->toBe((string) $teamToken->id)
        ->and($audit->metadata)->toMatchArray(['reason' => 'membership_ended', 'user_id' => $member->id, 'workspace_id' => $team->id]);
});

test('leaving a workspace deletes one\'s own tokens for it', function (): void {
    $owner = User::factory()->create();
    $member = User::factory()->create();
    $team = teamWorkspace($owner, [[$member, WorkspaceRole::Viewer]]);
    issueApiToken($member, $team);

    $this->actingAs($member, 'web')->postJson("/api/v1/app/workspaces/{$team->id}/leave")->assertNoContent();

    expect(PersonalAccessToken::query()->count())->toBe(0)
        ->and(AuditEvent::query()->where('action', 'api_token.revoked')->sole()->actor_id)->toBe((string) $member->id);
});

test('a class seat a staff member loses access to takes their tokens for it', function (): void {
    config()->set('sakala.learn.enabled', true);
    $teacher = User::factory()->create();
    $host = learnHost($teacher);
    $classroom = learnClassroom($teacher, $host);
    $participant = User::factory()->create();
    $seat = learnJoin($participant, learnJoinToken($teacher, $classroom));

    expect($seat->roleOf($teacher))->toBe(WorkspaceRole::Viewer);

    issueApiToken($teacher, $seat);
    $participantToken = issueApiToken($participant, $seat)->token;

    DB::transaction(static fn () => app(ClassroomStaffAccess::class)->revokeSeats($classroom, $teacher->id));

    expect($seat->roleOf($teacher))->toBeNull()
        ->and(PersonalAccessToken::query()->pluck('id')->all())->toBe([$participantToken->id])
        ->and(AuditEvent::query()->where('action', 'api_token.revoked')->sole()->metadata)->toMatchArray(['reason' => 'membership_ended']);
});

test('deleting a workspace deletes its tokens through the foreign key', function (): void {
    $owner = User::factory()->create();
    $team = teamWorkspace($owner);
    issueApiToken($owner, $team);
    $kept = issueApiToken($owner)->token;

    $this->actingAs($owner, 'web')->deleteJson("/api/v1/app/workspaces/{$team->id}")->assertNoContent();

    expect(Workspace::query()->find($team->id))->toBeNull()
        ->and(PersonalAccessToken::query()->pluck('id')->all())->toBe([$kept->id]);
});

test('changing the password revokes every token, with one audit event and its count', function (): void {
    $user = User::factory()->create();
    issueApiToken($user);
    issueApiToken($user, teamWorkspace($user));
    $other = issueApiToken(User::factory()->create())->token;

    $this->actingAs($user, 'web')->putJson('/api/v1/auth/password', [
        'current_password' => 'password',
        'password' => 'kata-sandi-baru-yang-panjang',
        'password_confirmation' => 'kata-sandi-baru-yang-panjang',
    ])->assertOk();

    expect(PersonalAccessToken::query()->pluck('id')->all())->toBe([$other->id])
        ->and(AuditEvent::query()->where('action', 'api_token.revoked_all')->sole()->metadata)
        ->toBe(['count' => 2, 'reason' => 'password_changed']);
});

test('a password change without tokens writes no token event', function (): void {
    app(ChangePasswordAction::class)->handle(User::factory()->create(), 'kata-sandi-baru-yang-panjang');

    expect(AuditEvent::query()->where('action', 'like', 'api_token.%')->count())->toBe(0);
});

test('resetting the password revokes every token', function (): void {
    $user = User::factory()->create();
    issueApiToken($user);
    $token = Password::broker()->createToken($user);

    app(ResetPasswordAction::class)->handle(new PasswordResetData(
        token: $token,
        email: $user->email,
        password: 'kata-sandi-baru-yang-panjang',
    ));

    expect(PersonalAccessToken::query()->count())->toBe(0)
        ->and(AuditEvent::query()->where('action', 'api_token.revoked_all')->sole()->metadata)
        ->toBe(['count' => 1, 'reason' => 'password_reset']);
});

test('deleting the account revokes every token and counts those of workspaces that go with it', function (): void {
    $user = User::factory()->create();
    $team = teamWorkspace($user);
    issueApiToken($user);
    issueApiToken($user, $team);
    $userId = $user->id;

    app(DeleteAccountAction::class)->handle($user);

    expect(User::query()->find($userId))->toBeNull()
        ->and(PersonalAccessToken::query()->count())->toBe(0)
        ->and(AuditEvent::query()->where('action', 'api_token.revoked_all')->sole()->metadata)
        ->toBe(['count' => 2, 'reason' => 'account_deleted']);
});

test('sanctum:prune-expired runs daily and keeps expired tokens for 30 days', function (): void {
    /** @var Event|null $event */
    $event = collect(app(Schedule::class)->events())
        ->first(static fn (Event $event): bool => str_contains((string) $event->command, 'sanctum:prune-expired'));

    expect($event)->not->toBeNull()
        ->and((string) $event?->command)->toContain('sanctum:prune-expired --hours=720')
        ->and($event?->expression)->toBe('0 0 * * *');

    $user = User::factory()->create();
    $listed = issueApiToken($user, expiresAt: now()->subDays(29))->token;
    issueApiToken($user, expiresAt: now()->subDays(31));
    $active = issueApiToken($user)->token;

    $this->artisan('sanctum:prune-expired', ['--hours' => 720])->assertSuccessful();

    expect(PersonalAccessToken::query()->orderBy('id')->pluck('id')->all())->toBe([$listed->id, $active->id]);
});

test('the account export lists tokens without the token or its hash', function (): void {
    $user = User::factory()->create();
    $issued = issueApiToken($user);
    $issued->token->forceFill(['last_used_at' => now(), 'last_used_ip' => '203.0.113.7', 'last_used_user_agent' => 'sakala-cli/0.1.0'])->save();
    issueApiToken(User::factory()->create());

    $response = $this->actingAs($user, 'web')->getJson('/api/v1/auth/account/export')->assertOk();

    expect($response->json('data.api_tokens'))->toHaveCount(1)
        ->and($response->json('data.api_tokens.0'))->toMatchArray([
            'id' => $issued->token->id,
            'name' => 'cli',
            'workspace_id' => $user->personalWorkspace()->value('id'),
            'scopes' => ['projects:read', 'logs:read', 'deploy', 'variables:read', 'variables:write'],
            'last_used_ip' => '203.0.113.7',
            'last_used_user_agent' => 'sakala-cli/0.1.0',
        ])
        ->and($response->getContent())->not->toContain($issued->token->token)
        ->and($response->getContent())->not->toContain($issued->plainTextToken);
});
