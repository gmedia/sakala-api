<?php

declare(strict_types=1);

use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Http;

uses(LazilyRefreshDatabase::class);

beforeEach(function (): void {
    // Project creation now requests a stack preview, which resolves the
    // branch head on GitHub; keep tests off the network.
    Http::fake([
        'api.github.com/repos/*/commits*' => Http::response([
            ['sha' => '0123456789abcdef0123456789abcdef01234567', 'commit' => ['message' => 'feat: initial']],
        ], 200),
    ]);
});

test('route enforces auth:web middleware (rejects a personal access token)', function () {
    $user = User::factory()->create();
    $response = $this->withToken($user->createToken('cli')->plainTextToken)
        ->postJson('/api/v1/app/projects', [
            'name' => 'New Project',
            'repository_url' => 'https://github.com/user/repo',
            'branch' => 'main',
        ]);

    $response->assertUnauthorized();

});

test('server-owned fields cannot be overridden by client (mass assignment protection)', function () {
    $user = User::factory()->create();
    $response = $this->actingAs($user, 'web')
        ->postJson('/api/v1/app/projects', [
            'name' => 'New Project',
            'repository_url' => 'https://github.com/user/repo',
            'branch' => 'main',
            'repository_provider' => 'gitlab', // Intentionally wrong
            'repository_full_name' => 'attacker/wrong', // Intentionally wrong
        ]);

    $response->assertCreated();
    $this->assertDatabaseHas('projects', [
        'repository_provider' => 'github', // Should be parsed from URL, not from client
        'repository_full_name' => 'user/repo', // Should be parsed from URL, not from client
    ]);

});

test('project name validation rejects >120 characters (matches current impl)', function () {
    $user = User::factory()->create();
    $response = $this->actingAs($user, 'web')
        ->postJson('/api/v1/app/projects', [
            'name' => str_repeat('a', 121),
            'repository_url' => 'https://github.com/user/repo',
            'branch' => 'main',
        ]);

    $response->assertUnprocessable();
    $response->assertJsonValidationErrors(['name']);

});

test('rejects reserved slugs (matches current impl)', function () {
    $user = User::factory()->create();
    $response = $this->actingAs($user, 'web')
        ->postJson('/api/v1/app/projects', [
            'name' => 'API',
            'repository_url' => 'https://github.com/user/repo',
            'branch' => 'main',
        ]);

    $response->assertUnprocessable();
    $response->assertJsonValidationErrors(['name']);

});

test('rejects the slug of the object storage host, s3', function (string $name): void {
    $user = User::factory()->create();

    $this->actingAs($user, 'web')
        ->postJson('/api/v1/app/projects', [
            'name' => $name,
            'repository_url' => 'https://github.com/user/repo',
            'branch' => 'main',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['name' => 'dicadangkan Sakala']);

    expect(Project::query()->where('slug', 's3')->exists())->toBeFalse();
})->with(['s3', 'S3', ' s3 ']);

test('rejects the slug of the custom domain target, edge', function (string $name): void {
    $user = User::factory()->create();

    $this->actingAs($user, 'web')
        ->postJson('/api/v1/app/projects', [
            'name' => $name,
            'repository_url' => 'https://github.com/user/repo',
            'branch' => 'main',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['name' => 'dicadangkan Sakala']);

    expect(Project::query()->where('slug', 'edge')->exists())->toBeFalse();
})->with(['edge', 'Edge', ' edge ']);

test('renaming a project to S3 keeps its slug, so it never takes the object storage host', function (): void {
    $user = User::factory()->create();
    $project = Project::factory()->create(['user_id' => $user->id, 'slug' => 'my-app']);

    $this->actingAs($user, 'web')
        ->putJson("/api/v1/app/projects/{$project->id}", [
            'name' => 'S3',
            'repository_url' => 'https://github.com/user/repo',
            'branch' => 'main',
        ])
        ->assertOk();

    expect($project->fresh()->slug)->toBe('my-app');
});

test('slug does not change on rename (matches current impl)', function () {
    $user = User::factory()->create();
    $project = Project::factory()->create(['user_id' => $user->id]);

    $response = $this->actingAs($user, 'web')
        ->putJson("/api/v1/app/projects/{$project->id}", [
            'name' => 'Renamed Project',
            'repository_url' => 'https://github.com/user/repo',
            'branch' => 'main',
        ]);

    $response->assertOk();
    $this->assertDatabaseHas('projects', [
        'id' => $project->id,
        'name' => 'Renamed Project',
        'slug' => $project->slug,
    ]);
});

test('soft-deleted projects return 404 (matches current impl)', function () {
    $user = User::factory()->create();
    $project = Project::factory()->create(['user_id' => $user->id]);
    $project->delete();

    $response = $this->actingAs($user, 'web')
        ->getJson("/api/v1/app/projects/{$project->id}");

    $response->assertNotFound();
});

test('pagination uses per_page parameter (matches current impl)', function () {
    $user = User::factory()->create();
    Project::factory()->count(20)->create(['user_id' => $user->id]);

    $response = $this->actingAs($user, 'web')
        ->getJson('/api/v1/app/projects?per_page=5');

    $response->assertOk();
    $response->assertJsonCount(5, 'data');
});

test('slug collision generates unique slug and default_domain on create', function () {
    $user = User::factory()->create();

    // First request: create project with name "My Dashboard"
    $firstResponse = $this->actingAs($user, 'web')
        ->postJson('/api/v1/app/projects', [
            'name' => 'My Dashboard',
            'repository_url' => 'https://github.com/user/repo-a',
            'branch' => 'main',
        ]);

    // Second request: create another project with the same name but different repo
    $secondResponse = $this->actingAs($user, 'web')
        ->postJson('/api/v1/app/projects', [
            'name' => 'My Dashboard',
            'repository_url' => 'https://github.com/user/repo-b',
            'branch' => 'main',
        ]);

    // Third request: create another project with the same name but different repo
    $thirdResponse = $this->actingAs($user, 'web')
        ->postJson('/api/v1/app/projects', [
            'name' => 'My Dashboard',
            'repository_url' => 'https://github.com/user/repo-c',
            'branch' => 'main',
        ]);

    // Assertions for first request
    $firstResponse->assertCreated();

    // Assertions for second request
    $secondResponse->assertCreated();
    $secondProject = Project::where('name', 'My Dashboard')->where('repository_url', 'https://github.com/user/repo-b')->first();
    $this->assertNotNull($secondProject, 'Second project not found in database');
    $this->assertEquals('my-dashboard-1', $secondProject->slug);
    $this->assertStringContainsString('my-dashboard-1', $secondProject->default_domain);

    // Assertions for third request
    $thirdResponse->assertCreated();
    $thirdProject = Project::where('name', 'My Dashboard')->where('repository_url', 'https://github.com/user/repo-c')->first();
    $this->assertNotNull($thirdProject, 'Third project not found in database');
    $this->assertEquals('my-dashboard-2', $thirdProject->slug);
    $this->assertStringContainsString('my-dashboard-2', $thirdProject->default_domain);
});
