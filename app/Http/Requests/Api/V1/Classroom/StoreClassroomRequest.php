<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1\Classroom;

use App\Data\Classroom\ClassroomSettingsData;
use App\Models\Classroom;
use App\Models\Workspace;
use App\Services\Learn\ClassroomRules;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class StoreClassroomRequest extends FormRequest
{
    public function authorize(): bool
    {
        $workspace = $this->route('workspace');

        return $workspace instanceof Workspace && $this->user()?->can('create', [Classroom::class, $workspace]) === true;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            /** Up to 120 characters. */
            'name' => ['required', 'string', 'max:'.ClassroomRules::NAME_MAX_LENGTH],
            /** When the class ends, ISO 8601: in the future, at most 366 days ahead. Stored in UTC; without an offset the time is read as UTC. */
            'ends_at' => ['required', 'date', 'after:now', 'before:+'.ClassroomRules::MAX_DURATION_DAYS.' days'],
            /** Days participant data is kept after the class ends, 7 to 90. Default 30. */
            'archive_days' => ['sometimes', 'integer', 'between:'.ClassroomRules::MIN_ARCHIVE_DAYS.','.ClassroomRules::MAX_ARCHIVE_DAYS],
            /** Whether joining asks for a student number (NIM). Default false. */
            'asks_student_number' => ['sometimes', 'boolean'],
        ];
    }

    public function toData(): ClassroomSettingsData
    {
        $endsAt = $this->validated('ends_at');
        $archiveDays = $this->validated('archive_days');
        $asks = $this->validated('asks_student_number');

        return new ClassroomSettingsData(
            name: $this->has('name') ? trim((string) $this->validated('name')) : null,
            endsAt: $endsAt === null ? null : CarbonImmutable::parse((string) $endsAt)->utc(),
            archiveDays: $archiveDays === null ? null : (int) $archiveDays,
            asksStudentNumber: $asks === null ? null : filter_var($asks, FILTER_VALIDATE_BOOLEAN),
        );
    }
}
