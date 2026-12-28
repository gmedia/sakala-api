<?php

declare(strict_types=1);

namespace App\Services\Institution;

use App\Data\Institution\CampusEmailData;
use App\Data\Institution\CampusOfferData;
use App\Enums\LimitProfileSource;
use App\Exceptions\Institution\CampusEmailDomainBlockedException;
use App\Exceptions\Institution\CampusEmailNotEligibleException;
use App\Models\InstitutionVerification;
use App\Models\User;
use App\Services\Runtime\PilotRuntimeLimitService;

/**
 * Whether campus verification (ADR-025) is worth mentioning to an account
 * whose own login email is a campus address, and what it would give, read
 * from the installed profile. Only decides what to say: every rule is checked
 * again when a verification is requested and confirmed.
 */
final class CampusLoginEmailOffer
{
    public function __construct(
        private readonly CampusEmailMatcher $matcher,
        private readonly CampusVerificationCode $codes,
        private readonly CampusProfileGrant $grant,
        private readonly CampusVerificationPolicy $policy,
        private readonly PilotRuntimeLimitService $limits,
        private readonly CampusProfileDefaultsCheck $defaults,
    ) {}

    /**
     * For the email that verifies a new account's address, so before that
     * address is verified. Null also when another account holds the address:
     * only the mailbox itself learns that, by the sentence not being there.
     */
    public function forNewAccount(User $user): ?CampusOfferData
    {
        $match = $this->match($user->email);

        return $match === null || $this->heldElsewhere($user, $match) ? null : $this->current();
    }

    /**
     * For the signed-in account. An address another account holds still gets
     * the offer: a verification request does not say so either, it tells the
     * mailbox instead.
     */
    public function forAccount(User $user): ?CampusOfferData
    {
        if ($user->email_verified_at === null) {
            return null;
        }

        $match = $this->match($user->email);

        if ($match === null
            || InstitutionVerification::reclaimBlocked($user->id, $this->codes->emailHash($match->canonical))
            || InstitutionVerification::query()->where('user_id', $user->id)->active()->exists()
            || $this->hasOtherProfile($user)) {
            return null;
        }

        return $this->current();
    }

    /** What a verification started now would give; null when none can start, or it would give no more than an ordinary account has or lower any of its limits. */
    public function current(): ?CampusOfferData
    {
        if (! CampusVerificationPolicy::enabled() || ! config('sakala.email_delivery_enabled')) {
            return null;
        }

        $profile = $this->grant->profile();

        if ($profile === null || InstitutionVerification::query()->active()->count() >= $this->policy->maxActive()) {
            return null;
        }

        $campus = $this->limits->personalLimitsUnder($profile);
        $ordinary = $this->limits->personalLimitsUnder(null);
        $usable = $campus->max_databases > 0 && $campus->max_database_storage_mb > 0;
        $gains = $campus->max_databases > $ordinary->max_databases || $campus->max_database_storage_mb > $ordinary->max_database_storage_mb;

        return $usable && $gains && $this->defaults->lowered($profile) === [] ? new CampusOfferData($campus->max_databases, $campus->max_database_storage_mb) : null;
    }

    /** The address as a campus address, or null when the feature is off or it is not accepted. */
    public function match(string $email): ?CampusEmailData
    {
        if (! CampusVerificationPolicy::enabled()) {
            return null;
        }

        try {
            return $this->matcher->match($email);
        } catch (CampusEmailNotEligibleException|CampusEmailDomainBlockedException) {
            return null;
        }
    }

    public function heldElsewhere(User $user, CampusEmailData $match): bool
    {
        return InstitutionVerification::query()
            ->active()
            ->where('canonical_email', $match->canonical)
            ->where('user_id', '!=', $user->id)
            ->exists();
    }

    /** An admin's profile wins over the campus one, so verifying would change nothing. */
    private function hasOtherProfile(User $user): bool
    {
        $workspace = $user->personalWorkspace()->first(['id', 'limit_profile_id', 'limit_profile_source']);

        return $workspace?->limit_profile_id !== null && $workspace->limit_profile_source !== LimitProfileSource::Institution;
    }
}
