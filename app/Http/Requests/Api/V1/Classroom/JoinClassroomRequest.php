<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1\Classroom;

use App\Services\Learn\ClassroomRules;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

final class JoinClassroomRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            /**
             * Student number (NIM): letters, digits, dots, and hyphens, up to 32 characters. Required when the class
             * has `asks_student_number`; ignored otherwise.
             */
            'student_number' => ['sometimes', 'nullable', 'string', 'max:'.ClassroomRules::STUDENT_NUMBER_MAX_LENGTH, 'regex:'.ClassroomRules::STUDENT_NUMBER_PATTERN],
        ];
    }

    public function studentNumber(): ?string
    {
        $value = $this->validated('student_number');

        return is_string($value) ? $value : null;
    }
}
