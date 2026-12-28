<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1\Auth;

use App\Data\Institution\CampusVerificationStatusData;
use App\Models\InstitutionVerification;
use App\Services\Institution\CampusProfileGrant;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The signed-in account's campus email verification (ADR-025).
 *
 * @property CampusVerificationStatusData $resource
 */
final class InstitutionVerificationStatusResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $data = $this->resource;
        $current = $data->current;
        $pending = $data->pending;
        $workspace = $data->personalWorkspace;

        return [
            /**
             * `none` before any verification; else the status of the claim in force or last in force: `verified`
             * (profile applies until `verified_until`), `grace` (still applies until `grace_ends_at`), `expired`
             * (ended after grace; profile released), or `revoked` (ended by an admin). A pending code is in `pending`.
             *
             * @var 'none'|'verified'|'grace'|'expired'|'revoked'
             */
            'status' => $current === null ? 'none' : $current->status->value,
            /** The verified address; null for `none`, `expired`, and `revoked` (cleared when a claim ends). */
            'email' => $current?->email,
            /**
             * The institution of the claim: its registrable domain and, when an admin named it, its name.
             *
             * @var array{domain: string, name: string|null}|null
             */
            'institution' => $this->institution($current),
            'verified_at' => $current?->verified_at?->toAtomString(),
            /** End of the 12 months; the profile still applies 30 days after it (grace). */
            'verified_until' => $current?->verified_until?->toAtomString(),
            /** Set in `grace` (and kept after it ends): when the profile is released. */
            'grace_ends_at' => $current?->grace_ends_at?->toAtomString(),
            /** When the claim ended: `expired` or `revoked`. */
            'ended_at' => $current?->ended_at?->toAtomString(),
            /** The admin's reason; only for `revoked`. */
            'revoked_reason' => $current?->revoked_reason,
            /**
             * The code waiting to be typed, or null. A new request replaces it. Renewing or changing the address of
             * an active claim keeps the active one in force until the new code is confirmed.
             *
             * @var array{email: string, institution: array{domain: string, name: string|null}, code_sent_at: string|null, code_expires_at: string|null}|null
             */
            'pending' => $pending === null ? null : [
                'email' => (string) $pending->email,
                'institution' => $this->institution($pending),
                'code_sent_at' => $pending->code_sent_at?->toAtomString(),
                'code_expires_at' => $pending->code_expires_at?->toAtomString(),
            ],
            /**
             * Whether the "Kampus terverifikasi" profile applies to the personal workspace now. False while an
             * admin's profile is attached: the admin's profile wins.
             */
            'profile_applied' => CampusProfileGrant::applies($workspace),
            /**
             * Who attached the personal workspace's limit profile: `admin`, `institution` (this verification), or
             * null without one. `classroom` only ever appears on a class seat, never on a personal workspace.
             *
             * @var 'admin'|'institution'|'classroom'|null
             */
            'profile_source' => $workspace->limit_profile_source?->value,
            /**
             * What verifying the account's own login email would give the personal workspace, for inviting the account
             * to do so; null when there is nothing to invite to. Set only when a code can be requested for that
             * address now, sending limits aside: it is verified and an accepted campus address, not blocked, and not revoked for this
             * account; the account has no `verified` or `grace` claim; no admin's profile is attached; the campus
             * profile is installed, opens more database room than an ordinary account has without lowering another limit, and has places left; and
             * email delivery is on. `max_databases` counts managed databases and `max_database_storage_mb` is their
             * total size in MB, both above 0. It does not say whether another account holds the address: a request
             * answers `202` then too.
             *
             * @var array{max_databases: int, max_database_storage_mb: int}|null
             */
            'account_email_offer' => $data->accountEmailOffer === null ? null : [
                'max_databases' => $data->accountEmailOffer->maxDatabases,
                'max_database_storage_mb' => $data->accountEmailOffer->maxDatabaseStorageMb,
            ],
        ];
    }

    /** @return array{domain: string, name: string|null}|null */
    private function institution(?InstitutionVerification $claim): ?array
    {
        if ($claim === null) {
            return null;
        }

        return [
            'domain' => $claim->institution_domain,
            'name' => $this->resource->institutionNames[$claim->institution_domain] ?? null,
        ];
    }
}
