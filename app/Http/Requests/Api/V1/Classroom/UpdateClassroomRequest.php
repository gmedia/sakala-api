<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1\Classroom;

use App\Models\Classroom;
use App\Services\Learn\ClassroomRules;
use Illuminate\Contracts\Validation\ValidationRule;

final class UpdateClassroomRequest extends StoreClassroomRequest
{
    public function authorize(): bool
    {
        $classroom = $this->route('classroom');

        return $classroom instanceof Classroom && $this->user()?->can('update', $classroom) === true;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            /** Up to 120 characters. */
            'name' => ['sometimes', 'string', 'max:'.ClassroomRules::NAME_MAX_LENGTH],
            /** When the class ends, ISO 8601: in the future, at most 366 days ahead. Stored in UTC; without an offset the time is read as UTC. */
            'ends_at' => ['sometimes', 'date', 'after:now', 'before:+'.ClassroomRules::MAX_DURATION_DAYS.' days'],
            /** Days participant data is kept after the class ends, 7 to 90. */
            'archive_days' => ['sometimes', 'integer', 'between:'.ClassroomRules::MIN_ARCHIVE_DAYS.','.ClassroomRules::MAX_ARCHIVE_DAYS],
            /** Whether joining asks for a student number (NIM). Applies to joins from now on. */
            'asks_student_number' => ['sometimes', 'boolean'],
        ];
    }
}
