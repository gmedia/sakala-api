<?php

declare(strict_types=1);

namespace App\Actions\Auth;

use App\Enums\EmailVerificationOutcome;
use App\Models\User;
use App\Services\Auth\ConsoleAuthenticationRedirect;
use App\Services\Auth\EmailLinkConfirmation;
use App\Services\Institution\CampusSignupVerification;

/**
 * Where an opened email link leads: to the Console page with the button, or,
 * while EmailLinkConfirmation is off, to the result of applying it at once.
 * The caller has checked the signature. Links sent before the switch are the
 * same links, so they work under both.
 */
final class OpenEmailLinkAction
{
    public function __construct(
        private readonly EmailLinkConfirmation $confirmation,
        private readonly ConsoleAuthenticationRedirect $redirect,
        private readonly CampusSignupVerification $campus,
        private readonly VerifyEmailAction $verify,
        private readonly ConfirmEmailChangeAction $change,
    ) {}

    public function verification(int $userId, string $hash, int $expires): string
    {
        if (! EmailLinkConfirmation::enabled()) {
            return $this->verify->handle($userId, $hash) === EmailVerificationOutcome::Invalid
                ? $this->redirect->emailVerificationError()
                : $this->redirect->emailVerificationSuccess();
        }

        $user = User::query()->find($userId);

        if ($user === null || ! hash_equals(sha1($user->getEmailForVerification()), $hash)) {
            return $this->redirect->emailVerificationError();
        }

        return $user->hasVerifiedEmail()
            ? $this->redirect->emailVerificationSuccess()
            : $this->confirmation->verificationPage($user, $expires, campus: $this->campus->offerFor($user) !== null);
    }

    public function emailChange(int $userId, string $hash, int $expires): string
    {
        if (! EmailLinkConfirmation::enabled()) {
            return $this->change->handle($userId, $hash)
                ? $this->redirect->emailChangeSuccess()
                : $this->redirect->emailChangeError();
        }

        $user = User::query()->find($userId);

        return $user?->pending_email !== null && hash_equals(sha1($user->pending_email), $hash)
            ? $this->confirmation->emailChangePage($user, $user->pending_email, $expires)
            : $this->redirect->emailChangeError();
    }
}
