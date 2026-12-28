<?php

declare(strict_types=1);

use App\Data\GitHub\SkippedPushData;
use App\Enums\DeploymentStatus;
use App\Enums\GithubInstallationStatus;
use App\Enums\NotificationCategory;
use App\Enums\UserRole;
use App\Models\AbuseReport;
use App\Models\AgentCommand;
use App\Models\AgentNode;
use App\Models\Assignment;
use App\Models\AssignmentSnapshot;
use App\Models\AuditEvent;
use App\Models\Deployment;
use App\Models\Feedback;
use App\Models\GithubInstallation;
use App\Models\InstitutionDomain;
use App\Models\InstitutionVerification;
use App\Models\LimitProfile;
use App\Models\OAuthAccount;
use App\Models\Project;
use App\Models\ProjectDomain;
use App\Models\User;
use App\Notifications\UserAlertNotification;
use App\Rules\PageNumber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;

// `page` of every list with numbered pages: one whose row offset overflows a
// 64-bit integer is a 422, not a 500, and the largest page allowed still
// works with the largest `per_page`. The token API's own lists are in
// TokenApiHardeningTest.

uses(RefreshDatabase::class);

/**
 * Every list with numbered pages in the Console's OpenAPI document, with the
 * largest `per_page` it takes.
 *
 * @return array<string, array{string, int}>
 */
function numberedPageLists(): array
{
    $lists = [
        ['/v1/admin/abuse-reports', 100],
        ['/v1/admin/agents', 100],
        ['/v1/admin/agents/{agent}/commands', 100],
        ['/v1/admin/assignment-snapshots', 100],
        ['/v1/admin/assignment-snapshots/totals', 100],
        ['/v1/admin/audit-events', 100],
        ['/v1/admin/classrooms', 100],
        ['/v1/admin/custom-domains', 100],
        ['/v1/admin/deployments/failures', 100],
        ['/v1/admin/feedback', 100],
        ['/v1/admin/institution-domains', 100],
        ['/v1/admin/institution-verifications', 100],
        ['/v1/admin/limit-profiles', 100],
        ['/v1/admin/projects', 100],
        ['/v1/admin/users', 100],
        ['/v1/admin/workspaces', 100],
        ['/v1/app/assignments/{assignment}/participants', 100],
        ['/v1/app/classrooms/{classroom}/participants', 100],
        ['/v1/app/github/installations/{installation}/repositories', 100],
        ['/v1/app/notifications', 50],
        ['/v1/app/projects', 6],
        ['/v1/app/projects/{project}/deployments', 6],
        ['/v1/app/projects/{project}/skipped-pushes', 100],
    ];

    return array_column(array_map(static fn (array $list): array => [$list[0], $list], $lists), 1, 0);
}

/**
 * The address of $path, with at least one row in its list: without rows the
 * paginator never sends the offset to the database. $user is an admin.
 */
function numberedPageUri(string $path, User $user): string
{
    config([
        'sakala.learn.enabled' => true,
        'sakala.custom_domains.enabled' => true,
        'sakala.campus_verification.enabled' => true,
        'sakala.abuse_reports.enabled' => true,
    ]);

    $project = Project::factory()->for($user)->create();

    $ids = match ($path) {
        '/v1/admin/abuse-reports' => ['report' => AbuseReport::factory()->create()->id],
        '/v1/admin/agents' => ['agent' => AgentNode::factory()->create()->id],
        '/v1/admin/agents/{agent}/commands' => ['agent' => AgentCommand::factory()->create(['agent_node_id' => AgentNode::factory()->create()->id])->agent_node_id],
        '/v1/admin/assignment-snapshots', '/v1/admin/assignment-snapshots/totals' => ['snapshot' => AssignmentSnapshot::query()->create([
            'classroom_name' => 'Pemrograman Web A',
            'assignment_title' => 'Deploy halaman profil',
            'due_at' => now(),
            'taken_at' => now(),
            'participants_count' => 1,
            'suppressed' => true,
        ])->id],
        '/v1/admin/audit-events' => ['event' => AuditEvent::factory()->create()->id],
        '/v1/admin/classrooms' => ['classroom' => learnClassroom($user, learnHost($user))->id],
        '/v1/admin/custom-domains' => ['domain' => ProjectDomain::factory()->create()->id],
        '/v1/admin/deployments/failures' => ['deployment' => Deployment::factory()->for($project)->create(['status' => DeploymentStatus::Failed])->id],
        '/v1/admin/feedback' => ['feedback' => Feedback::factory()->create()->id],
        '/v1/admin/institution-domains' => ['domain' => InstitutionDomain::query()->create(['domain' => 'kampus.ac.id'])->id],
        '/v1/admin/institution-verifications' => ['verification' => InstitutionVerification::factory()->create()->id],
        '/v1/admin/limit-profiles' => ['profile' => LimitProfile::factory()->create()->id],
        '/v1/app/classrooms/{classroom}/participants' => ['classroom' => numberedPageAssignment($user)->classroom_id],
        '/v1/app/assignments/{assignment}/participants' => ['assignment' => numberedPageAssignment($user)->id],
        '/v1/app/github/installations/{installation}/repositories' => ['installation' => numberedPageInstallation($user)->id],
        '/v1/app/projects/{project}/deployments' => ['project' => Deployment::factory()->for($project)->create()->project_id],
        '/v1/app/projects/{project}/skipped-pushes' => ['project' => AuditEvent::factory()->create([
            'subject_type' => Project::class,
            'subject_id' => $project->id,
            'action' => SkippedPushData::AUDIT_ACTION,
        ])->subject_id],
        '/v1/app/notifications' => $user->notify(new UserAlertNotification(NotificationCategory::ProjectIssue, 'Judul', 'Pesan')) ?? [],
        // Listed already: the admin, their workspace, and their project.
        '/v1/admin/projects', '/v1/admin/users', '/v1/admin/workspaces', '/v1/app/projects' => [],
    };

    return '/api'.preg_replace_callback('/\{(\w+)\}/', static fn (array $match): string => (string) $ids[$match[1]], $path);
}

/** An assignment of a class with one participant. */
function numberedPageAssignment(User $teacher): Assignment
{
    $classroom = learnClassroom($teacher, learnHost($teacher));
    learnJoin(User::factory()->create(), learnJoinToken($teacher, $classroom));

    return learnAssignment($teacher, $classroom);
}

/** An installation of $user whose only repository matches the search `sakala`. */
function numberedPageInstallation(User $user): GithubInstallation
{
    Http::fake(['api.github.com/*' => Http::response(['total_count' => 1, 'repositories' => [[
        'id' => 1,
        'name' => 'app',
        'full_name' => 'sakala/app',
        'private' => false,
        'clone_url' => 'https://github.com/sakala/app.git',
        'default_branch' => 'main',
        'pushed_at' => '2026-12-22T00:00:00Z',
    ]]])]);

    OAuthAccount::factory()->for($user)->create(['access_token' => 'user-access-token']);
    $installation = GithubInstallation::factory()->create(['status' => GithubInstallationStatus::Active]);
    $installation->users()->attach($user, ['last_verified_at' => now()]);

    return $installation;
}

/** @return array<string, int|string> */
function numberedPageQuery(string $path, int $page, int $maxPerPage): array
{
    // Only with `search` does the API count the offset into the repositories itself.
    return ['page' => $page, 'per_page' => $maxPerPage, ...(str_contains($path, '/github/') ? ['search' => 'sakala'] : [])];
}

test('a page whose row offset overflows is a 422', function (string $path, int $maxPerPage): void {
    $admin = User::factory()->create(['role' => UserRole::Admin]);
    $uri = numberedPageUri($path, $admin);

    $this->actingAs($admin, 'web')->getJson($uri.'?'.http_build_query(numberedPageQuery($path, PHP_INT_MAX, $maxPerPage)))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('page');
})->with(numberedPageLists());

test('the largest page allowed is an empty page', function (string $path, int $maxPerPage): void {
    $admin = User::factory()->create(['role' => UserRole::Admin]);
    $uri = numberedPageUri($path, $admin);

    $response = $this->actingAs($admin, 'web')->getJson($uri.'?'.http_build_query(numberedPageQuery($path, PageNumber::MAX, $maxPerPage)))->assertOk();

    // The totals of the snapshots are one object, whatever the page.
    if (! str_ends_with($path, '/totals')) {
        $response->assertJsonCount(0, 'data');
        expect($response->json('meta.total'))->toBeGreaterThan(0);
    }
})->with(numberedPageLists());

test('every list with a page parameter in the OpenAPI document is covered here', function (): void {
    config()->set('scramble.enabled', true);
    $documented = [];

    foreach ($this->getJson('/docs/api.json')->assertOk()->json('paths') as $path => $operations) {
        foreach ($operations as $operation) {
            if (in_array('page', array_column($operation['parameters'] ?? [], 'name'), true)) {
                $documented[] = $path;
            }
        }
    }

    expect($documented)->toEqualCanonicalizing(array_keys(numberedPageLists()));
});
