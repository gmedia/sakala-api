<?php

declare(strict_types=1);

use App\Enums\NotificationCategory;
use App\Enums\WorkspaceRole;
use App\Models\Deployment;
use App\Models\EnvironmentVariable;
use App\Models\Feedback;
use App\Models\OAuthAccount;
use App\Models\Project;
use App\Models\User;
use App\Services\Notification\UserNotifier;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

uses(LazilyRefreshDatabase::class);

test('an export holds the account, projects, deployments, variable names, notifications, and feedback', function (): void {
    $user = User::factory()->create();
    OAuthAccount::factory()->for($user)->create(['access_token' => 'gho_real_access_token', 'refresh_token' => 'ghr_real_refresh_token']);
    $project = Project::factory()->for($user)->create();
    $deleted = Project::factory()->for($user)->create();
    $deleted->delete();
    $deployment = Deployment::factory()->for($project)->create();
    EnvironmentVariable::factory()->for($project)->create(['key' => 'API_KEY', 'encrypted_value' => 'super-secret-value', 'is_secret' => true]);
    EnvironmentVariable::factory()->for($project)->create(['key' => 'PUBLIC_URL', 'encrypted_value' => 'plain-config-value', 'is_secret' => false]);
    Feedback::factory()->create(['user_id' => $user->id, 'message' => 'Masukan saya']);
    app(UserNotifier::class)->send($user, NotificationCategory::AccountSecurity, 'Judul', 'Isi');

    $response = $this->actingAs($user, 'web')
        ->getJson(route('api.v1.auth.account.export'))
        ->assertOk()
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertJsonPath('data.account.email', $user->email)
        ->assertJsonCount(3, 'data.account.legal_acceptances')
        ->assertJsonCount(1, 'data.account.oauth_accounts')
        ->assertJsonCount(2, 'data.projects')
        ->assertJsonPath('data.deployments.0.id', $deployment->id)
        ->assertJsonCount(2, 'data.environment_variables')
        ->assertJsonPath('data.notifications.0.title', 'Judul')
        ->assertJsonPath('data.feedback.0.message', 'Masukan saya')
        ->assertJsonPath('data.truncated', []);

    expect(collect($response->json('data.environment_variables'))->pluck('name')->sort()->values()->all())->toBe(['API_KEY', 'PUBLIC_URL']);

    $raw = (string) $response->getContent();

    expect($raw)->not->toContain('super-secret-value')
        ->and($raw)->not->toContain('plain-config-value')
        ->and($raw)->not->toContain('encrypted_value')
        ->and($raw)->not->toContain('gho_real_access_token')
        ->and($raw)->not->toContain('ghr_real_refresh_token')
        ->and($raw)->not->toContain('access_token')
        ->and($raw)->not->toContain('"password"')
        ->and($raw)->not->toContain('remember_token');
});

test('an export needs a session', function (): void {
    $this->getJson(route('api.v1.auth.account.export'))->assertUnauthorized();

    $user = User::factory()->create();

    $this->withToken($user->createToken('machine')->plainTextToken)
        ->getJson(route('api.v1.auth.account.export'))
        ->assertUnauthorized();
});

test('an export holds nothing of anyone else', function (): void {
    $user = User::factory()->create();
    $other = User::factory()->create(['email' => 'other@example.test']);
    $project = Project::factory()->for($other)->create(['name' => 'proyek-orang-lain']);
    EnvironmentVariable::factory()->for($project)->create(['key' => 'OTHER_VARIABLE']);
    Deployment::factory()->for($project)->create();
    Feedback::factory()->create(['user_id' => $other->id, 'message' => 'masukan-orang-lain']);
    app(UserNotifier::class)->send($other, NotificationCategory::AccountSecurity, 'judul-orang-lain', 'Isi');

    $raw = (string) $this->actingAs($user, 'web')
        ->getJson(route('api.v1.auth.account.export'))
        ->assertOk()
        ->assertJsonCount(0, 'data.projects')
        ->assertJsonCount(0, 'data.deployments')
        ->getContent();

    foreach (['other@example.test', 'proyek-orang-lain', 'OTHER_VARIABLE', 'masukan-orang-lain', 'judul-orang-lain'] as $foreign) {
        expect($raw)->not->toContain($foreign);
    }
});

test('an export is capped per collection and says what the cap cut off', function (): void {
    config()->set('sakala.account.export_max_items', 2);
    $user = User::factory()->create();
    $project = Project::factory()->for($user)->create();
    Deployment::factory()->for($project)->count(3)->sequence(fn ($s) => ['sequence' => $s->index + 1])->create();
    Feedback::factory()->count(2)->create(['user_id' => $user->id]);

    $this->actingAs($user, 'web')
        ->getJson(route('api.v1.auth.account.export'))
        ->assertOk()
        ->assertJsonCount(2, 'data.deployments')
        ->assertJsonCount(2, 'data.feedback')
        ->assertJsonPath('data.max_items_per_collection', 2)
        ->assertJsonPath('data.truncated', ['deployments']);
});

test('an export is rate limited per user', function (): void {
    config()->set('sakala.rate_limits.account_export', 1);
    $user = User::factory()->create();

    $this->actingAs($user, 'web')->getJson(route('api.v1.auth.account.export'))->assertOk();
    $this->actingAs($user, 'web')->getJson(route('api.v1.auth.account.export'))->assertTooManyRequests();

    $this->actingAs(User::factory()->create(), 'web')->getJson(route('api.v1.auth.account.export'))->assertOk();
});

test('an account without a personal workspace exports no projects, never the ownerless ones', function (): void {
    $user = User::factory()->create();
    $user->personalWorkspace()->firstOrFail()->delete();
    $ownerless = Project::factory()->create();
    $ownerless->delete();
    Project::withTrashed()->whereKey($ownerless->id)->update(['user_id' => null, 'workspace_id' => null]);

    $this->withHeader('Origin', 'http://app.sakala.localhost:5173')->actingAs($user, 'web')
        ->getJson(route('api.v1.auth.account.export'))
        ->assertOk()
        ->assertJsonCount(0, 'data.projects');
});

test('an export holds the usage of the account, its teams, and its own class seat, not of a seat it teaches', function (): void {
    config(['sakala.learn.enabled' => true]);
    Queue::fake();
    $teacher = User::factory()->create();
    $participant = User::factory()->create();
    $host = learnHost($teacher);
    $seat = learnJoin($participant, learnJoinToken($teacher, learnClassroom($teacher, $host)));
    addWorkspaceMember($host, $participant, WorkspaceRole::Viewer);
    $personal = $participant->personalWorkspace()->firstOrFail();
    $foreign = $teacher->personalWorkspace()->firstOrFail();

    foreach ([$personal, $host, $seat, $foreign] as $workspace) {
        projectUsageRow($workspace, (string) Str::uuid7(), '2026-12-22', ['web_container_minutes' => 60, 'coverage_ratio' => 0.5]);
        workspaceUsageRow($workspace, '2026-12-22', ['web_container_minutes' => 60, 'coverage_ratio' => 0.5]);
    }

    $workspaces = fn (User $user, string $collection): array => collect($this->actingAs($user, 'web')
        ->getJson(route('api.v1.auth.account.export'))->assertOk()->json("data.{$collection}"))->pluck('workspace_id')->sort()->values()->all();
    $sorted = static fn (string ...$ids): array => collect($ids)->sort()->values()->all();

    // Metering is off here: what is stored is exported anyway.
    expect($workspaces($participant, 'workspace_usage_days'))->toBe($sorted($personal->id, $host->id, $seat->id))
        ->and($workspaces($participant, 'project_usage_days'))->toBe($sorted($personal->id, $seat->id))
        ->and($workspaces($teacher, 'workspace_usage_days'))->toBe($sorted($foreign->id, $host->id))
        ->and($workspaces($teacher, 'project_usage_days'))->toBe([$foreign->id]);

    $this->actingAs($participant, 'web')->getJson(route('api.v1.auth.account.export'))->assertOk()
        ->assertJsonPath('data.project_usage_days.0.coverage_ratio', 0.5)
        ->assertJsonPath('data.workspace_usage_days.0.day', '2026-12-22');
});

test('exported usage is capped, newest days first', function (): void {
    config()->set('sakala.account.export_max_items', 2);
    $user = User::factory()->create();
    $workspace = $user->personalWorkspace()->firstOrFail();

    foreach (['2026-12-20', '2026-12-22', '2026-12-21'] as $day) {
        workspaceUsageRow($workspace, $day);
        projectUsageRow($workspace, (string) Str::uuid7(), $day);
    }

    $data = $this->actingAs($user, 'web')->getJson(route('api.v1.auth.account.export'))->assertOk()->json('data');

    expect(array_column($data['workspace_usage_days'], 'day'))->toBe(['2026-12-22', '2026-12-21'])
        ->and(array_column($data['project_usage_days'], 'day'))->toBe(['2026-12-22', '2026-12-21'])
        ->and($data['truncated'])->toBe(['workspace_usage_days', 'project_usage_days']);
});
