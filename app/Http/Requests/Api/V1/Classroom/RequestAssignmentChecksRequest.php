<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1\Classroom;

use App\Models\Assignment;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

final class RequestAssignmentChecksRequest extends FormRequest
{
    public function authorize(): bool
    {
        $assignment = $this->route('assignment');

        return $assignment instanceof Assignment && $this->user()?->can('viewProgress', $assignment) === true;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            /** One participant (`enrollment_id` from the progress list); left out or null for every participant. */
            'enrollment_id' => ['sometimes', 'nullable', 'uuid'],
        ];
    }

    public function enrollmentId(): ?string
    {
        $id = $this->validated('enrollment_id');

        return $id === null ? null : (string) $id;
    }
}
