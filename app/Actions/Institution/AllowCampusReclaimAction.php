<?php

declare(strict_types=1);

namespace App\Actions\Institution;

use App\Exceptions\Institution\InstitutionVerificationNotBlockingException;
use App\Models\InstitutionVerification;
use App\Models\User;
use App\Support\Institution\InstitutionAudit;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Lets the account of a revoked claim verify the same address again
 * (ADR-025). The claim stays `revoked`; only its hold on the address ends.
 */
final class AllowCampusReclaimAction
{
    /** @throws InstitutionVerificationNotBlockingException */
    public function handle(User $admin, InstitutionVerification $claim, string $reason): InstitutionVerification
    {
        return DB::transaction(function () use ($admin, $claim, $reason): InstitutionVerification {
            /** @var InstitutionVerification $locked */
            $locked = InstitutionVerification::query()->whereKey($claim->id)->lockForUpdate()->firstOrFail();

            if (! $locked->blocksReclaim()) {
                throw new InstitutionVerificationNotBlockingException;
            }

            $locked->forceFill(['reclaim_allowed_at' => CarbonImmutable::now()])->save();

            InstitutionAudit::record($admin, InstitutionAudit::RECLAIM_ALLOWED, $locked, ['reason' => $reason]);

            return $locked;
        });
    }
}
