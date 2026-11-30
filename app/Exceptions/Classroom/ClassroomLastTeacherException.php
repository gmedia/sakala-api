<?php

declare(strict_types=1);

namespace App\Exceptions\Classroom;

/**
 * A class always keeps a teacher (ADR-026, design section 4, the
 * LastWorkspaceOwnerException pattern). Thrown when the last teacher of a
 * class that is not purged would stop being one: removed from the staff,
 * moved to mentor, leaving or removed from the host, demoted to `viewer`
 * there, or deleting the account. Nothing changed.
 */
final class ClassroomLastTeacherException extends ClassroomRuleException
{
    public const CODE = 'CLASSROOM_LAST_TEACHER';

    public const STATUS = 409;

    public const CONTEXT = ['classroom_ids' => 'string-list'];

    public const DESCRIPTION = 'The change would leave each class in `classroom_ids` (array of UUID strings) without a teacher. Add another teacher to it first, or delete the class if nobody takes part in it. Nothing changed.';

    /** @param list<string> $classroomIds */
    public function __construct(
        public readonly array $classroomIds,
        bool $accountDeletion = false,
    ) {
        parent::__construct($accountDeletion
            ? 'Kamu satu-satunya pengajar di kelas yang masih berjalan. Tambahkan pengajar lain, atau hapus kelasnya, sebelum menghapus akun.'
            : 'Kelas harus punya setidaknya satu pengajar. Tambahkan pengajar lain dulu.');
    }

    /** @return array{classroom_ids: list<string>} */
    public function context(): array
    {
        return ['classroom_ids' => $this->classroomIds];
    }
}
