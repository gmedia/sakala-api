<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Actions\Auth\SyncGoogleOAuthIdentityAction;
use App\Data\Auth\GoogleOAuthIdentityData;
use App\Enums\GoogleOAuthFailure;
use App\Enums\LoginMethod;
use App\Exceptions\Auth\GoogleOAuthIdentityException;
use App\Http\Controllers\Controller;
use App\Services\Auth\ConsoleAuthenticationRedirect;
use App\Services\Auth\ConsoleLogin;
use Illuminate\Http\Request;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\InvalidStateException;
use Laravel\Socialite\Two\User as SocialiteUser;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Throwable;

final class GoogleCallbackController extends Controller
{
    public function __invoke(
        Request $request,
        SyncGoogleOAuthIdentityAction $syncGoogleOAuthIdentity,
        ConsoleAuthenticationRedirect $consoleAuthenticationRedirect,
        ConsoleLogin $consoleLogin,
    ): RedirectResponse {
        if ($request->query('error') !== null) {
            if (! $this->consumeAndValidateOAuthState($request)) {
                return $this->redirectToLoginError(
                    $consoleAuthenticationRedirect,
                    GoogleOAuthFailure::InvalidState,
                );
            }

            return $this->redirectToLoginError(
                $consoleAuthenticationRedirect,
                $request->query('error') === 'access_denied'
                    ? GoogleOAuthFailure::AccessDenied
                    : GoogleOAuthFailure::ProviderFailure,
            );
        }

        try {
            $socialiteUser = Socialite::driver('google')->user();

            if (! $socialiteUser instanceof SocialiteUser) {
                throw new GoogleOAuthIdentityException(GoogleOAuthFailure::ProviderFailure);
            }

            $identity = GoogleOAuthIdentityData::fromSocialiteUser($socialiteUser);
            $user = $syncGoogleOAuthIdentity->handle($identity);
        } catch (GoogleOAuthIdentityException $exception) {
            return $this->redirectToLoginError(
                $consoleAuthenticationRedirect,
                $exception->failure,
            );
        } catch (InvalidStateException) {
            return $this->redirectToLoginError(
                $consoleAuthenticationRedirect,
                GoogleOAuthFailure::InvalidState,
            );
        } catch (Throwable $exception) {
            report($exception);

            return $this->redirectToLoginError(
                $consoleAuthenticationRedirect,
                GoogleOAuthFailure::ProviderFailure,
            );
        }

        if ($consoleLogin->start($user, LoginMethod::Google) !== null) {
            return redirect()->away($consoleAuthenticationRedirect->twoFactorChallenge(LoginMethod::Google));
        }

        return redirect()->away($consoleAuthenticationRedirect->dashboard());
    }

    private function consumeAndValidateOAuthState(Request $request): bool
    {
        $expectedState = $request->session()->pull('state');
        $providedState = $request->query('state');

        if (! is_string($expectedState) || $expectedState === ''
            || ! is_string($providedState) || $providedState === '') {
            return false;
        }

        return hash_equals($expectedState, $providedState);
    }

    private function redirectToLoginError(
        ConsoleAuthenticationRedirect $consoleAuthenticationRedirect,
        GoogleOAuthFailure $failure,
    ): RedirectResponse {
        return redirect()->away($consoleAuthenticationRedirect->loginError($failure));
    }
}
