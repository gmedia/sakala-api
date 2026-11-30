<?php

declare(strict_types=1);

namespace App\Actions\Institution;

use App\Enums\InstitutionVerificationStatus;
use App\Exceptions\Institution\InstitutionVerificationNotActiveException;
use App\Models\InstitutionVerification;
use App\Models\User;
use App\Services\Institution\CampusVerificationLifecycle;
use Illuminate\Support\Facades\DB;

/**
 * An admin ends a claim for abuse (ADR-025): `revoked` at once, without
 * grace. The campus profile is detached when a verification attached it, the
 * databases lock when they no longer fit, and the user is told the reason.
 * Nothing is deleted. A pending claim is revoked the same way, so its code
 * stops working.
 */
final class RevokeCampusVerificationAction
{
    public function __construct(
        private readonly CampusVerificationLifecycle $lifecycle,
    ) {}

    /** @throws InstitutionVerificationNotActiveException */
    public function handle(User $admin, InstitutionVerification $claim, string $reason): InstitutionVerification
    {
        return DB::transaction(function () use ($admin, $claim, $reason): InstitutionVerification {
            User::query()->whereKey($claim->user_id)->lockForUpdate()->firstOrFail();

            /** @var InstitutionVerification $locked */
            $locked = InstitutionVerification::query()->whereKey($claim->id)->lockForUpdate()->firstOrFail();

            if (! $locked->status->isActive() && $locked->status !== InstitutionVerificationStatus::Pending) {
                throw new InstitutionVerificationNotActiveException($locked->status->value);
            }

            $this->lifecycle->end($locked, InstitutionVerificationStatus::Revoked, $admin, $reason);

            return $locked->refresh();
        });
    }
}
