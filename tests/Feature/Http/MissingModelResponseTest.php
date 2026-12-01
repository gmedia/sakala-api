<?php

declare(strict_types=1);

use App\Enums\ClassroomStaffRole;
use App\Models\ClassroomEnrollment;
use App\Models\User;
use App\Support\Http\MissingModel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

// Laravel answers a missing route model with "No query results for model
// [App\Models\X] <id>", even with APP_DEBUG off. Every 404 for a missing
// record now carries one generic message instead (bootstrap/app.php).

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config(['app.debug' => false, 'sakala.learn.enabled' => true]);
    Notification::fake();

    $this->teacher = User::factory()->create();
    $this->host = learnHost($this->teacher);
    $this->classroom = learnClassroom($this->teacher, $this->host);
    $this->missingId = (string) Str::uuid7();
});

function assertGenericNotFound(TestResponse $response, string $id): void
{
    $response->assertNotFound()->assertExactJson(['message' => MissingModel::MESSAGE]);

    expect($response->getContent())->not->toContain('App\\\\Models')
        ->and($response->getContent())->not->toContain('No query results')
        ->and($response->getContent())->not->toContain($id);
}

test('regression: an invitation that does not exist answers a generic 404 that names no model and echoes no ID', function (): void {
    $this->actingAs($this->teacher, 'web');
    $base = "/api/v1/app/classrooms/{$this->classroom->id}/invitations/{$this->missingId}";

    assertGenericNotFound($this->postJson("{$base}/resend"), $this->missingId);
    assertGenericNotFound($this->deleteJson($base), $this->missingId);
});

test('an accepted row is a missing invitation, with the same body', function (): void {
    $tokens = learnInvite($this->teacher, $this->classroom, "nama,email\nAni,ani@example.test\n");
    $this->actingAs(User::factory()->create(), 'web')->postJson("/api/v1/app/classroom-invites/{$tokens['ani@example.test']}/accept")->assertCreated();
    $accepted = ClassroomEnrollment::query()->where('invited_email', 'ani@example.test')->sole();

    $this->actingAs($this->teacher, 'web');

    assertGenericNotFound($this->deleteJson("/api/v1/app/classrooms/{$this->classroom->id}/invitations/{$accepted->id}"), $accepted->id);
});

test('every Learn route that binds a model answers the same generic 404', function (): void {
    $this->actingAs($this->teacher, 'web');
    $classroom = "/api/v1/app/classrooms/{$this->classroom->id}";
    $missingClassroom = "/api/v1/app/classrooms/{$this->missingId}";

    assertGenericNotFound($this->getJson("/api/v1/app/workspaces/{$this->missingId}/classrooms"), $this->missingId);
    assertGenericNotFound($this->getJson($missingClassroom), $this->missingId);
    assertGenericNotFound($this->getJson("{$missingClassroom}/participants"), $this->missingId);
    assertGenericNotFound($this->getJson("{$missingClassroom}/staff"), $this->missingId);
    assertGenericNotFound($this->getJson("{$missingClassroom}/join-link"), $this->missingId);
    assertGenericNotFound($this->patchJson("{$classroom}/staff/{$this->missingId}", ['role' => ClassroomStaffRole::Mentor->value]), $this->missingId);
    assertGenericNotFound($this->deleteJson("{$classroom}/staff/{$this->missingId}"), $this->missingId);
});

test('the same body for a missing record outside Learn', function (): void {
    $this->actingAs($this->teacher, 'web');

    assertGenericNotFound($this->getJson("/api/v1/app/projects/{$this->missingId}"), $this->missingId);
    assertGenericNotFound($this->getJson("/api/v1/app/workspaces/{$this->missingId}"), $this->missingId);
});
