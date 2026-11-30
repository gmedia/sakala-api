<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1\Auth;

use Illuminate\Foundation\Http\FormRequest;

final class RequestInstitutionVerificationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            /**
             * The campus address to verify, for example `nama@mhs.kampus.ac.id`. It may equal the account email; a
             * code is sent either way.
             */
            'email' => ['required', 'string', 'email', 'max:254'],
        ];
    }

    public function email(): string
    {
        return trim($this->string('email')->toString());
    }
}
