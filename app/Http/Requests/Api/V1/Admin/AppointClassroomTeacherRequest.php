<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1\Admin;

use App\Http\Requests\Concerns\RequiresAdminReason;
use Illuminate\Foundation\Http\FormRequest;

/** An admin makes a member of the host a teacher of the class (ADR-026, slice A6). */
final class AppointClassroomTeacherRequest extends FormRequest
{
    use RequiresAdminReason;

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            /** The account to make a teacher: an `owner` or `member` of the host team. */
            'user_id' => ['required', 'integer', 'min:1'],
            ...$this->reasonRules(),
        ];
    }

    public function userId(): int
    {
        return $this->integer('user_id');
    }
}
