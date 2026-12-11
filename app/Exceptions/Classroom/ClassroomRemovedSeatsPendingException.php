<?php

declare(strict_types=1);

namespace App\Exceptions\Classroom;

/**
 * Deleting a class whose removed participants still keep projects or
 * resources in their seats. They were told when their seat goes
 * (`seat_deletes_at`) and may move projects out until then, so the class
 * waits for them; empty removed seats are deleted with the class.
 */
final class ClassroomRemovedSeatsPendingException extends ClassroomRuleException
{
    public const CODE = 'CLASSROOM_REMOVED_SEATS_PENDING';

    public const STATUS = 409;

    public const CONTEXT = ['seats' => 'integer', 'deletes_at' => 'nullable-string'];

    public const DESCRIPTION = 'The class has no active participant, but `seats` removed participants still keep projects, databases, buckets, or Valkey stores in their class seats. Those seats go at their `seat_deletes_at`, or sooner once emptied; `deletes_at` (ISO 8601) is the latest of them; the sweep deletes a seat within an hour after it (later while SAKALA_CLASSROOM_PURGE_PAUSED is on, which also keeps empty removed seats), and then the class can be deleted. The class is not deleted.';

    public function __construct(
        public readonly int $seats,
        public readonly ?string $deletesAt,
    ) {
        parent::__construct("Kelas ini masih punya {$seats} ruang peserta yang dikeluarkan dan masih berisi proyek atau resource. Kelas bisa dihapus setelah ruang itu dihapus sesuai jadwalnya.");
    }

    /** @return array{seats: int, deletes_at: string|null} */
    public function context(): array
    {
        return ['seats' => $this->seats, 'deletes_at' => $this->deletesAt];
    }
}
