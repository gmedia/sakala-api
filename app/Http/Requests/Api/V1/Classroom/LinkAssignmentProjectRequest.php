<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1\Classroom;

use App\Models\Assignment;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

final class LinkAssignmentProjectRequest extends FormRequest
{
    public function authorize(): bool
    {
        $assignment = $this->route('assignment');

        return $assignment instanceof Assignment && $this->user()?->can('submit', $assignment) === true;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            /** A project in the caller's own class seat for this class. */
            'project_id' => ['required', 'uuid'],
        ];
    }

    public function projectId(): string
    {
        return (string) $this->validated('project_id');
    }
}
