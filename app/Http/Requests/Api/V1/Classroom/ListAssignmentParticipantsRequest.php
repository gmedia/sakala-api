<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1\Classroom;

use App\Enums\AssignmentParticipantStatus;
use App\Http\Requests\Concerns\PaginatesAdminList;
use App\Models\Assignment;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class ListAssignmentParticipantsRequest extends FormRequest
{
    use PaginatesAdminList;

    public function authorize(): bool
    {
        $assignment = $this->route('assignment');

        return $assignment instanceof Assignment && $this->user()?->can('viewProgress', $assignment) === true;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            ...$this->paginationRules(),
            /** Only participants in this status. */
            'status' => ['sometimes', 'string', Rule::enum(AssignmentParticipantStatus::class)],
        ];
    }

    public function status(): ?AssignmentParticipantStatus
    {
        return $this->has('status') ? AssignmentParticipantStatus::from($this->string('status')->toString()) : null;
    }

    public function pageNumber(): int
    {
        return $this->page();
    }

    public function pageSize(): int
    {
        return $this->perPage();
    }
}
