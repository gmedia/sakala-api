<?php

declare(strict_types=1);

namespace App\Actions\Institution;

use App\Data\Institution\CampusEmailData;
use App\Enums\InstitutionVerificationStatus;
use App\Exceptions\Institution\CampusEmailDomainBlockedException;
use App\Exceptions\Institution\CampusEmailNotEligibleException;
use App\Exceptions\Institution\CampusEmailRevokedException;
use App\Exceptions\Institution\CampusEmailTakenException;
use App\Exceptions\Institution\CampusVerificationAccountUnverifiedException;
use App\Exceptions\Institution\CampusVerificationCodeInvalidException;
use App\Exceptions\Institution\CampusVerificationFullException;
use App\Exceptions\Institution\CampusVerificationUnavailableException;
use App\Models\InstitutionVerification;
use App\Models\LimitProfile;
use App\Models\User;
use App\Services\Institution\CampusAdminNotifier;
use App\Services\Institution\CampusEmailMatcher;
use App\Services\Institution\CampusProfileGrant;
use App\Services\Institution\CampusVerificationCode;
use App\Services\Institution\CampusVerificationPolicy;
use App\Support\Institution\InstitutionAudit;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Makes a campus address `verified` for an account: the only place that does
 * (ADR-025). The proof of the mailbox is either the 6-digit code of the
 * pending claim, or, for an account that just registered with that address,
 * the button that verified its login email (ConfirmEmailVerificationAction).
 * Everything after the proof is the same: activate().
 *
 * A right proof makes the claim `verified` for 12 months and attaches the
 * campus profile to the personal workspace, unless an admin's profile is
 * there. The account's previous active claim, if any, becomes `released` in
 * the same transaction, so changing or renewing the address leaves no gap.
 *
 * - A wrong code counts an attempt, committed even though the request fails;
 *   after 5 the code is spent.
 * - The capacity check and the count run under the campus profile's row
 *   lock, so two confirmations cannot pass the limit together.
 * - Two accounts confirming the same address at once: the partial unique
 *   index lets one win; the other gets `CAMPUS_EMAIL_TAKEN`.
 * - Sending the same right code again after it succeeded answers the current
 *   state instead of an error, until the code would have expired.
 */
final class ConfirmCampusVerificationAction
{
    private const OK = 'ok';

    private const INVALID = 'invalid';

    private const FULL = 'full';

    private const TAKEN = 'taken';

    /** What proved the mailbox, in the audit event. */
    private const PROOF_CODE = 'code';

    private const PROOF_LOGIN_EMAIL = 'login_email';

    /** The partial unique index on active addresses, as PostgreSQL and SQLite name it in the error. */
    private const ACTIVE_EMAIL_INDEX_MARKERS = ['institution_verifications_active_email_unique', 'institution_verifications.canonical_email'];

    public function __construct(
        private readonly CampusVerificationCode $codes,
        private readonly CampusEmailMatcher $matcher,
        private readonly CampusProfileGrant $grant,
        private readonly CampusVerificationPolicy $policy,
        private readonly CampusAdminNotifier $admins,
    ) {}

    /**
     * @throws CampusVerificationCodeInvalidException
     * @throws CampusVerificationFullException
     * @throws CampusEmailTakenException
     * @throws CampusEmailDomainBlockedException
     * @throws CampusEmailRevokedException
     * @throws CampusVerificationUnavailableException
     */
    public function handle(User $user, string $code): void
    {
        $this->run(fn (): string => $this->confirm($user, $code));
    }

    /**
     * Claims the account's own login email, whose mailbox the caller has just
     * seen proven. Never call it for an address verified earlier. Does nothing
     * when the account already holds an active claim.
     *
     * @throws CampusVerificationAccountUnverifiedException When $email is not the account's verified email any more.
     * @throws CampusEmailNotEligibleException
     * @throws CampusVerificationFullException
     * @throws CampusEmailTakenException
     * @throws CampusEmailDomainBlockedException
     * @throws CampusEmailRevokedException
     * @throws CampusVerificationUnavailableException
     */
    public function handleLoginEmail(User $user, string $email): void
    {
        $match = $this->matcher->match($email);

        $this->run(fn (): string => $this->claimLoginEmail($user, $email, $match));
    }

    /** @param  Closure(): string  $claim */
    private function run(Closure $claim): void
    {
        try {
            $outcome = DB::transaction($claim);
        } catch (UniqueConstraintViolationException $exception) {
            if (! self::isActiveEmailConflict($exception)) {
                throw $exception;
            }

            throw new CampusEmailTakenException;
        }

        match ($outcome) {
            self::INVALID => throw new CampusVerificationCodeInvalidException,
            self::FULL => throw new CampusVerificationFullException,
            self::TAKEN => throw new CampusEmailTakenException,
            default => null,
        };
    }

    private function confirm(User $user, string $code): string
    {
        User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
        $profile = $this->grant->profile() ?? throw new CampusVerificationUnavailableException;
        $now = CarbonImmutable::now();

        /** @var InstitutionVerification|null $claim */
        $claim = InstitutionVerification::query()
            ->where('user_id', $user->id)
            ->where('status', InstitutionVerificationStatus::Pending)
            ->lockForUpdate()
            ->first();

        if ($claim === null) {
            return $this->alreadyConfirmed($user, $code, $now) ? self::OK : self::INVALID;
        }

        if ($claim->code_expires_at === null || $claim->code_expires_at->lessThanOrEqualTo($now)
            || $claim->code_attempts >= CampusVerificationPolicy::MAX_CODE_ATTEMPTS) {
            return self::INVALID;
        }

        if (! $this->codes->matches($code, $claim->code_hash)) {
            $claim->increment('code_attempts');

            if ($claim->code_attempts >= CampusVerificationPolicy::MAX_CODE_ATTEMPTS) {
                InstitutionAudit::record($user, InstitutionAudit::CODE_REJECTED, $claim, ['attempts' => $claim->code_attempts]);
            }

            return self::INVALID;
        }

        return $this->activate($user, $claim, $profile, $now, self::PROOF_CODE);
    }

    private function claimLoginEmail(User $user, string $email, CampusEmailData $match): string
    {
        $locked = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();

        if ($locked->email_verified_at === null || $locked->email !== $email) {
            throw new CampusVerificationAccountUnverifiedException;
        }

        $profile = $this->grant->profile() ?? throw new CampusVerificationUnavailableException;

        if (InstitutionVerification::query()->where('user_id', $user->id)->active()->exists()) {
            return self::OK;
        }

        // Not saved until activate() accepts it, so a refusal leaves no claim behind.
        $claim = new InstitutionVerification([
            'user_id' => $user->id,
            'kind' => InstitutionVerification::KIND_CAMPUS_EMAIL,
            'status' => InstitutionVerificationStatus::Pending,
            'email' => $match->email,
            'canonical_email' => $match->canonical,
            'institution_domain' => $match->institutionDomain,
            'code_attempts' => 0,
        ]);

        return $this->activate($user, $claim, $profile, CarbonImmutable::now(), self::PROOF_LOGIN_EMAIL);
    }

    /** Turns a proven claim into the account's active one, under the account's row lock. Changes nothing when it refuses. */
    private function activate(User $user, InstitutionVerification $claim, LimitProfile $profile, CarbonImmutable $now, string $proof): string
    {
        $host = substr((string) strrchr((string) $claim->email, '@'), 1);

        if ($this->matcher->blocked($host)) {
            throw new CampusEmailDomainBlockedException;
        }

        // Revoking deletes the account's pending claim; this covers a claim
        // that reached here another way.
        if (InstitutionVerification::reclaimBlocked($user->id, $this->codes->emailHash((string) $claim->canonical_email))) {
            throw new CampusEmailRevokedException;
        }

        if ($this->heldElsewhere($claim)) {
            return self::TAKEN;
        }

        $workspace = $this->grant->lockPersonalWorkspace($user);
        // Serializes every confirmation, so the count below cannot be passed twice.
        LimitProfile::query()->whereKey($profile->id)->lockForUpdate()->firstOrFail();

        /** @var InstitutionVerification|null $previous */
        $previous = InstitutionVerification::query()->where('user_id', $user->id)->active()->lockForUpdate()->first();
        $activeBefore = InstitutionVerification::query()->active()->count();

        if ($previous === null && $activeBefore >= $this->policy->maxActive()) {
            return self::FULL;
        }

        if ($previous !== null) {
            $previous->forceFill([
                'status' => InstitutionVerificationStatus::Released,
                'ended_at' => $now,
                'email' => null,
                'canonical_email' => null,
            ])->save();
        }

        // The hash stays until the code would have expired, so a repeated
        // confirmation can be recognized; the sweep clears it after that.
        $claim->forceFill([
            'status' => InstitutionVerificationStatus::Verified,
            'verified_at' => $now,
            'verified_until' => $this->policy->verifiedUntil($now),
            'grace_ends_at' => null,
            'is_renewal' => $previous !== null,
            'reminded_30_days_at' => null,
            'reminded_7_days_at' => null,
        ])->save();

        $applied = $this->grant->apply($workspace, $profile);

        InstitutionAudit::record($user, InstitutionAudit::VERIFIED, $claim, [
            'renewal' => $previous !== null,
            'replaced_verification_id' => $previous?->id,
            'profile_applied' => $applied,
            'proof' => $proof,
        ]);

        if ($previous === null) {
            $this->admins->afterNewVerification($activeBefore + 1, $claim->institution_domain);
        }

        return self::OK;
    }

    /** The same right code sent again after it was accepted, while it is still valid. */
    private function alreadyConfirmed(User $user, string $code, CarbonImmutable $now): bool
    {
        $active = InstitutionVerification::query()
            ->where('user_id', $user->id)
            ->where('status', InstitutionVerificationStatus::Verified)
            ->whereNotNull('code_hash')
            ->where('code_expires_at', '>', $now)
            ->first();

        return $active !== null && $this->codes->matches($code, $active->code_hash);
    }

    private function heldElsewhere(InstitutionVerification $claim): bool
    {
        return InstitutionVerification::query()
            ->active()
            ->where('canonical_email', $claim->canonical_email)
            ->where('user_id', '!=', $claim->user_id)
            ->exists();
    }

    private static function isActiveEmailConflict(UniqueConstraintViolationException $exception): bool
    {
        foreach (self::ACTIVE_EMAIL_INDEX_MARKERS as $marker) {
            if (str_contains($exception->getMessage(), $marker)) {
                return true;
            }
        }

        return false;
    }
}
