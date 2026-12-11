<?php

declare(strict_types=1);

use App\Models\Assignment;
use App\Models\Classroom;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

// Times sent with an offset are stored as the instant they name, in UTC.
// Without an offset a time is read as UTC (docs/API_CONVENTIONS.md). Found in
// the staging test round of 11 December 2026: `10:00+07:00` was stored as
// `10:00Z`, seven hours late.

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config(['sakala.learn.enabled' => true]);
    Notification::fake();
    $this->travelTo(CarbonImmutable::parse('2026-12-11 08:00:00', 'UTC'));

    $this->teacher = User::factory()->create();
    $this->host = learnHost($this->teacher);
    $this->classroom = learnClassroom($this->teacher, $this->host, ['ends_at' => CarbonImmutable::parse('2027-01-31 00:00:00', 'UTC')]);
});

/** The stored column, as the database holds it, in UTC. */
function storedUtc(string $table, string $id, string $column): string
{
    return CarbonImmutable::parse((string) DB::table($table)->where('id', $id)->value($column), 'UTC')->toIso8601ZuluString();
}

dataset('learn offsets', [
    'WIB offset' => ['2026-12-20T10:00:00+07:00', '2026-12-20T03:00:00Z'],
    'Zulu' => ['2026-12-20T03:00:00Z', '2026-12-20T03:00:00Z'],
    'no offset, read as UTC' => ['2026-12-20T10:00:00', '2026-12-20T10:00:00Z'],
    'negative offset' => ['2026-12-19T22:00:00-05:00', '2026-12-20T03:00:00Z'],
]);

test('a new class stores ends_at as the instant sent', function (string $sent, string $stored): void {
    $response = $this->actingAs($this->teacher, 'web')
        ->postJson("/api/v1/app/workspaces/{$this->host->id}/classrooms", ['name' => 'Kelas Zona', 'ends_at' => $sent])
        ->assertCreated();

    expect(storedUtc('classrooms', $response->json('data.id'), 'ends_at'))->toBe($stored)
        ->and(CarbonImmutable::parse($response->json('data.ends_at'))->utc()->toIso8601ZuluString())->toBe($stored)
        ->and($response->json('data.ends_at'))->toEndWith('+00:00');
})->with('learn offsets');

test('changing a class stores ends_at as the instant sent', function (string $sent, string $stored): void {
    $this->actingAs($this->teacher, 'web')
        ->patchJson("/api/v1/app/classrooms/{$this->classroom->id}", ['ends_at' => $sent])
        ->assertOk()
        ->assertJsonPath('data.ends_at', CarbonImmutable::parse($stored)->toAtomString());

    expect(storedUtc('classrooms', $this->classroom->id, 'ends_at'))->toBe($stored);
})->with('learn offsets');

test('an admin opening a class again stores ends_at as the instant sent', function (string $sent, string $stored): void {
    $admin = adminApiAdmin();
    $this->actingAs($admin, 'web')->postJson("/api/v1/admin/classrooms/{$this->classroom->id}/end", ['reason' => 'tutup'])->assertOk();

    $this->postJson("/api/v1/admin/classrooms/{$this->classroom->id}/reopen", ['ends_at' => $sent, 'reason' => 'Salah kelas'])
        ->assertOk()
        ->assertJsonPath('data.ends_at', CarbonImmutable::parse($stored)->toAtomString());

    expect(storedUtc('classrooms', $this->classroom->id, 'ends_at'))->toBe($stored);
})->with('learn offsets');

test('a new or changed assignment stores due_at as the instant sent', function (string $sent, string $stored): void {
    $url = "/api/v1/app/classrooms/{$this->classroom->id}/assignments";
    $created = $this->actingAs($this->teacher, 'web')
        ->postJson($url, ['title' => 'Tugas zona', 'due_at' => $sent])
        ->assertCreated();
    $id = $created->json('data.id');

    expect(storedUtc('assignments', $id, 'due_at'))->toBe($stored)
        ->and($created->json('data.due_at'))->toBe(CarbonImmutable::parse($stored)->toAtomString());

    // Move it a day later, sent the same way.
    $later = preg_replace_callback('/^(\d{4}-\d{2}-)(\d{2})/', fn (array $date): string => $date[1].sprintf('%02d', (int) $date[2] + 1), $sent);
    $this->patchJson("/api/v1/app/assignments/{$id}", ['due_at' => $later])->assertOk();

    expect(storedUtc('assignments', $id, 'due_at'))->toBe(CarbonImmutable::parse($stored)->addDay()->toIso8601ZuluString());
})->with('learn offsets');

test('a due date is compared with the class end as instants', function (): void {
    // The class ends 2027-01-31 00:00Z, which is 07:00 WIB: 06:59 WIB is before it, 07:01 WIB after.
    $url = "/api/v1/app/classrooms/{$this->classroom->id}/assignments";

    $this->actingAs($this->teacher, 'web')
        ->postJson($url, ['title' => 'Sebelum akhir', 'due_at' => '2027-01-31T06:59:00+07:00'])
        ->assertCreated();
    $this->postJson($url, ['title' => 'Sesudah akhir', 'due_at' => '2027-01-31T07:01:00+07:00'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['due_at']);
});

test('the models store any date with an offset in UTC, whatever path writes it', function (): void {
    $this->classroom->update(['ends_at' => CarbonImmutable::parse('2027-01-10 10:00:00', 'Asia/Jakarta')]);
    $assignment = Assignment::query()->create([
        'classroom_id' => $this->classroom->id,
        'title' => 'Langsung',
        'due_at' => '2027-01-05T10:00:00+07:00',
        'check_path' => '/',
        'position' => 1,
    ]);

    expect(storedUtc('classrooms', $this->classroom->id, 'ends_at'))->toBe('2027-01-10T03:00:00Z')
        ->and(storedUtc('assignments', $assignment->id, 'due_at'))->toBe('2027-01-05T03:00:00Z')
        ->and(Classroom::query()->findOrFail($this->classroom->id)->ends_at->toIso8601ZuluString())->toBe('2027-01-10T03:00:00Z');
});
