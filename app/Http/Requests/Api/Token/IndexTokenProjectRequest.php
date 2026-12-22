<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Token;

use App\Data\Project\GetProjectCollectionData;
use App\Models\PersonalAccessToken;
use App\Models\Project;
use App\Models\User;
use App\Rules\PageNumber;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Projects of the token's workspace (GET /api/token/v1/projects). The
 * workspace always comes from the token; there is no parameter to ask for
 * another one.
 */
final class IndexTokenProjectRequest extends FormRequest
{
    /** Largest `per_page`; the Console's list allows 6. */
    public const MAX_PER_PAGE = 50;

    /** `per_page` when absent. */
    public const DEFAULT_PER_PAGE = 20;

    public function authorize(): bool
    {
        return $this->user()?->can('viewAny', Project::class) === true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            // Defaults to 1.
            'page' => ['sometimes', 'integer', 'min:1', new PageNumber],
            // Defaults to 20.
            'per_page' => ['sometimes', 'integer', 'between:1,'.self::MAX_PER_PAGE],
            // Only the project with this slug, if it is in the token's workspace: a list of one, or empty.
            'slug' => ['sometimes', 'string', 'encoding:UTF-8', 'max:80'],
        ];
    }

    public function toData(): GetProjectCollectionData
    {
        /** @var User $user */
        $user = $this->user();
        /** @var PersonalAccessToken $token */
        $token = $user->currentAccessToken();

        return new GetProjectCollectionData(
            page: $this->integer('page', 1),
            perPage: $this->integer('per_page', self::DEFAULT_PER_PAGE),
            search: '',
            filter: '',
            workspaceId: (string) $token->workspace_id,
            slug: $this->filled('slug') ? $this->string('slug')->toString() : null,
        );
    }
}
