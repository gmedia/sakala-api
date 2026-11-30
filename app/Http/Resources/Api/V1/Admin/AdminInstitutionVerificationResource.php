<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1\Admin;

use App\Models\InstitutionVerification;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A campus verification claim, for admins (ADR-025).
 *
 * @mixin InstitutionVerification
 *
 * @property InstitutionVerification $resource
 */
final class AdminInstitutionVerificationResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $claim = $this->resource;
        $user = $claim->relationLoaded('user') ? $claim->user : null;

        return [
            'id' => $claim->id,
            /**
             * The account; null only if it was loaded without one.
             *
             * @var array{id: int, name: string, username: string}|null
             */
            'user' => $user === null ? null : [
                'id' => $user->id,
                'name' => $user->name,
                'username' => $user->username,
            ],
            /**
             * `pending`, `verified`, `grace`, `expired`, `released` (replaced by a newer claim of the account), or
             * `revoked`.
             */
            'status' => $claim->status->value,
            /** The campus address; null once the claim ended (cleared for privacy). */
            'email' => $claim->email,
            /** Registrable domain of the address under the allowed suffix. */
            'institution_domain' => $claim->institution_domain,
            /** Wrong codes typed for the current code (5 at most). */
            'code_attempts' => $claim->code_attempts,
            'code_sent_at' => $claim->code_sent_at?->toAtomString(),
            'verified_at' => $claim->verified_at?->toAtomString(),
            'verified_until' => $claim->verified_until?->toAtomString(),
            'grace_ends_at' => $claim->grace_ends_at?->toAtomString(),
            'ended_at' => $claim->ended_at?->toAtomString(),
            'revoked_reason' => $claim->revoked_reason,
            /**
             * True for a revoked claim whose account cannot claim the same address again until an admin allows it
             * (`POST .../allow-reclaim`).
             */
            'blocks_reclaim' => $claim->blocksReclaim(),
            /** When an admin let the account claim the revoked address again. */
            'reclaim_allowed_at' => $claim->reclaim_allowed_at?->toAtomString(),
            'created_at' => $claim->created_at?->toAtomString(),
        ];
    }
}
