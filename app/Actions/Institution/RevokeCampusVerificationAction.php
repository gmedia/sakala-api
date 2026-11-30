<?php

declare(strict_types=1);

namespace App\Actions\Institution;

use App\Enums\InstitutionVerificationStatus;
use App\Exceptions\Institution\InstitutionVerificationNotActiveException;
use App\Models\InstitutionVerification;
use App\Models\User;
use App\Services\Institution\CampusVerificationCode;
use App\Services\Institution\CampusVerificationLifecycle;
use Illuminate\Support\Facades\DB;

/**
 * An admin ends a claim for abuse (ADR-025): `revoked` at once, without
 * grace. The campus profile is detached when a verification attached it, the
 * databases lock when they no longer fit, and the user is told the reason.
 * Nothing is deleted except a code still waiting to be typed.
 *
 * In the same transaction:
 * - the account's other pending claim is deleted, so a renewal asked before
 *   the revoke can no longer be confirmed;
 * - the claim keeps an HMAC of its canonical address (`revoked_email_hash`),
 *   and the account cannot claim that address again until an admin allows it
 *   (AllowCampusReclaimAction). The address itself is cleared as usual.
 *
 * A pending claim is revoked the same way, so its code stops working.
 */
final class RevokeCampusVerificationAction
{
    public function __construct(
        private readonly CampusVerificationLifecycle $lifecycle,
        private readonly CampusVerificationCode $codes,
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

            $emailHash = $locked->canonical_email === null ? null : $this->codes->emailHash($locked->canonical_email);

            InstitutionVerification::query()
                ->where('user_id', $locked->user_id)
                ->where('status', InstitutionVerificationStatus::Pending)
                ->whereKeyNot($locked->id)
                ->delete();

            $this->lifecycle->end($locked, InstitutionVerificationStatus::Revoked, $admin, $reason);
            $locked->forceFill(['revoked_email_hash' => $emailHash])->save();

            return $locked->refresh();
        });
    }
}
