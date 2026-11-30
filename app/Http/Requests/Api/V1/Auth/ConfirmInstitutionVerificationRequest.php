<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1\Auth;

use App\Services\Institution\CampusVerificationPolicy;
use Illuminate\Foundation\Http\FormRequest;

final class ConfirmInstitutionVerificationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            /** The 6-digit code from the email, digits only. */
            'code' => ['required', 'string', 'regex:/^\d{'.CampusVerificationPolicy::CODE_DIGITS.'}$/'],
        ];
    }

    protected function prepareForValidation(): void
    {
        if (is_string($code = $this->input('code'))) {
            $this->merge(['code' => (string) preg_replace('/\s+/', '', $code)]);
        }
    }

    public function code(): string
    {
        return $this->string('code')->toString();
    }
}
