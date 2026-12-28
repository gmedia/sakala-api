<?php

declare(strict_types=1);

namespace App\Actions\Auth;

use App\Actions\Institution\ConfirmCampusVerificationAction;
use App\Enums\CampusSignupResult;
use App\Enums\EmailVerificationOutcome;
use App\Enums\InstitutionVerificationStatus;
use App\Exceptions\Auth\EmailLinkInvalidException;
use App\Exceptions\Institution\InstitutionVerificationRuleException;
use App\Models\InstitutionVerification;
use App\Models\User;
use App\Services\Institution\CampusSignupVerification;
use Throwable;

/**
 * The button on the Console's confirmation page: verifies the login email
 * and, when the page announced it, the campus address with it (ADR-025).
 *
 * The email is committed first and stays verified whatever happens to the
 * campus claim. Only the click that verified the email claims: a repeated
 * one, or one after a password reset verified the address, changes nothing,
 * so it cannot bring back a verification its owner released.
 */
final class ConfirmEmailVerificationAction
{
    public function __construct(
        private readonly VerifyEmailAction $verify,
        private readonly ConfirmCampusVerificationAction $campus,
    ) {}

    /**
     * @param  bool  $campusAnnounced  Whether the page said that the button also verifies the campus address.
     * @return CampusSignupResult|null Null when the page announced nothing.
     *
     * @throws EmailLinkInvalidException
     */
    public function handle(int $userId, string $hash, bool $campusAnnounced): ?CampusSignupResult
    {
        $outcome = $this->verify->handle($userId, $hash);

        if ($outcome === EmailVerificationOutcome::Invalid) {
            throw new EmailLinkInvalidException;
        }

        if (! $campusAnnounced) {
            return null;
        }

        $user = User::query()->find($userId);

        if ($user instanceof User && $outcome === EmailVerificationOutcome::Verified) {
            $this->claim($user, $hash);
        }

        return InstitutionVerification::query()->where('user_id', $userId)->where('status', InstitutionVerificationStatus::Verified)->exists()
            ? CampusSignupResult::Verified
            : CampusSignupResult::Refused;
    }

    private function claim(User $user, string $hash): void
    {
        // The hash is of the address whose mailbox pressed the button.
        if (! CampusSignupVerification::enabled()
            || ! CampusSignupVerification::registeredWithPassword($user)
            || ! hash_equals(sha1($user->email), $hash)) {
            return;
        }

        try {
            $this->campus->handleLoginEmail($user, $user->email);
        } catch (InstitutionVerificationRuleException) {
            // Full, taken, blocked, or revoked: the Kampus tab gives the reason when the account asks for a code.
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
