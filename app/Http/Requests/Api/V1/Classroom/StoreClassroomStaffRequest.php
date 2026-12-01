<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1\Classroom;

use App\Enums\ClassroomStaffRole;
use App\Models\Classroom;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class StoreClassroomStaffRequest extends FormRequest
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
            /**
             * The account to add, from `user.id` of `GET app/workspaces/{host}/members`. A teacher must be an owner or
             * member of the class's team, a mentor any member (`422 CLASSROOM_STAFF_NOT_ELIGIBLE` otherwise).
             */
            'user_id' => ['required', 'integer', 'min:1'],
            /** `teacher` manages the class; `mentor` reads it. */
            'role' => ['required', 'string', Rule::enum(ClassroomStaffRole::class)],
        ];
    }

    public function userId(): int
    {
        return $this->integer('user_id');
    }

    public function role(): ClassroomStaffRole
    {
        return ClassroomStaffRole::from($this->string('role')->toString());
    }
}
