<?php

declare(strict_types=1);

namespace App\Exceptions\Classroom;

/** The host holds as many classes as its limit profile allows. */
final class ClassroomLimitReachedException extends ClassroomRuleException
{
    public const CODE = 'CLASSROOM_LIMIT_REACHED';

    public const STATUS = 422;

    public const CONTEXT = ['limit' => 'integer', 'current' => 'integer'];

    public const DESCRIPTION = 'The workspace holds `limit` classes, active and archived, which is all its limit profile allows (`learn.max_classrooms` in `GET app/pilot-limits`). A personal workspace and a class seat never host classes (`limit` 0). Counted under the workspace row lock.';

    public function __construct(
        public readonly int $limit,
        public readonly int $current,
    ) {
        parent::__construct($limit === 0
            ? 'Workspace ini belum bisa membuat kelas. Minta admin Sakala membukanya untuk tim kamu.'
            : "Workspace ini sudah punya {$current} dari {$limit} kelas yang diizinkan.");
    }

    /** @return array{limit: int, current: int} */
    public function context(): array
    {
        return ['limit' => $this->limit, 'current' => $this->current];
    }
}
