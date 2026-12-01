<?php

declare(strict_types=1);

use App\Enums\ClassroomStaffRole;
use App\Enums\WorkspaceRole;
use App\Exceptions\Classroom\ClassroomArchivedException;
use App\Models\Assignment;
use App\Models\AuditEvent;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;

// Teachers manage a class's assignments; mentors and participants read them
// (ADR-026, slice A3).

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config(['sakala.learn.enabled' => true]);
    Notification::fake();

    $this->teacher = User::factory()->create();
    $this->host = learnHost($this->teacher);
    $this->classroom = learnClassroom($this->teacher, $this->host);
    $this->token = learnJoinToken($this->teacher, $this->classroom);

    $this->mentor = User::factory()->create();
    addWorkspaceMember($this->host, $this->mentor, WorkspaceRole::Viewer);
    addClassroomStaff($this->classroom, $this->mentor, ClassroomStaffRole::Mentor);

    $this->participant = User::factory()->create();
    learnJoin($this->participant, $this->token);
});

function assignmentsUrl(object $test): string
{
    return "/api/v1/app/classrooms/{$test->classroom->id}/assignments";
}

/** @return array<string, mixed> */
function assignmentBody(array $overrides = []): array
{
    return [
        'title' => 'Deploy halaman profil',
        'due_at' => CarbonImmutable::now()->addWeek()->toAtomString(),
        ...$overrides,
    ];
}

test('every assignment endpoint answers 404 while the flag is off', function (): void {
    $assignment = learnAssignment($this->teacher, $this->classroom);
    config(['sakala.learn.enabled' => false]);
    $this->actingAs($this->teacher, 'web');

    $this->getJson(assignmentsUrl($this))->assertNotFound();
    $this->postJson(assignmentsUrl($this), assignmentBody())->assertNotFound();
    $this->putJson(assignmentsUrl($this).'/order', ['assignment_ids' => [$assignment->id]])->assertNotFound();
    $this->getJson("/api/v1/app/classrooms/{$this->classroom->id}/me/assignments")->assertNotFound();

    foreach (['', '/summary', '/participants', '/submission', '/submission/checks'] as $suffix) {
        $this->getJson("/api/v1/app/assignments/{$assignment->id}{$suffix}")->assertNotFound();
    }

    $this->patchJson("/api/v1/app/assignments/{$assignment->id}", ['title' => 'x'])->assertNotFound();
    $this->deleteJson("/api/v1/app/assignments/{$assignment->id}")->assertNotFound();
    $this->postJson("/api/v1/app/assignments/{$assignment->id}/checks")->assertNotFound();
    $this->postJson("/api/v1/app/assignments/{$assignment->id}/submission")->assertNotFound();
    $this->putJson("/api/v1/app/assignments/{$assignment->id}/project", ['project_id' => $assignment->id])->assertNotFound();
});

test('a teacher creates an assignment with defaults and the template stored as owner/repo', function (): void {
    $response = $this->actingAs($this->teacher, 'web')
        ->postJson(assignmentsUrl($this), assignmentBody([
            'description' => "Langkah 1\nLangkah 2",
            'template_repository' => 'https://github.com/gmedia/sakala-examples/tree/main/node',
        ]))
        ->assertCreated();

    // The exact shape: no grade, score, or grading comment anywhere.
    expect(array_keys($response->json('data')))->toBe([
        'id', 'classroom_id', 'title', 'description', 'template_repository', 'template_url', 'template_generate_url',
        'check_path', 'due_at', 'allows_late', 'position', 'created_at', 'updated_at',
    ]);

    $response->assertJsonPath('data.template_repository', 'gmedia/sakala-examples')
        ->assertJsonPath('data.template_url', 'https://github.com/gmedia/sakala-examples')
        ->assertJsonPath('data.template_generate_url', 'https://github.com/gmedia/sakala-examples/generate')
        ->assertJsonPath('data.check_path', '/')
        ->assertJsonPath('data.allows_late', true)
        ->assertJsonPath('data.position', 1)
        ->assertJsonPath('data.description', "Langkah 1\nLangkah 2");

    expect(AuditEvent::query()->where('action', 'assignment.created')->sole()->metadata)->toBe([
        'host_workspace_id' => $this->host->id,
        'assignment_id' => $response->json('data.id'),
        'allows_late' => true,
        'has_template' => true,
    ]);
});

test('no table of Learn has a grade, score, or grading comment column', function (): void {
    foreach (['assignments', 'assignment_submissions', 'assignment_checks'] as $table) {
        foreach (Schema::getColumnListing($table) as $column) {
            expect($column)->not->toMatch('/grade|score|nilai|mark|comment|feedback|point/i');
        }
    }
});

test('assignment input is validated: title, description, template, due date, and check path', function (array $body, string $field): void {
    $this->actingAs($this->teacher, 'web')
        ->postJson(assignmentsUrl($this), assignmentBody($body))
        ->assertUnprocessable()
        ->assertJsonValidationErrors($field);
})->with([
    'missing title' => [['title' => ''], 'title'],
    'long title' => [['title' => str_repeat('a', 121)], 'title'],
    'title with a control character' => [['title' => "Tugas\u{202E}1"], 'title'],
    'long description' => [['description' => str_repeat('a', 2001)], 'description'],
    'description with NUL' => [['description' => "a\0b"], 'description'],
    'template not on GitHub' => [['template_repository' => 'https://gitlab.com/a/b'], 'template_repository'],
    'due in the past' => [['due_at' => '2000-01-01T00:00:00+07:00'], 'due_at'],
    'due after the class ends' => [['due_at' => CarbonImmutable::now()->addMonths(4)->toAtomString()], 'due_at'],
    'unsafe check path' => [['check_path' => '//evil.example'], 'check_path'],
]);

test('only teachers manage assignments; mentors and participants read them; outsiders and non-staff owners get 403', function (): void {
    $assignment = learnAssignment($this->teacher, $this->classroom);
    $owner = User::factory()->create();
    addWorkspaceMember($this->host, $owner, WorkspaceRole::Owner);
    $outsider = User::factory()->create();

    foreach ([$this->mentor, $this->participant, $owner, $outsider] as $user) {
        $this->actingAs($user, 'web')->postJson(assignmentsUrl($this), assignmentBody())->assertForbidden();
        $this->actingAs($user, 'web')->patchJson("/api/v1/app/assignments/{$assignment->id}", ['title' => 'Diubah'])->assertForbidden();
        $this->actingAs($user, 'web')->deleteJson("/api/v1/app/assignments/{$assignment->id}")->assertForbidden();
        $this->actingAs($user, 'web')->putJson(assignmentsUrl($this).'/order', ['assignment_ids' => [$assignment->id]])->assertForbidden();
    }

    $this->actingAs($this->mentor, 'web')->getJson(assignmentsUrl($this))->assertOk()->assertJsonCount(1, 'data');
    $this->actingAs($this->mentor, 'web')->getJson("/api/v1/app/assignments/{$assignment->id}")->assertOk();
    $this->actingAs($this->participant, 'web')->getJson("/api/v1/app/assignments/{$assignment->id}")->assertOk()
        ->assertJsonPath('data.title', 'Deploy halaman profil');

    // The staff list is for staff; a participant reads their own list.
    $this->actingAs($this->participant, 'web')->getJson(assignmentsUrl($this))->assertForbidden();

    foreach ([$owner, $outsider] as $user) {
        $this->actingAs($user, 'web')->getJson(assignmentsUrl($this))->assertForbidden();
        $this->actingAs($user, 'web')->getJson("/api/v1/app/assignments/{$assignment->id}")->assertForbidden();
        $this->actingAs($user, 'web')->getJson("/api/v1/app/assignments/{$assignment->id}/summary")->assertForbidden();
    }
});

test('staff of class A are refused on the assignments of class B on the same host', function (): void {
    $otherTeacher = User::factory()->create();
    addWorkspaceMember($this->host, $otherTeacher, WorkspaceRole::Member);
    $classB = learnClassroom($otherTeacher, $this->host, ['name' => 'Kelas B']);
    $assignmentB = learnAssignment($otherTeacher, $classB);

    foreach ([$this->teacher, $this->mentor] as $staff) {
        $this->actingAs($staff, 'web')->getJson("/api/v1/app/classrooms/{$classB->id}/assignments")->assertForbidden();
        $this->actingAs($staff, 'web')->getJson("/api/v1/app/assignments/{$assignmentB->id}")->assertForbidden();
        $this->actingAs($staff, 'web')->getJson("/api/v1/app/assignments/{$assignmentB->id}/summary")->assertForbidden();
        $this->actingAs($staff, 'web')->getJson("/api/v1/app/assignments/{$assignmentB->id}/participants")->assertForbidden();
        $this->actingAs($staff, 'web')->postJson("/api/v1/app/assignments/{$assignmentB->id}/checks")->assertForbidden();
    }

    $this->actingAs($this->teacher, 'web')->patchJson("/api/v1/app/assignments/{$assignmentB->id}", ['title' => 'x'])->assertForbidden();
    // A participant of class A reads nothing of class B.
    $this->actingAs($this->participant, 'web')->getJson("/api/v1/app/assignments/{$assignmentB->id}")->assertForbidden();
    $this->actingAs($this->participant, 'web')->getJson("/api/v1/app/classrooms/{$classB->id}/me/assignments")->assertForbidden();
});

test('a teacher changes, reorders, and deletes assignments; the audit names fields, not values', function (): void {
    $first = learnAssignment($this->teacher, $this->classroom, ['title' => 'Satu']);
    $second = learnAssignment($this->teacher, $this->classroom, ['title' => 'Dua']);
    $this->actingAs($this->teacher, 'web');

    $this->patchJson("/api/v1/app/assignments/{$first->id}", ['title' => 'Satu baru', 'allows_late' => false, 'check_path' => '/health', 'template_repository' => 'gmedia/contoh'])
        ->assertOk()
        ->assertJsonPath('data.title', 'Satu baru')
        ->assertJsonPath('data.allows_late', false)
        ->assertJsonPath('data.check_path', '/health');
    $this->patchJson("/api/v1/app/assignments/{$first->id}", ['template_repository' => null, 'description' => null])
        ->assertOk()
        ->assertJsonPath('data.template_repository', null)
        ->assertJsonPath('data.template_generate_url', null);

    expect(AuditEvent::query()->where('action', 'assignment.updated')->first()->metadata['fields'])
        ->toEqualCanonicalizing(['title', 'allows_late', 'check_path', 'template_repository']);

    $this->putJson(assignmentsUrl($this).'/order', ['assignment_ids' => [$second->id]])
        ->assertUnprocessable()->assertJsonValidationErrors('assignment_ids');
    $this->putJson(assignmentsUrl($this).'/order', ['assignment_ids' => [$second->id, $second->id]])
        ->assertUnprocessable()->assertJsonValidationErrors('assignment_ids');
    $this->putJson(assignmentsUrl($this).'/order', ['assignment_ids' => [$second->id, $first->id]])->assertNoContent();

    expect(array_column($this->getJson(assignmentsUrl($this))->json('data'), 'title'))->toBe(['Dua', 'Satu baru']);

    $this->deleteJson("/api/v1/app/assignments/{$second->id}")->assertNoContent();
    expect(Assignment::query()->pluck('id')->all())->toBe([$first->id])
        ->and(AuditEvent::query()->where('action', 'assignment.deleted')->sole()->metadata)
        ->toBe(['host_workspace_id' => $this->host->id, 'assignment_id' => $second->id, 'submissions' => 0]);
});

test('a class holds at most 50 assignments, and an ended class takes no new ones', function (): void {
    foreach (range(1, 50) as $n) {
        learnAssignment($this->teacher, $this->classroom, ['title' => "Tugas {$n}"]);
    }

    $this->actingAs($this->teacher, 'web')->postJson(assignmentsUrl($this), assignmentBody())
        ->assertUnprocessable()
        ->assertJsonPath('code', 'ASSIGNMENT_LIMIT_REACHED')
        ->assertJsonPath('limit', 50);

    $this->travelTo($this->classroom->ends_at->addMinute());
    Assignment::query()->delete();

    // Validation already refuses a due date after the class's end; the action refuses an ended class on its own.
    expect(fn () => learnAssignment($this->teacher, $this->classroom, ['due_at' => CarbonImmutable::now()->addDay()]))
        ->toThrow(ClassroomArchivedException::class);
});

test('an ended class refuses changes to an assignment but allows deleting it', function (): void {
    $assignment = learnAssignment($this->teacher, $this->classroom);
    $this->travelTo($this->classroom->ends_at->addMinute());

    $this->actingAs($this->teacher, 'web')->patchJson("/api/v1/app/assignments/{$assignment->id}", ['title' => 'x'])
        ->assertConflict()->assertJsonPath('code', 'CLASSROOM_ARCHIVED');
    $this->actingAs($this->teacher, 'web')->deleteJson("/api/v1/app/assignments/{$assignment->id}")->assertNoContent();
});

test('regression: an ended class answers CLASSROOM_ARCHIVED to its teachers before validating due_at, on POST and PATCH', function (): void {
    $assignment = learnAssignment($this->teacher, $this->classroom);
    $this->travelTo($this->classroom->ends_at->addMinute());
    $this->actingAs($this->teacher, 'web');

    // Every due_at is now after the class's end, which validation alone would answer with 422 errors.due_at.
    foreach ([assignmentBody(), assignmentBody(['due_at' => 'bukan tanggal']), []] as $body) {
        $this->postJson(assignmentsUrl($this), $body)
            ->assertConflict()
            ->assertJsonPath('code', 'CLASSROOM_ARCHIVED')
            ->assertJsonMissingPath('errors');
    }

    $this->patchJson("/api/v1/app/assignments/{$assignment->id}", ['due_at' => CarbonImmutable::now()->addDay()->toAtomString()])
        ->assertConflict()
        ->assertJsonPath('code', 'CLASSROOM_ARCHIVED')
        ->assertJsonMissingPath('errors');

    expect(Assignment::query()->count())->toBe(1);
});

test('an ended class still answers 403 to people who may not manage its assignments, never CLASSROOM_ARCHIVED', function (): void {
    $assignment = learnAssignment($this->teacher, $this->classroom);
    $otherTeacher = User::factory()->create();
    addWorkspaceMember($this->host, $otherTeacher, WorkspaceRole::Member);
    $classB = learnClassroom($otherTeacher, $this->host, ['name' => 'Kelas B', 'ends_at' => $this->classroom->ends_at->addMonth()]);
    $this->travelTo($this->classroom->ends_at->addMinute());

    foreach ([$this->mentor, $this->participant, $otherTeacher, User::factory()->create()] as $user) {
        $this->actingAs($user, 'web')->postJson(assignmentsUrl($this), assignmentBody())->assertForbidden()->assertJsonMissingPath('code');
        $this->actingAs($user, 'web')->patchJson("/api/v1/app/assignments/{$assignment->id}", ['due_at' => 'x'])->assertForbidden()->assertJsonMissingPath('code');
    }

    // Class B runs on: its teacher still gets validation, not CLASSROOM_ARCHIVED.
    expect($classB->ends_at->isFuture())->toBeTrue();
    $this->actingAs($otherTeacher, 'web')->postJson("/api/v1/app/classrooms/{$classB->id}/assignments", assignmentBody(['due_at' => 'x']))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('due_at');
});

test('deleting a class deletes its assignments', function (): void {
    $assignment = learnAssignment($this->teacher, $this->classroom);
    $this->classroom->enrollments()->delete();

    $this->actingAs($this->teacher, 'web')->deleteJson("/api/v1/app/classrooms/{$this->classroom->id}")->assertNoContent();

    expect(Assignment::query()->find($assignment->id))->toBeNull();
});
