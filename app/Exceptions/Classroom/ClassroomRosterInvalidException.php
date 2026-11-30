<?php

declare(strict_types=1);

namespace App\Exceptions\Classroom;

use App\Enums\ClassroomRosterInvalidReason;

/** The CSV roster cannot be read at all; nothing was checked or imported. */
final class ClassroomRosterInvalidException extends ClassroomRuleException
{
    public const CODE = 'CLASSROOM_ROSTER_INVALID';

    public const STATUS = 422;

    public const CONTEXT = ['reason' => 'string'];

    public const DESCRIPTION = 'The CSV file cannot be read. `reason`: `encoding` (not UTF-8), `header` (no header row with `nama` and `email` columns separated by commas or semicolons), `empty` (no rows), or `too_many_rows` (more than 200). Nothing was imported.';

    public function __construct(
        public readonly ClassroomRosterInvalidReason $reason,
    ) {
        parent::__construct(match ($reason) {
            ClassroomRosterInvalidReason::Encoding => 'File CSV harus berencoding UTF-8. Di Excel, simpan dengan "CSV UTF-8".',
            ClassroomRosterInvalidReason::Header => 'Baris pertama file harus berisi judul kolom nama dan email (nim boleh), dipisah koma atau titik koma.',
            ClassroomRosterInvalidReason::Empty => 'File CSV tidak berisi peserta.',
            ClassroomRosterInvalidReason::TooManyRows => 'File CSV paling banyak berisi 200 peserta. Pecah menjadi beberapa file.',
        });
    }

    /** @return array{reason: string} */
    public function context(): array
    {
        return ['reason' => $this->reason->value];
    }
}
