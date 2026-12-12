<?php

declare(strict_types=1);

use App\Actions\Project\ServeStaticFilesAction;
use App\Enums\DeploymentBuildMode;
use App\Enums\DeploymentStatus;
use App\Enums\DeploymentTrigger;
use App\Enums\ProjectStatus;
use App\Enums\ServingMode;
use App\Models\AgentNode;
use App\Models\Deployment;
use App\Models\DeploymentEvent;
use App\Models\Project;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

/*
 * projects:serve-static-files (design audit/DESIGN_SEO_SLEEP_2026-12-11.md,
 * part a, "Migrasi"): live static sites that run as containers are deployed
 * again from their live image so a node with `static-files` serves them.
 */

const SERVE_STATIC_NODE_CAPABILITIES = [...ROLLBACK_CAPABILITIES, AgentNode::STATIC_FILES_CAPABILITY];

/**
 * A live team project on a node with `$capabilities`, inspected as `$stack`,
 * deployed through the real action and succeeded as a container.
 *
 * @return array{project: Project, live: Deployment, team: array<string, mixed>}
 */
function serveStaticLiveSite(string $stack = 'vite-spa', array $capabilities = SERVE_STATIC_NODE_CAPABILITIES, array $attributes = []): array
{
    rollbackNode($capabilities);
    ['team' => $team, 'project' => $project] = rollbackProject([], [
        ...inspectedProjectAttributes(railpackStackInspection($stack)),
        'root_directory' => null,
        'build_command' => null,
        'start_command' => null,
        'release_command' => null,
        'configured_port' => null,
        ...$attributes,
    ]);
    $live = rollbackSucceed(rollbackDeploy($project, $team['owner'], ROLLBACK_OLD_COMMIT))->fresh();

    return ['project' => $project->fresh(), 'live' => $live, 'team' => $team];
}

beforeEach(function (): void {
    config(['sakala.static_files.enabled' => true]);
});

test('it needs exactly one of --dry-run or --force', function (array $options): void {
    serveStaticLiveSite();

    $this->artisan('projects:serve-static-files', $options)
        ->expectsOutputToContain('Pass exactly one of --dry-run or --force.')
        ->assertExitCode(2);

    expect(Deployment::query()->count())->toBe(1);
})->with([
    'neither' => [[]],
    'both' => [['--dry-run' => true, '--force' => true]],
]);

test('it refuses while the feature is off, because a redeploy would run a container again', function (): void {
    config(['sakala.static_files.enabled' => false]);
    serveStaticLiveSite();

    $this->artisan('projects:serve-static-files', ['--force' => true])
        ->expectsOutputToContain('SAKALA_STATIC_FILES_ENABLED is off')
        ->assertFailed();

    expect(Deployment::query()->count())->toBe(1);
});

test('a dry run lists the static sites that run as containers on a static-files node and changes nothing', function (): void {
    ['project' => $site, 'live' => $live] = serveStaticLiveSite();

    $this->artisan('projects:serve-static-files', ['--dry-run' => true])
        ->expectsOutputToContain('[DRY RUN] 1 project(s) would be redeployed')
        ->expectsOutputToContain($site->slug)
        ->expectsOutputToContain('reused')
        ->assertSuccessful();

    expect(Deployment::query()->count())->toBe(1);
});

test('only live static sites on a node with static-files are candidates', function (string $case): void {
    ['project' => $project, 'live' => $live] = match ($case) {
        'server' => serveStaticLiveSite('express', attributes: ['start_command' => 'node server.js']),
        'node without static-files' => serveStaticLiveSite(capabilities: ROLLBACK_CAPABILITIES),
        'release command' => serveStaticLiveSite(attributes: ['release_command' => 'node migrate.js']),
        default => serveStaticLiveSite(),
    };

    match ($case) {
        'already files' => $live->update(['serving_mode' => ServingMode::Files]),
        'suspended' => $project->update(['status' => ProjectStatus::Suspended]),
        'deployment in progress' => Deployment::factory()->for($project)->create(['status' => DeploymentStatus::Queued, 'sequence' => 2]),
        default => null,
    };

    expect(app(ServeStaticFilesAction::class)->candidates())->toBe([]);
})->with(['server', 'node without static-files', 'release command', 'already files', 'suspended', 'deployment in progress']);

test('--project narrows the run to the named projects, by slug or ID', function (): void {
    ['project' => $first] = serveStaticLiveSite();
    ['project' => $second] = serveStaticLiveSite();

    $action = app(ServeStaticFilesAction::class);

    expect(array_map(static fn ($candidate): string => $candidate->project->id, $action->candidates([$first->slug])))->toBe([$first->id])
        ->and(array_map(static fn ($candidate): string => $candidate->project->id, $action->candidates([$second->id])))->toBe([$second->id])
        ->and($action->candidates(['no-such-project']))->toBe([]);
});

test('--force redeploys the live version from its image, once', function (): void {
    ['project' => $project, 'live' => $live] = serveStaticLiveSite();

    $this->artisan('projects:serve-static-files', ['--force' => true])
        ->expectsOutputToContain('1 of 1 redeploy(s) started.')
        ->assertSuccessful();

    $redeploy = Deployment::query()->where('project_id', $project->id)->where('sequence', 2)->sole();

    expect($redeploy->trigger)->toBe(DeploymentTrigger::System)
        ->and($redeploy->commit_sha)->toBe($live->commit_sha)
        ->and($redeploy->settings_source_deployment_id)->toBe($live->id)
        ->and($redeploy->build_mode)->toBe(DeploymentBuildMode::Reused)
        ->and($redeploy->image_source_deployment_id)->toBe($live->id)
        ->and($redeploy->requested_by)->toBe($live->requested_by)
        ->and($redeploy->idempotency_key)->toBe(ServeStaticFilesAction::IDEMPOTENCY_PREFIX.$live->id.':1')
        ->and($redeploy->agent_node_id)->toBe($live->agent_node_id);

    // In progress now: a second run leaves it alone.
    $this->artisan('projects:serve-static-files', ['--force' => true])
        ->expectsOutputToContain('Nothing to do.')
        ->assertSuccessful();

    expect(Deployment::query()->where('project_id', $project->id)->count())->toBe(2);
});

test('a redeploy that cannot start is reported with its reason and the others go on', function (): void {
    ['project' => $blocked, 'live' => $live, 'team' => $team] = serveStaticLiveSite();
    ['project' => $open] = serveStaticLiveSite();
    // Whoever deployed the live version may only view the project now.
    $live->update(['requested_by' => $team['viewer']->id]);

    $this->artisan('projects:serve-static-files', ['--force' => true])
        ->expectsOutputToContain('requester_cannot_deploy')
        ->expectsOutputToContain('1 of 2 redeploy(s) started.')
        ->assertSuccessful();

    expect(Deployment::query()->where('project_id', $open->id)->count())->toBe(2)
        ->and(Deployment::query()->where('project_id', $blocked->id)->count())->toBe(1);
});

test('a site the node already kept as a container, or one this command redeployed, is not picked again', function (string $case): void {
    ['project' => $project, 'live' => $live] = serveStaticLiveSite();

    match ($case) {
        'node kept a container' => DeploymentEvent::factory()->for($live)->create([
            'type' => ServeStaticFilesAction::STATIC_FILES_SKIPPED_EVENT,
            'metadata' => ['reason' => 'caddyfile_changed'],
        ]),
        default => $live->update(['idempotency_key' => ServeStaticFilesAction::IDEMPOTENCY_PREFIX.Str::uuid().':1']),
    };

    expect(app(ServeStaticFilesAction::class)->candidates())->toBe([]);
})->with(['node kept a container', 'redeployed by this command']);

test('a redeploy that failed leaves the live version a candidate, and the next run starts a new attempt', function (): void {
    ['project' => $project, 'live' => $live] = serveStaticLiveSite();

    $this->artisan('projects:serve-static-files', ['--force' => true])->assertSuccessful();
    $first = Deployment::query()->where('project_id', $project->id)->where('sequence', 2)->sole();
    $first->update(['status' => DeploymentStatus::Failed, 'finished_at' => now()]);

    $this->artisan('projects:serve-static-files', ['--force' => true])
        ->expectsOutputToContain('1 of 1 redeploy(s) started.')
        ->assertSuccessful();

    $second = Deployment::query()->where('project_id', $project->id)->where('sequence', 3)->sole();

    expect($first->idempotency_key)->toBe(ServeStaticFilesAction::IDEMPOTENCY_PREFIX.$live->id.':1')
        ->and($second->idempotency_key)->toBe(ServeStaticFilesAction::IDEMPOTENCY_PREFIX.$live->id.':2');
});
