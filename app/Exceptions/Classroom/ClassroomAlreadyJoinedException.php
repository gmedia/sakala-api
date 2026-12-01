<?php

declare(strict_types=1);

namespace App\Exceptions\Classroom;

/** The account is already an active participant of the class. */
final class ClassroomAlreadyJoinedException extends ClassroomRuleException
{
    public const CODE = 'CLASSROOM_ALREADY_JOINED';

    public const STATUS = 409;

    public const CONTEXT = ['classroom_id' => 'string', 'seat_workspace_id' => 'nullable-string'];

    public const DESCRIPTION = 'The account already takes part in this class. `classroom_id` is the class, and `seat_workspace_id` its class seat, to open instead.';

    public function __construct(
        public readonly string $classroomId,
        public readonly ?string $seatWorkspaceId,
    ) {
        parent::__construct('Kamu sudah bergabung di kelas ini.');
    }

    /** @return array{classroom_id: string, seat_workspace_id: string|null} */
    public function context(): array
    {
        return ['classroom_id' => $this->classroomId, 'seat_workspace_id' => $this->seatWorkspaceId];
    }
}
