<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1\Classroom;

use App\Enums\ClassroomStaffRole;
use App\Models\Classroom;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class UpdateClassroomStaffRequest extends FormRequest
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
            /** The new role. A new teacher must be an owner or member of the team; the last teacher stays one. */
            'role' => ['required', 'string', Rule::enum(ClassroomStaffRole::class)],
        ];
    }

    public function role(): ClassroomStaffRole
    {
        return ClassroomStaffRole::from($this->string('role')->toString());
    }
}
