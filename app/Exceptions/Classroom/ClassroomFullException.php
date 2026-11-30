<?php

declare(strict_types=1);

namespace App\Exceptions\Classroom;

/** Every participant place of the class is taken. */
final class ClassroomFullException extends ClassroomRuleException
{
    public const CODE = 'CLASSROOM_FULL';

    public const STATUS = 422;

    public const CONTEXT = ['limit' => 'integer'];

    public const DESCRIPTION = 'The class has `limit` places taken, all its host allows: active participants and invitations that have not expired. Counted under the class row lock, so two joins or imports cannot both take the last place. Nothing was created.';

    public function __construct(
        public readonly int $limit,
    ) {
        parent::__construct('Kelas ini sudah penuh. Hubungi pengajarmu.');
    }

    /** @return array{limit: int} */
    public function context(): array
    {
        return ['limit' => $this->limit];
    }
}
