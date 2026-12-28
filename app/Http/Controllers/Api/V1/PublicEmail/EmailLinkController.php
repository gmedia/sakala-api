<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\PublicEmail;

use App\Actions\Auth\ConfirmEmailChangeAction;
use App\Actions\Auth\ConfirmEmailVerificationAction;
use App\Exceptions\Auth\EmailLinkInvalidException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Auth\ConfirmEmailLinkRequest;
use App\Http\Resources\Api\V1\Auth\ConfirmedEmailChangeResource;
use App\Http\Resources\Api\V1\Auth\ConfirmedEmailVerificationResource;
use Dedoc\Scramble\Attributes\QueryParameter;

/** The buttons of the Console pages an emailed link leads to (EmailLinkConfirmation). */
final class EmailLinkController extends Controller
{
    /**
     * Verify the login email, for the button on the Console's `/verify-email`.
     *
     * Send the query string of that page unchanged, without a body: order and encoding are signed. No session is
     * needed and none is made. Sending it again answers the same while the link is valid.
     *
     * @unauthenticated
     *
     * @throws EmailLinkInvalidException
     */
    #[QueryParameter('user', 'The account the link was sent to.', required: true, type: 'int')]
    #[QueryParameter('hash', 'SHA-1 of the address the link was sent to.', required: true, type: 'string')]
    #[QueryParameter('campus', '`1` when the button also verifies the address as campus email, so the page has to say so. Absent otherwise.', required: false, type: "'1'")]
    #[QueryParameter('expires', 'When the link expires, in Unix seconds.', required: true, type: 'int')]
    #[QueryParameter('signature', 'HMAC of the query.', required: true, type: 'string')]
    public function verify(ConfirmEmailLinkRequest $request, ConfirmEmailVerificationAction $action): ConfirmedEmailVerificationResource
    {
        return new ConfirmedEmailVerificationResource(
            $action->handle($request->userId(), $request->emailHash(), $request->campusAnnounced()),
        );
    }

    /**
     * Apply a requested email change, for the button on the Console's `/confirm-email-change`.
     *
     * Send the query string of that page unchanged, without a body: order and encoding are signed. No session is
     * needed and none is made. Sending it again answers the same while the link is valid.
     *
     * @unauthenticated
     *
     * @throws EmailLinkInvalidException
     */
    #[QueryParameter('user', 'The account that asked for the change.', required: true, type: 'int')]
    #[QueryParameter('hash', 'SHA-1 of the new address.', required: true, type: 'string')]
    #[QueryParameter('expires', 'When the link expires, in Unix seconds.', required: true, type: 'int')]
    #[QueryParameter('signature', 'HMAC of the query.', required: true, type: 'string')]
    public function change(ConfirmEmailLinkRequest $request, ConfirmEmailChangeAction $action): ConfirmedEmailChangeResource
    {
        if (! $action->handle($request->userId(), $request->emailHash())
            && ! $action->applied($request->userId(), $request->emailHash())) {
            throw new EmailLinkInvalidException;
        }

        return new ConfirmedEmailChangeResource;
    }
}
