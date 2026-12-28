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
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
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
    private const LOCK_SECONDS = 15;

    private const LOCK_WAIT_SECONDS = 5;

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
        try {
            // Only for the answer: a second click that lands between the two
            // commits would find no claim yet and answer `refused`.
            return Cache::lock(self::lockKey($userId), self::LOCK_SECONDS)
                ->block(self::LOCK_WAIT_SECONDS, fn (): ?CampusSignupResult => $this->confirm($userId, $hash, $campusAnnounced));
        } catch (LockTimeoutException) {
            return $this->confirm($userId, $hash, $campusAnnounced);
        }
    }

    public static function lockKey(int $userId): string
    {
        return "email-verification-confirm:{$userId}";
    }

    /** @throws EmailLinkInvalidException */
    private function confirm(int $userId, string $hash, bool $campusAnnounced): ?CampusSignupResult
    {
        $outcome = $this->verify->handle($userId, $hash);

        if ($outcome === EmailVerificationOutcome::Invalid) {
            throw new EmailLinkInvalidException;
        }

        if (! $campusAnnounced) {
            return null;
        }

        try {
            if ($outcome === EmailVerificationOutcome::Verified) {
                $this->claim(User::query()->findOrFail($userId), $hash);
            }

            return InstitutionVerification::query()->where('user_id', $userId)->where('status', InstitutionVerificationStatus::Verified)->exists()
                ? CampusSignupResult::Verified
                : CampusSignupResult::Refused;
        } catch (InstitutionVerificationRuleException) {
            // Full, taken, blocked, or revoked: the Kampus tab gives the reason when the account asks for a code.
        } catch (Throwable $exception) {
            report($exception);
        }

        return CampusSignupResult::Refused;
    }

    /** @throws InstitutionVerificationRuleException */
    private function claim(User $user, string $hash): void
    {
        // The hash is of the address whose mailbox pressed the button.
        if (! CampusSignupVerification::enabled()
            || ! CampusSignupVerification::registeredWithPassword($user)
            || ! hash_equals(sha1($user->email), $hash)) {
            return;
        }

        $this->campus->handleLoginEmail($user, $user->email);
    }
}
