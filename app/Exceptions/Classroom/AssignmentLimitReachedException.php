<?php

declare(strict_types=1);

namespace App\Exceptions\Classroom;

/** A class holds at most AssignmentRules::MAX_PER_CLASSROOM assignments. */
final class AssignmentLimitReachedException extends ClassroomRuleException
{
    public const CODE = 'ASSIGNMENT_LIMIT_REACHED';

    public const STATUS = 422;

    public const CONTEXT = ['limit' => 'integer'];

    public const DESCRIPTION = 'The class already holds `limit` assignments. Counted under the class row lock.';

    public function __construct(public readonly int $limit)
    {
        parent::__construct("Satu kelas paling banyak punya {$limit} penugasan. Hapus penugasan yang tidak dipakai dulu.");
    }

    /** @return array{limit: int} */
    public function context(): array
    {
        return ['limit' => $this->limit];
    }
}
