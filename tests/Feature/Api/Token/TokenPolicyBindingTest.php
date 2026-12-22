<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Models\Classroom;
use App\Models\ManagedBucket;
use App\Models\ManagedDatabase;
use App\Models\ManagedValkey;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Gate;

/*
 * Policies other than ProjectPolicy, for a request made with a personal access
 * token (api #130, PR C). None of their routes is on the token API
 * (TokenApiRouteTableTest), and they hold even if one were: a token reaches
 * only its workspace, never with the admin bypass, and nothing of Learn.
 */

uses(LazilyRefreshDatabase::class);

/**
 * @return array{home: Workspace, other: Workspace, resources: array<string, array{0: object, 1: object}>}
 */
function tokenPolicyWorld(User $user): array
{
    $home = teamWorkspace($user);
    $other = teamWorkspace($user);
    $node = databaseNode();

    return [
        'home' => $home,
        'other' => $other,
        'resources' => [
            'database' => [ManagedDatabase::factory()->inWorkspace($home)->onNode($node)->create(), ManagedDatabase::factory()->inWorkspace($other)->onNode($node)->create()],
            'bucket' => [ManagedBucket::factory()->inWorkspace($home)->onNode($node)->create(), ManagedBucket::factory()->inWorkspace($other)->onNode($node)->create()],
            'valkey' => [ManagedValkey::factory()->inWorkspace($home)->onNode($node)->create(), ManagedValkey::factory()->inWorkspace($other)->onNode($node)->create()],
        ],
    ];
}

test('database, bucket, and Valkey policies bind a token to its workspace, and the session keeps every role answer', function (): void {
    $user = User::factory()->create();
    $world = tokenPolicyWorld($user);
    $session = User::query()->findOrFail($user->id);
    $user->withAccessToken(issueApiToken($user, $world['home'])->token);

    foreach ($world['resources'] as $kind => [$own, $foreign]) {
        foreach (['view', 'update', 'delete', 'viewCredentials'] as $ability) {
            expect(Gate::forUser($user)->allows($ability, $own))->toBeTrue("{$kind} {$ability} own")
                ->and(Gate::forUser($user)->allows($ability, $foreign))->toBeFalse("{$kind} {$ability} foreign")
                ->and(Gate::forUser($session)->allows($ability, $foreign))->toBeTrue("{$kind} {$ability} session");
        }

        $class = $own::class;

        expect(Gate::forUser($user)->allows('viewAny', [$class, $world['home']]))->toBeTrue()
            ->and(Gate::forUser($user)->allows('create', [$class, $world['other']]))->toBeFalse()
            ->and(Gate::forUser($session)->allows('create', [$class, $world['other']]))->toBeTrue();
    }
});

test('an admin token gets no bypass on databases, buckets, Valkey, or workspaces', function (): void {
    $admin = User::factory()->create(['role' => UserRole::Admin]);
    $stranger = User::factory()->create();
    $world = tokenPolicyWorld($stranger);
    $admin->withAccessToken(issueApiToken($admin)->token);

    foreach ($world['resources'] as $kind => [$own]) {
        expect(Gate::forUser($admin)->allows('view', $own))->toBeFalse($kind)
            ->and(Gate::forUser(User::query()->findOrFail($admin->id))->allows('view', $own))->toBeTrue("{$kind} admin session");
    }

    expect(Gate::forUser($admin)->allows('view', $world['home']))->toBeFalse();
});

test('the workspace policy answers a token only for its own workspace', function (): void {
    $user = User::factory()->create();
    $home = teamWorkspace($user);
    $other = teamWorkspace($user);
    $user->withAccessToken(issueApiToken($user, $home)->token);

    expect(Gate::forUser($user)->allows('view', $home))->toBeTrue()
        ->and(Gate::forUser($user)->allows('update', $home))->toBeTrue()
        ->and(Gate::forUser($user)->allows('view', $other))->toBeFalse()
        ->and(Gate::forUser($user)->allows('manageMembers', $other))->toBeFalse()
        ->and(Gate::forUser(User::query()->findOrFail($user->id))->allows('view', $other))->toBeTrue();
});

test('no token reaches a class, even its own staff\'s', function (): void {
    $teacher = User::factory()->create();
    $host = teamWorkspace($teacher);
    $classroom = Classroom::factory()->for($host, 'host')->create();
    $session = User::query()->findOrFail($teacher->id);
    $teacher->withAccessToken(issueApiToken($teacher, $host)->token);

    expect(Gate::forUser($teacher)->allows('viewAny', [Classroom::class, $host]))->toBeFalse()
        ->and(Gate::forUser($teacher)->allows('view', $classroom))->toBeFalse()
        ->and(Gate::forUser($session)->allows('viewAny', [Classroom::class, $host]))->toBeTrue();
});
