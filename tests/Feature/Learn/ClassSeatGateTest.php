<?php

declare(strict_types=1);

use App\Exceptions\Classroom\ClassroomArchivedException;
use App\Models\Classroom;
use App\Models\User;
use App\Services\Learn\ClassSeatGate;
use App\Services\Runtime\ContainerSlotLock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;

// ClassSeatGate decides on the class a deployment locked through
// ContainerSlotLock (ADR-026, slices A4 and A5), so ending a class and a
// deployment are decided one after the other. The PostgreSQL side is in
// ClassroomLifecycleLockingTest.

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config(['sakala.learn.enabled' => true]);
    Queue::fake();
    Notification::fake();
    Http::fake();

    $this->teacher = User::factory()->create();
    $this->host = learnHost($this->teacher);
    $this->classroom = learnClassroom($this->teacher, $this->host);
    $this->seat = learnJoin(User::factory()->create(), learnJoinToken($this->teacher, $this->classroom));
});

test('the gate decides on the class the caller locked, without reading it again', function (): void {
    $locked = DB::transaction(fn (): ?Classroom => app(ContainerSlotLock::class)->lock($this->seat->id));

    expect($locked?->id)->toBe($this->classroom->id);

    // What the lock read is what counts: the class ended under that lock.
    $locked->ends_at = now()->subMinute();

    DB::enableQueryLog();

    expect(fn () => app(ClassSeatGate::class)->ensureOpen($this->seat, $locked))->toThrow(ClassroomArchivedException::class);

    $classroomReads = collect(DB::getQueryLog())->filter(fn (array $query): bool => str_contains($query['query'], 'from "classrooms"'));

    expect($classroomReads)->toBeEmpty();
});

test('a class that is not the seat\'s is ignored, and the seat\'s own class is read', function (): void {
    $other = learnClassroom($this->teacher, $this->host, ['name' => 'Kelas lain']);
    $other->ends_at = now()->subMinute();

    // The seat's own class is still running, so the gate lets it through.
    app(ClassSeatGate::class)->ensureOpen($this->seat, $other);

    $this->classroom->forceFill(['ends_at' => now()->subMinute()])->save();

    expect(fn () => app(ClassSeatGate::class)->ensureOpen($this->seat, $other))->toThrow(ClassroomArchivedException::class);
});
