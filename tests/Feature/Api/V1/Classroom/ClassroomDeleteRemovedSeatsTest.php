<?php

declare(strict_types=1);

use App\Actions\Classroom\DeleteOrphanClassSeatsAction;
use App\Actions\Project\DeleteProjectAction;
use App\Enums\WorkspaceType;
use App\Models\AuditEvent;
use App\Models\Classroom;
use App\Models\ClassroomEnrollment;
use App\Models\Project;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use App\Services\Learn\ClassSeatEraser;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

// Deleting a class with removed participants (ADR-026). Staging, 11
// December 2026: the class went, the removed participant's seat stayed with
// no enrollment pointing to it, so the sweep never deleted it and its owner
// could neither delete nor leave it (403).

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config(['sakala.learn.enabled' => true]);
    Queue::fake();
    Notification::fake();
    Http::fake();
    $this->travelTo(CarbonImmutable::parse('2026-12-11 08:00:00', 'UTC'));

    $this->teacher = User::factory()->create();
    $this->host = learnHost($this->teacher);
    $this->classroom = learnClassroom($this->teacher, $this->host);
    $this->token = learnJoinToken($this->teacher, $this->classroom);

    $this->participant = User::factory()->create();
    $this->seat = learnJoin($this->participant, $this->token);
    $this->enrollment = ClassroomEnrollment::query()->where('user_id', $this->participant->id)->sole();
    $this->project = learnRunningProject($this->seat, $this->participant);
});

function removeFromClass(object $test, string $enrollmentId): void
{
    $test->actingAs($test->teacher, 'web')
        ->deleteJson("/api/v1/app/classrooms/{$test->classroom->id}/participants/{$enrollmentId}")
        ->assertOk();
}

function deleteClass(object $test): TestResponse
{
    return $test->actingAs($test->teacher, 'web')->deleteJson("/api/v1/app/classrooms/{$test->classroom->id}");
}

test('deleting a class deletes the empty seat of a removed participant with it', function (): void {
    removeFromClass($this, $this->enrollment->id);
    // The participant deleted the project, so the seat holds nothing any more.
    app(DeleteProjectAction::class)->handle($this->project, $this->participant);

    deleteClass($this)->assertNoContent();

    expect(Classroom::query()->whereKey($this->classroom->id)->exists())->toBeFalse()
        ->and(Workspace::query()->whereKey($this->seat->id)->exists())->toBeFalse()
        ->and(WorkspaceMember::query()->where('workspace_id', $this->seat->id)->exists())->toBeFalse()
        ->and(Project::withTrashed()->findOrFail($this->project->id)->workspace_id)->toBeNull()
        ->and(Workspace::query()->where('type', WorkspaceType::ClassSeat)->count())->toBe(0);
    expect(AuditEvent::query()->where('action', 'classroom.seat_deleted')->sole()->metadata)
        ->toMatchArray(['seat_workspace_id' => $this->seat->id, 'reason' => ClassSeatEraser::REASON_CLASSROOM_DELETED])
        ->and(AuditEvent::query()->where('action', 'workspace.deleted')->where('subject_id', $this->seat->id)->exists())->toBeTrue()
        ->and(AuditEvent::query()->where('action', 'classroom.deleted')->exists())->toBeTrue();

    // The participant's own workspaces still work: nothing left in the list that 403s.
    $this->actingAs($this->participant, 'web')->getJson('/api/v1/app/workspaces')
        ->assertOk()
        ->assertJsonMissing(['id' => $this->seat->id]);
});

test('a removed seat that still holds a project keeps its date, and the class waits for it', function (): void {
    removeFromClass($this, $this->enrollment->id);
    $deletesAt = CarbonImmutable::now()->addDays(14)->toAtomString();

    deleteClass($this)
        ->assertConflict()
        ->assertExactJson([
            'message' => 'Kelas ini masih punya 1 ruang peserta yang dikeluarkan dan masih berisi proyek atau resource. Kelas bisa dihapus setelah ruang itu dihapus sesuai jadwalnya.',
            'code' => 'CLASSROOM_REMOVED_SEATS_PENDING',
            'seats' => 1,
            'deletes_at' => $deletesAt,
        ]);

    expect(Classroom::query()->whereKey($this->classroom->id)->exists())->toBeTrue()
        ->and(Workspace::query()->whereKey($this->seat->id)->exists())->toBeTrue()
        ->and(Project::query()->whereKey($this->project->id)->exists())->toBeTrue()
        ->and(AuditEvent::query()->where('action', 'classroom.deleted')->exists())->toBeFalse();

    // The sweep deletes the seat on its date; then the class goes.
    $this->travelTo(CarbonImmutable::parse($deletesAt)->addMinute());
    expect(learnSweep()->seatsDeleted)->toBe(1);

    deleteClass($this)->assertNoContent();
    expect(Workspace::query()->where('type', WorkspaceType::ClassSeat)->count())->toBe(0);
});

test('a class with an active participant is refused before any removed seat is touched', function (): void {
    removeFromClass($this, $this->enrollment->id);
    app(DeleteProjectAction::class)->handle($this->project, $this->participant);
    learnJoin(User::factory()->create(), $this->token);

    deleteClass($this)->assertConflict()->assertJson(['code' => 'CLASSROOM_NOT_EMPTY', 'participants' => 1]);

    expect(Workspace::query()->whereKey($this->seat->id)->exists())->toBeTrue()
        ->and($this->enrollment->refresh()->seat_workspace_id)->toBe($this->seat->id)
        ->and(AuditEvent::query()->where('action', 'classroom.seat_deleted')->exists())->toBeFalse();
});

test('with one empty and one occupied removed seat, the empty one goes and the class waits for the other', function (): void {
    $second = User::factory()->create();
    $secondSeat = learnJoin($second, $this->token);
    $secondEnrollment = ClassroomEnrollment::query()->where('user_id', $second->id)->sole();
    removeFromClass($this, $this->enrollment->id);
    removeFromClass($this, $secondEnrollment->id);
    app(DeleteProjectAction::class)->handle($this->project, $this->participant);
    learnRunningProject($secondSeat, $second);

    deleteClass($this)->assertConflict()->assertJsonPath('seats', 1);

    expect(Workspace::query()->whereKey($this->seat->id)->exists())->toBeFalse()
        ->and(Workspace::query()->whereKey($secondSeat->id)->exists())->toBeTrue()
        ->and(AuditEvent::query()->where('action', 'classroom.seat_deleted')->sole()->actor_id)->toBe((string) $this->teacher->id);
});

// ─── Seats left behind before the fix ───────────────────────────────────────

/** A removed participant's seat whose class was deleted the old way: no enrollment points to it. */
function orphanSeat(object $test): Workspace
{
    removeFromClass($test, $test->enrollment->id);
    DB::table('classroom_enrollments')->where('id', $test->enrollment->id)->delete();

    return $test->seat;
}

test('the repair command lists orphan seats on a dry run and deletes nothing', function (): void {
    $orphan = orphanSeat($this);

    $this->artisan('classrooms:delete-orphan-seats', ['--dry-run' => true])
        ->expectsOutput($orphan->id.' holds content, deletes_at '.CarbonImmutable::now()->addDays(14)->toAtomString())
        ->expectsOutput('1 orphan class seat(s) found; nothing deleted (dry run).')
        ->assertSuccessful();

    expect(Workspace::query()->whereKey($orphan->id)->exists())->toBeTrue()
        ->and(Project::query()->whereKey($this->project->id)->exists())->toBeTrue();
});

test('the repair command deletes an empty orphan seat at once, and running it again does nothing', function (): void {
    app(DeleteProjectAction::class)->handle($this->project, $this->participant);
    $orphan = orphanSeat($this);
    // A seat that an enrollment still points to is never an orphan.
    $other = learnJoin(User::factory()->create(), $this->token);

    $this->artisan('classrooms:delete-orphan-seats')
        ->expectsOutput('1 orphan class seat(s) found: deleted 1, 0 wait for their announced date, 0 wait for their nodes, 0 failed; run again for the rest.')
        ->assertSuccessful();

    expect(Workspace::query()->whereKey($orphan->id)->exists())->toBeFalse()
        ->and(Workspace::query()->whereKey($other->id)->exists())->toBeTrue()
        ->and(Project::withTrashed()->findOrFail($this->project->id)->workspace_id)->toBeNull()
        ->and(AuditEvent::query()->where('action', 'workspace.deleted')->where('subject_id', $orphan->id)->sole()->metadata)
        ->toMatchArray(['reason' => DeleteOrphanClassSeatsAction::REASON, 'type' => 'class_seat']);

    $this->artisan('classrooms:delete-orphan-seats')
        ->expectsOutput('0 orphan class seat(s) found: deleted 0, 0 wait for their announced date, 0 wait for their nodes, 0 failed; run again for the rest.')
        ->assertSuccessful();
});

test('an orphan seat that still holds a project waits for the date its owner was told, unless forced', function (): void {
    $orphan = orphanSeat($this);

    $this->artisan('classrooms:delete-orphan-seats')
        ->expectsOutput('1 orphan class seat(s) found: deleted 0, 1 wait for their announced date, 0 wait for their nodes, 0 failed; run again for the rest.')
        ->assertSuccessful();
    expect(Project::query()->whereKey($this->project->id)->exists())->toBeTrue();

    // After the date it goes, project and all.
    $this->travel(15)->days();
    $this->artisan('classrooms:delete-orphan-seats')->assertSuccessful();
    expect(Workspace::query()->whereKey($orphan->id)->exists())->toBeFalse()
        ->and(Project::withTrashed()->findOrFail($this->project->id)->trashed())->toBeTrue();
});

test('forcing deletes an orphan seat that still holds a project before its date', function (): void {
    $orphan = orphanSeat($this);

    $this->artisan('classrooms:delete-orphan-seats', ['--force' => true])
        ->expectsOutput('1 orphan class seat(s) found: deleted 1, 0 wait for their announced date, 0 wait for their nodes, 0 failed; run again for the rest.')
        ->assertSuccessful();

    expect(Workspace::query()->whereKey($orphan->id)->exists())->toBeFalse()
        ->and(Project::withTrashed()->findOrFail($this->project->id)->trashed())->toBeTrue();
});

test('while the purge is paused neither the repair command nor deleting a class deletes a seat', function (): void {
    config(['sakala.learn.purge_paused' => true]);
    removeFromClass($this, $this->enrollment->id);
    app(DeleteProjectAction::class)->handle($this->project, $this->participant);

    deleteClass($this)->assertConflict()->assertJsonPath('code', 'CLASSROOM_REMOVED_SEATS_PENDING')->assertJsonPath('seats', 1);
    expect(Workspace::query()->whereKey($this->seat->id)->exists())->toBeTrue();

    DB::table('classroom_enrollments')->where('id', $this->enrollment->id)->delete();
    $this->artisan('classrooms:delete-orphan-seats', ['--force' => true])
        ->expectsOutput('SAKALA_CLASSROOM_PURGE_PAUSED is on: 1 orphan class seat(s) found, nothing deleted.')
        ->assertSuccessful();
    expect(Workspace::query()->whereKey($this->seat->id)->exists())->toBeTrue();
});
