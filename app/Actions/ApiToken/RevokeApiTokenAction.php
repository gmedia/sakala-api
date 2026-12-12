<?php

declare(strict_types=1);

namespace App\Actions\ApiToken;

use App\Models\PersonalAccessToken;
use App\Models\User;
use App\Support\ApiToken\ApiTokenAudit;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * Revokes one of the user's tokens: a hard delete, like Sanctum's, so it is
 * refused from the next request on. Another account's token answers 404,
 * like one that does not exist.
 */
final class RevokeApiTokenAction
{
    /**
     * @param  string  $reason  ApiTokenAudit::REASON_USER, or REASON_SELF for a token revoking itself
     *
     * @throws ModelNotFoundException<PersonalAccessToken>
     */
    public function handle(User $user, int $tokenId, string $reason = ApiTokenAudit::REASON_USER): void
    {
        DB::transaction(function () use ($user, $tokenId, $reason): void {
            /** @var PersonalAccessToken $token */
            $token = PersonalAccessToken::query()->ownedBy($user)->whereKey($tokenId)->lockForUpdate()->firstOrFail();

            $token->delete();

            ApiTokenAudit::record($user, ApiTokenAudit::REVOKED, $token, $reason);
        });
    }
}
