<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Actions\Auth\OpenEmailLinkAction;
use App\Http\Controllers\Controller;
use App\Services\Auth\ConsoleAuthenticationRedirect;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\RedirectResponse;

final class ConfirmEmailChangeController extends Controller
{
    public function __invoke(
        Request $request,
        string $user,
        string $hash,
        OpenEmailLinkAction $action,
        ConsoleAuthenticationRedirect $redirect,
    ): RedirectResponse {
        return redirect()->away(
            $request->hasValidSignature()
                ? $action->emailChange((int) $user, $hash, $request->integer('expires'))
                : $redirect->emailChangeError(),
        );
    }
}
