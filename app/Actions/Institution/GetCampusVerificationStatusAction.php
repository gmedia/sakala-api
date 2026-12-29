<?php

declare(strict_types=1);

namespace App\Actions\Institution;

use App\Actions\Workspace\CreatePersonalWorkspaceAction;
use App\Data\Institution\CampusVerificationStatusData;
use App\Enums\InstitutionVerificationStatus;
use App\Models\InstitutionDomain;
use App\Models\InstitutionVerification;
use App\Models\User;
use App\Services\Institution\CampusLoginEmailOffer;

/** The account's campus verification as the Console shows it (ADR-025). */
final class GetCampusVerificationStatusAction
{
    /** Statuses the status endpoint reports as the current claim; `released` was replaced by a newer one. */
    private const SHOWN = [
        InstitutionVerificationStatus::Verified,
        InstitutionVerificationStatus::Grace,
        InstitutionVerificationStatus::Expired,
        InstitutionVerificationStatus::Revoked,
    ];

    public function __construct(
        private readonly CreatePersonalWorkspaceAction $personalWorkspace,
        private readonly CampusLoginEmailOffer $offer,
    ) {}

    public function handle(User $user): CampusVerificationStatusData
    {
        $current = InstitutionVerification::query()
            ->where('user_id', $user->id)
            ->whereIn('status', self::SHOWN)
            // An active claim wins over a newer ended one; there is at most one active.
            ->orderByRaw('CASE WHEN status IN (?, ?) THEN 0 ELSE 1 END', InstitutionVerificationStatus::activeValues())
            ->latest('created_at')
            ->latest('id')
            ->first();

        $pending = InstitutionVerification::query()
            ->where('user_id', $user->id)
            ->where('status', InstitutionVerificationStatus::Pending)
            ->first();

        $domains = array_values(array_unique(array_filter([$current?->institution_domain, $pending?->institution_domain])));

        /** @var array<string, string> $names */
        $names = $domains === [] ? [] : InstitutionDomain::query()
            ->whereIn('domain', $domains)
            ->whereNotNull('name')
            ->pluck('name', 'domain')
            ->all();

        return new CampusVerificationStatusData(
            current: $current,
            pending: $pending,
            personalWorkspace: $this->personalWorkspace->handle($user),
            institutionNames: $names,
            accountEmailOffer: $this->offer->forAccount($user),
        );
    }
}
