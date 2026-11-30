<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1\Admin;

use App\Models\InstitutionDomain;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An admin's name or block for a host suffix (ADR-025).
 *
 * @mixin InstitutionDomain
 *
 * @property InstitutionDomain $resource
 */
final class InstitutionDomainResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $domain = $this->resource;

        return [
            'id' => $domain->id,
            /** Host or host suffix, lowercase ASCII. A block covers it and every host under it. */
            'domain' => $domain->domain,
            /** Display name of the institution, shown to its users; null shows the domain. */
            'name' => $domain->name,
            'blocked' => $domain->blocked_at !== null,
            'blocked_at' => $domain->blocked_at?->toAtomString(),
            'blocked_reason' => $domain->blocked_reason,
            'created_at' => $domain->created_at?->toAtomString(),
            'updated_at' => $domain->updated_at?->toAtomString(),
        ];
    }
}
