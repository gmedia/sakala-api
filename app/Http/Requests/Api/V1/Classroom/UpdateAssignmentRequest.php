<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1\Classroom;

use App\Exceptions\Classroom\ClassroomArchivedException;
use App\Models\Assignment;
use App\Models\Classroom;
use App\Services\Learn\AssignmentRules;
use Illuminate\Contracts\Validation\ValidationRule;

final class UpdateAssignmentRequest extends StoreAssignmentRequest
{
    /** @throws ClassroomArchivedException */
    public function authorize(): bool
    {
        $assignment = $this->assignment();
        $classroom = $assignment?->classroom;

        return $assignment !== null
            && $this->user()?->can('update', $assignment) === true
            && $classroom !== null
            && $this->refuseEndedClass($classroom);
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            /** Up to 120 characters, without control characters. */
            'title' => ['sometimes', 'string', 'max:'.AssignmentRules::TITLE_MAX_LENGTH, 'not_regex:'.self::TITLE_FORBIDDEN],
            ...$this->sharedRules(),
            /** When work is due, ISO 8601: in the future, and not after the class's `ends_at`. Stored in UTC; without an offset the time is read as UTC. Submissions already made keep their `late`. */
            'due_at' => ['sometimes', 'date', 'after:now', 'before_or_equal:'.$this->classEnd()],
        ];
    }

    protected function classroom(): ?Classroom
    {
        return $this->assignment()?->classroom;
    }

    private function assignment(): ?Assignment
    {
        $assignment = $this->route('assignment');

        return $assignment instanceof Assignment ? $assignment : null;
    }
}
