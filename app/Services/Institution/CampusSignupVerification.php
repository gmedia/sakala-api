<?php

declare(strict_types=1);

namespace App\Services\Institution;

use App\Data\Institution\CampusOfferData;
use App\Models\User;
use App\Services\Auth\EmailLinkConfirmation;

/**
 * Campus verification without a code, for an account that registers with its
 * campus address (ADR-025): the button that verifies the login email proves
 * the same mailbox at the same moment. Only for an account made with email
 * and password whose address has never been verified. An address GitHub or
 * Google vouched for, or one verified earlier, may no longer be the
 * person's, so those keep the code.
 */
final class CampusSignupVerification
{
    public function __construct(
        private readonly CampusLoginEmailOffer $offer,
    ) {}

    /**
     * Needs the confirmation button, because opening a link proves nothing.
     * Stays off until the privacy notice that describes it is in force.
     */
    public static function enabled(): bool
    {
        return config('sakala.campus_verification.signup_enabled') === true
            && CampusVerificationPolicy::enabled()
            && EmailLinkConfirmation::enabled();
    }

    /** What the button gives this still unverified account besides verifying its email, or null. */
    public function offerFor(User $user): ?CampusOfferData
    {
        return self::enabled() && $user->email_verified_at === null && self::registeredWithPassword($user)
            ? $this->offer->forNewAccount($user)
            : null;
    }

    public static function registeredWithPassword(User $user): bool
    {
        return $user->password !== null && ! $user->oauthAccounts()->exists();
    }
}
