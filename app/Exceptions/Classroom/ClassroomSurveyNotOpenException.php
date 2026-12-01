<?php

declare(strict_types=1);

namespace App\Exceptions\Classroom;

/** The teacher survey opens when the class ends (ADR-026, design section 13). */
final class ClassroomSurveyNotOpenException extends ClassroomRuleException
{
    public const CODE = 'CLASSROOM_SURVEY_NOT_OPEN';

    public const STATUS = 409;

    public const CONTEXT = ['opens_at' => 'string'];

    public const DESCRIPTION = 'The class has not ended: it is still `active` and its `ends_at` has not passed. `opens_at` (ISO 8601) is the class\'s `ends_at`. Nothing is stored.';

    public function __construct(public readonly string $opensAt)
    {
        parent::__construct('Survei dibuka setelah kelas selesai.');
    }

    /** @return array{opens_at: string} */
    public function context(): array
    {
        return ['opens_at' => $this->opensAt];
    }
}
