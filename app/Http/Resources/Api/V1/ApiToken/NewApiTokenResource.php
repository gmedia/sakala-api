<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1\ApiToken;

use App\Data\ApiToken\NewApiTokenData;
use App\Enums\WorkspaceRole;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A token that was just created or regenerated, with its plaintext: the only
 * response that ever carries it. Show it once; it cannot be read again.
 *
 * @property NewApiTokenData $resource
 */
final class NewApiTokenResource extends JsonResource
{
    private ?WorkspaceRole $role = null;

    public function withRole(?WorkspaceRole $role): static
    {
        $this->role = $role;

        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            /**
             * The token to send as `Authorization: Bearer <token>`: `skl_pat_` + 40 letters and digits + 8 lowercase
             * hexadecimal characters (pattern `skl_pat_[A-Za-z0-9]{40}[0-9a-f]{8}`). Shown only in this response.
             */
            'plain_text_token' => $this->resource->plainTextToken,
            'token' => (new ApiTokenResource($this->resource->token))->withRole($this->role),
        ];
    }
}
