<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\URL;

/**
 * The step between an emailed link and its effect. Link scanners in campus
 * and office mailboxes open every link, so with
 * SAKALA_EMAIL_LINK_CONFIRMATION_ENABLED on, opening one changes nothing: it
 * leads to a Console page whose button POSTs to the API.
 *
 * That page gets a query signed for the POST alone, with the expiry of the
 * emailed link. The signature covers the path, not the host, because the
 * Console may reach the API under another one.
 */
final class EmailLinkConfirmation
{
    public const VERIFY_ROUTE = 'api.v1.public.email.verify';

    public const CHANGE_ROUTE = 'api.v1.public.email.change';

    /** Set when the page said that its button also starts campus verification. */
    public const CAMPUS_PARAMETER = 'campus';

    public function __construct(
        private readonly ConsoleAuthenticationRedirect $console,
    ) {}

    /** Off until the Console of the installation has both pages; a link would lead nowhere without them. */
    public static function enabled(): bool
    {
        return config('sakala.email_link_confirmation_enabled') === true;
    }

    public function verificationPage(User $user, int $expires, bool $campus): string
    {
        return $this->console->emailVerificationConfirm($this->signedQuery(self::VERIFY_ROUTE, $expires, [
            'user' => $user->id,
            'hash' => sha1($user->getEmailForVerification()),
            ...($campus ? [self::CAMPUS_PARAMETER => 1] : []),
        ]));
    }

    public function emailChangePage(User $user, string $newEmail, int $expires): string
    {
        return $this->console->emailChangeConfirm($this->signedQuery(self::CHANGE_ROUTE, $expires, [
            'user' => $user->id,
            'hash' => sha1($newEmail),
        ]));
    }

    /** @param  array<string, int|string>  $parameters */
    private function signedQuery(string $route, int $expires, array $parameters): string
    {
        // A plain integer would be a number of seconds from now.
        $url = URL::temporarySignedRoute($route, CarbonImmutable::createFromTimestamp($expires), $parameters, absolute: false);

        return (string) parse_url($url, PHP_URL_QUERY);
    }
}
