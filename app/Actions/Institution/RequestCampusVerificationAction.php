<?php

declare(strict_types=1);

namespace App\Actions\Institution;

use App\Enums\InstitutionVerificationStatus;
use App\Exceptions\Institution\CampusEmailDomainBlockedException;
use App\Exceptions\Institution\CampusEmailNotEligibleException;
use App\Exceptions\Institution\CampusVerificationFullException;
use App\Exceptions\Institution\CampusVerificationRateLimitedException;
use App\Exceptions\Institution\CampusVerificationUnavailableException;
use App\Models\InstitutionVerification;
use App\Models\User;
use App\Notifications\Institution\CampusEmailInUseNotification;
use App\Notifications\Institution\CampusVerificationCodeNotification;
use App\Services\Institution\CampusCodeThrottle;
use App\Services\Institution\CampusEmailMatcher;
use App\Services\Institution\CampusProfileGrant;
use App\Services\Institution\CampusVerificationCode;
use App\Services\Institution\CampusVerificationPolicy;
use App\Support\Institution\InstitutionAudit;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * Starts or restarts a campus verification (ADR-025): the account's one
 * pending claim gets the new address and a new 6-digit code, mailed to that
 * address. Asking again replaces the code.
 *
 * When the address is active on another account, the claim is stored the
 * same way but without a code, and the address gets a short notice instead.
 * The answer and the stored state look the same, so nobody learns which
 * addresses are registered; confirming such a claim always fails.
 *
 * Refusals (not a campus address, blocked, full, too many emails) happen
 * before anything is stored or sent.
 */
final class RequestCampusVerificationAction
{
    public function __construct(
        private readonly CampusEmailMatcher $matcher,
        private readonly CampusVerificationCode $codes,
        private readonly CampusCodeThrottle $throttle,
        private readonly CampusProfileGrant $grant,
        private readonly CampusVerificationPolicy $policy,
    ) {}

    /**
     * @throws CampusEmailNotEligibleException
     * @throws CampusEmailDomainBlockedException
     * @throws CampusVerificationFullException
     * @throws CampusVerificationRateLimitedException
     * @throws CampusVerificationUnavailableException
     */
    public function handle(User $user, string $email): InstitutionVerification
    {
        if ($this->grant->profile() === null) {
            throw new CampusVerificationUnavailableException;
        }

        $match = $this->matcher->match($email);

        return DB::transaction(function () use ($user, $match): InstitutionVerification {
            // One request per account at a time: the pending claim is replaced, not duplicated.
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();

            $holdsActive = InstitutionVerification::query()->where('user_id', $user->id)->active()->exists();

            if (! $holdsActive && InstitutionVerification::query()->active()->count() >= $this->policy->maxActive()) {
                throw new CampusVerificationFullException;
            }

            $this->throttle->attempt($user->id, $match);

            $takenElsewhere = InstitutionVerification::query()
                ->active()
                ->where('canonical_email', $match->canonical)
                ->where('user_id', '!=', $user->id)
                ->exists();

            $now = CarbonImmutable::now();
            $code = $takenElsewhere ? null : $this->codes->generate();
            $expiresAt = $this->policy->codeExpiresAt($now);

            $claim = InstitutionVerification::query()
                ->where('user_id', $user->id)
                ->where('status', InstitutionVerificationStatus::Pending)
                ->first() ?? new InstitutionVerification([
                    'user_id' => $user->id,
                    'kind' => InstitutionVerification::KIND_CAMPUS_EMAIL,
                    'status' => InstitutionVerificationStatus::Pending,
                ]);

            $claim->fill([
                'email' => $match->email,
                'canonical_email' => $match->canonical,
                'institution_domain' => $match->institutionDomain,
                'code_hash' => $code === null ? null : $this->codes->hash($code),
                'code_expires_at' => $expiresAt,
                'code_attempts' => 0,
                'code_sent_at' => $now,
            ])->save();

            InstitutionAudit::record($user, InstitutionAudit::REQUESTED, $claim, [
                'address_in_use' => $takenElsewhere,
            ]);

            $notification = $code === null
                ? new CampusEmailInUseNotification
                : new CampusVerificationCodeNotification($code, $expiresAt);

            Notification::route('mail', $match->email)->notify($notification);

            return $claim;
        });
    }
}
