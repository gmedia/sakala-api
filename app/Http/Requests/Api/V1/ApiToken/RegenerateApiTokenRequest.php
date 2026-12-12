<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1\ApiToken;

use App\Services\ApiToken\ApiTokenPolicy;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Regenerating a personal access token (api #130); the body may be empty. */
final class RegenerateApiTokenRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            /** Days until the new token expires: 7, 30, or 90, at most `SAKALA_API_TOKEN_MAX_DAYS`. Absent keeps the token's lifetime. */
            'expires_in_days' => ['sometimes', 'nullable', 'integer', Rule::in(app(ApiTokenPolicy::class)->expiryDaysOptions())],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'expires_in_days.in' => 'Masa berlaku token tidak tersedia.',
        ];
    }

    public function expiresInDays(): ?int
    {
        $days = $this->validated('expires_in_days');

        return is_numeric($days) ? (int) $days : null;
    }
}
