<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1\Classroom;

use App\Models\Classroom;
use App\Services\Learn\AssignmentRules;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

final class ReorderAssignmentsRequest extends FormRequest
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
            /** Every assignment ID of the class exactly once, in the new order. */
            'assignment_ids' => ['required', 'array', 'max:'.AssignmentRules::MAX_PER_CLASSROOM],
            'assignment_ids.*' => ['required', 'uuid'],
        ];
    }

    /** @return list<string> */
    public function assignmentIds(): array
    {
        return array_values(array_map(strval(...), (array) $this->validated('assignment_ids')));
    }
}
