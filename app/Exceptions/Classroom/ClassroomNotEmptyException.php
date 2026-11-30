<?php

declare(strict_types=1);

namespace App\Exceptions\Classroom;

/** A class is deleted only while nobody takes part in it. */
final class ClassroomNotEmptyException extends ClassroomRuleException
{
    public const CODE = 'CLASSROOM_NOT_EMPTY';

    public const STATUS = 409;

    public const CONTEXT = ['participants' => 'integer'];

    public const DESCRIPTION = 'The class still has `participants` active participants, each with a class seat. Counted under the class row lock. Ending a class with participants arrives with the end-of-class cycle.';

    public function __construct(
        public readonly int $participants,
    ) {
        parent::__construct("Kelas ini masih punya {$participants} peserta aktif, jadi belum bisa dihapus.");
    }

    /** @return array{participants: int} */
    public function context(): array
    {
        return ['participants' => $this->participants];
    }
}
