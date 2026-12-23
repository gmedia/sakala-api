<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1\ApiToken;

use App\Data\ApiToken\ApiTokenListData;
use App\Models\PersonalAccessToken;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property ApiTokenListData $resource
 */
final class ApiTokenCollectionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $list = $this->resource;

        return [
            /** @var list<ApiTokenResource> */
            'data' => $list->tokens->map(static fn (PersonalAccessToken $token): ApiTokenResource => (new ApiTokenResource($token))
                ->withRole($token->workspace_id === null ? null : ($list->roles[$token->workspace_id] ?? null))
                ->awaitingTwoFactor(in_array($token->workspace_id, $list->workspacesAwaitingTwoFactor, true)))
                ->values()
                ->all(),
            'meta' => [
                /** Unexpired tokens the account may hold (`SAKALA_API_TOKENS_MAX_PER_USER`). */
                'limit' => $list->limit,
                /** Unexpired tokens it holds; creating one more answers `422 API_TOKEN_LIMIT_EXCEEDED` once this reaches `limit`. */
                'unexpired_count' => $list->unexpiredCount,
            ],
        ];
    }
}
