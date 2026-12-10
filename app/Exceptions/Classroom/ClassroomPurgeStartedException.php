<?php

declare(strict_types=1);

namespace App\Exceptions\Classroom;

/**
 * The class's `purge_at` has passed (ADR-026, slice A5): classrooms:sweep is
 * deleting, or about to delete, its seats, so `ends_at` and `archive_days`
 * no longer move. Bringing the class back now would leave it running
 * without the seats already deleted.
 */
final class ClassroomPurgeStartedException extends ClassroomRuleException
{
    public const CODE = 'CLASSROOM_PURGE_STARTED';

    public const STATUS = 409;

    public const DESCRIPTION = 'The class is `archived` and its `purge_at` has passed: its seats and participant data are being deleted, so `ends_at` and `archive_days` can no longer change (the class cannot be brought back). The name and `asks_student_number` still change. Nothing changed.';

    public function __construct()
    {
        parent::__construct('Data peserta kelas ini sedang dihapus sesuai masa arsipnya, jadi tanggal selesai dan masa arsip tidak bisa diubah lagi.');
    }
}
