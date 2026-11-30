<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1\Classroom;

use App\Enums\ClassroomParticipantState;
use App\Http\Requests\Concerns\PaginatesAdminList;
use App\Models\Classroom;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class ListClassroomParticipantsRequest extends FormRequest
{
    use PaginatesAdminList;

    public function authorize(): bool
    {
        $classroom = $this->route('classroom');

        return $classroom instanceof Classroom && $this->user()?->can('view', $classroom) === true;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            ...$this->paginationRules(),
            /** Only rows in this state: `invited`, `expired`, `active`, or `ended`. */
            'status' => ['sometimes', 'string', Rule::enum(ClassroomParticipantState::class)],
        ];
    }

    public function state(): ?ClassroomParticipantState
    {
        return $this->has('status') ? ClassroomParticipantState::from($this->string('status')->toString()) : null;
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
