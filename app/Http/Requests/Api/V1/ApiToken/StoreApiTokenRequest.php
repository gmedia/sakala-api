<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1\ApiToken;

use App\Data\ApiToken\CreateApiTokenData;
use App\Enums\ApiTokenScope;
use App\Services\ApiToken\ApiTokenPolicy;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A personal access token to create (api #130). Membership of the workspace
 * and the scopes allowed by the role there are checked by
 * CreateApiTokenAction under its locks.
 */
final class StoreApiTokenRequest extends FormRequest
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
            /** For the user to recognise the token, for example `laptop-kampus` or `github-actions`. No control characters. */
            'name' => ['required', 'string', 'max:'.ApiTokenPolicy::NAME_MAX_LENGTH, 'regex:/^[^\p{C}]+$/u'],
            /** The workspace whose projects the token may open; the user must be a member. */
            'workspace_id' => ['required', 'string', 'uuid'],
            /** At least one scope. A scope above the user's role in the workspace answers `422 API_TOKEN_SCOPE_NOT_ALLOWED`. */
            'scopes' => ['required', 'array', 'min:1', 'max:'.count(ApiTokenScope::cases())],
            'scopes.*' => ['required', 'string', 'distinct', Rule::enum(ApiTokenScope::class)],
            /** Days until the token expires: 7, 30, or 90, at most `SAKALA_API_TOKEN_MAX_DAYS`. 30 when absent (or the longest allowed below it). */
            'expires_in_days' => ['sometimes', 'nullable', 'integer', Rule::in(app(ApiTokenPolicy::class)->expiryDaysOptions())],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'name.regex' => 'Nama token tidak boleh berisi karakter kontrol.',
            'expires_in_days.in' => 'Masa berlaku token tidak tersedia.',
        ];
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('name'))) {
            $this->merge(['name' => trim($this->input('name'))]);
        }
    }

    public function toData(): CreateApiTokenData
    {
        /** @var list<string> $scopes */
        $scopes = $this->validated('scopes');
        $days = $this->validated('expires_in_days');

        return new CreateApiTokenData(
            name: $this->string('name')->toString(),
            workspaceId: $this->string('workspace_id')->toString(),
            scopes: array_map(static fn (string $scope): ApiTokenScope => ApiTokenScope::from($scope), $scopes),
            expiresInDays: is_int($days) || is_numeric($days) ? (int) $days : app(ApiTokenPolicy::class)->defaultExpiryDays(),
        );
    }
}
