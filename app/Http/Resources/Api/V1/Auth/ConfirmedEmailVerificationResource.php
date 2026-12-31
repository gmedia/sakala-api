<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1\Auth;

use App\Enums\CampusSignupResult;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @property CampusSignupResult|null $resource */
final class ConfirmedEmailVerificationResource extends JsonResource
{
    public function __construct(?CampusSignupResult $campus)
    {
        parent::__construct($campus);
    }

    /** @return array{email_verified: true, campus_verification: string|null} */
    public function toArray(Request $request): array
    {
        return [
            /** Always true: the account can sign in now. */
            'email_verified' => true,
            /**
             * What became of the campus verification that a link with `campus=1` announces: `verified`, or `refused`
             * when the address could not be verified as campus email, which the Kampus tab explains. Null for a link
             * without `campus`.
             *
             * @var 'verified'|'refused'|null
             */
            'campus_verification' => $this->resource?->value,
        ];
    }
}
