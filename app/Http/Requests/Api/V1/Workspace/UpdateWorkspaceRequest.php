<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1\Workspace;

use App\Models\Workspace;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

final class UpdateWorkspaceRequest extends FormRequest
{
    public function authorize(): bool
    {
        $workspace = $this->route('workspace');

        return $workspace instanceof Workspace && $this->user()->can('update', $workspace);
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            /** The new name; required unless `require_two_factor` is sent. */
            'name' => ['required_without:require_two_factor', 'string', 'max:100'],
            /**
             * Whether the team requires two-factor authentication of its members, from now on. Members without it keep
             * their membership and get `403 WORKSPACE_TWO_FACTOR_REQUIRED` until they turn it on.
             */
            'require_two_factor' => ['sometimes', 'boolean'],
        ];
    }

    public function name(): ?string
    {
        return $this->has('name') ? trim((string) $this->validated('name')) : null;
    }

    public function requireTwoFactor(): ?bool
    {
        return $this->has('require_two_factor') ? $this->boolean('require_two_factor') : null;
    }
}
