<?php

declare(strict_types=1);

namespace App\Actions\Institution;

use App\Data\Institution\CampusEmailData;
use App\Enums\InstitutionVerificationStatus;
use App\Exceptions\Institution\CampusEmailDomainBlockedException;
use App\Exceptions\Institution\CampusEmailNotEligibleException;
use App\Exceptions\Institution\CampusEmailRevokedException;
use App\Exceptions\Institution\CampusVerificationAccountUnverifiedException;
use App\Exceptions\Institution\CampusVerificationFullException;
use App\Exceptions\Institution\CampusVerificationRateLimitedException;
use App\Exceptions\Institution\CampusVerificationUnavailableException;
use App\Models\InstitutionVerification;
use App\Models\User;
use App\Notifications\Institution\CampusEmailInUseNotification;
use App\Notifications\Institution\CampusVerificationCodeNotification;
use App\Services\Institution\CampusAdminNotifier;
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
 * Two cases store the claim the same way but without a code, so confirming
 * it always fails, and answer exactly as usual: the address is active on
 * another account (the address gets a short notice instead of a code), or
 * the mailbox already received its emails for the day from every account
 * together (nothing is sent). Nobody learns which addresses are registered or
 * were asked for.
 *
 * Refusals (unverified account, not a campus address, blocked, revoked for
 * this account, full, too many requests) happen before anything is stored or
 * sent.
 */
final class RequestCampusVerificationAction
{
    private const DELIVER_CODE = 'code';

    private const DELIVER_IN_USE_NOTICE = 'in_use_notice';

    private const DELIVER_NOTHING = 'nothing';

    public function __construct(
        private readonly CampusEmailMatcher $matcher,
        private readonly CampusVerificationCode $codes,
        private readonly CampusCodeThrottle $throttle,
        private readonly CampusProfileGrant $grant,
        private readonly CampusVerificationPolicy $policy,
        private readonly CampusAdminNotifier $admins,
    ) {}

    /**
     * @throws CampusVerificationAccountUnverifiedException
     * @throws CampusEmailNotEligibleException
     * @throws CampusEmailDomainBlockedException
     * @throws CampusEmailRevokedException
     * @throws CampusVerificationFullException
     * @throws CampusVerificationRateLimitedException
     * @throws CampusVerificationUnavailableException
     */
    public function handle(User $user, string $email): InstitutionVerification
    {
        if ($user->email_verified_at === null) {
            throw new CampusVerificationAccountUnverifiedException;
        }

        if ($this->grant->profile() === null) {
            throw new CampusVerificationUnavailableException;
        }

        $match = $this->matcher->match($email);

        try {
            return DB::transaction(fn (): InstitutionVerification => $this->request($user, $match));
        } catch (CampusVerificationRateLimitedException $exception) {
            // After the rollback, so the in-app notice is not rolled back with it.
            foreach ($exception->sharedLimitsReached as $reached) {
                $this->admins->codeLimitReached($reached['scope'], $reached['institution'], $reached['limit'], $reached['window_seconds']);
            }

            throw $exception;
        }
    }

    private function request(User $user, CampusEmailData $match): InstitutionVerification
    {
        // One request per account at a time: the pending claim is replaced, not duplicated.
        User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();

        if (InstitutionVerification::reclaimBlocked($user->id, $this->codes->emailHash($match->canonical))) {
            throw new CampusEmailRevokedException;
        }

        $holdsActive = InstitutionVerification::query()->where('user_id', $user->id)->active()->exists();

        if (! $holdsActive && InstitutionVerification::query()->active()->count() >= $this->policy->maxActive()) {
            throw new CampusVerificationFullException;
        }

        $mayEmail = $this->throttle->attempt($user->id, $match);

        $takenElsewhere = InstitutionVerification::query()
            ->active()
            ->where('canonical_email', $match->canonical)
            ->where('user_id', '!=', $user->id)
            ->exists();

        $delivery = match (true) {
            ! $mayEmail => self::DELIVER_NOTHING,
            $takenElsewhere => self::DELIVER_IN_USE_NOTICE,
            default => self::DELIVER_CODE,
        };

        $now = CarbonImmutable::now();
        $code = $delivery === self::DELIVER_CODE ? $this->codes->generate() : null;
        $expiresAt = $this->policy->codeExpiresAt($now);

        // Locked, so the sweep's cleanup of stale pending claims waits for this
        // update and then sees the new expiry instead of deleting the claim.
        $claim = InstitutionVerification::query()
            ->where('user_id', $user->id)
            ->where('status', InstitutionVerificationStatus::Pending)
            ->lockForUpdate()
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
            'delivery' => $delivery,
        ]);

        if ($delivery !== self::DELIVER_NOTHING) {
            $notification = $code === null
                ? new CampusEmailInUseNotification
                : new CampusVerificationCodeNotification($code, $expiresAt);

            Notification::route('mail', $match->email)->notify($notification);
        }

        return $claim;
    }
}
