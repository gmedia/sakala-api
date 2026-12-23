<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1\Auth;

use App\Data\Auth\TwoFactorStatusData;
use App\Enums\TwoFactorRequirement;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin TwoFactorStatusData */
final class TwoFactorStatusResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            /** @var bool Whether an account may enrol here (SAKALA_TWO_FACTOR_ENABLED). */
            'available' => $this->available,
            /** @var bool Whether this account must have it, so it cannot be turned off; never true while `available` is false. */
            'required' => $this->requirements !== [],
            /**
             * Why, empty when `required` is false. `admin_role`: admin routes answer `403 TWO_FACTOR_REQUIRED_FOR_ADMIN`
             * until `enabled` is true. `team_owner`: a team the account owns requires it, and answers
             * `403 WORKSPACE_TWO_FACTOR_REQUIRED` until then.
             *
             * @var list<TwoFactorRequirement>
             */
            'required_by' => $this->requirements,
            /** @var bool Whether this account signs in with a second factor, also while `available` is false. */
            'enabled' => $this->confirmedAt !== null,
            'confirmed_at' => $this->confirmedAt?->toAtomString(),
            'recovery_codes_generated_at' => $this->recoveryCodesGeneratedAt?->toAtomString(),
            /** @var int Unused codes; 0 while two-factor authentication is off. */
            'recovery_codes_remaining' => $this->recoveryCodesRemaining,
        ];
    }
}
