<?php

declare(strict_types=1);

use App\Enums\WorkspaceRole;
use App\Models\User;
use App\Models\UserRecoveryCode;
use App\Models\UserTwoFactor;
use App\Models\Workspace;
use App\Services\Auth\RecoveryCodes;
use App\Services\Auth\Totp;
use Illuminate\Support\Facades\DB;
use PragmaRX\Google2FA\Google2FA;
use Tests\Support\ConsoleBrowser;
use Tests\TestCase;

/** Turns enrolment on (SAKALA_TWO_FACTOR_ENABLED). */
function enableTwoFactor(): void
{
    config()->set('sakala.two_factor.enabled', true);
}

/**
 * An account that already enrolled, without going through the endpoints.
 *
 * @param  list<string>  $recoveryCodes
 * @return string the secret
 */
function enrolInTwoFactor(User $user, array $recoveryCodes = []): string
{
    $secret = app(Totp::class)->generateSecret();

    UserTwoFactor::query()->create([
        'user_id' => $user->id,
        'secret' => $secret,
        'confirmed_at' => now(),
        'recovery_codes_generated_at' => now(),
    ]);

    foreach (app(RecoveryCodes::class)->hash($recoveryCodes) as $hash) {
        UserRecoveryCode::query()->create(['user_id' => $user->id, 'code_hash' => $hash]);
    }

    return $secret;
}

/** What the authenticator app shows, `$steps` periods of 30 seconds from now. */
function totpCode(string $secret, int $steps = 0): string
{
    return app(Google2FA::class)->oathTotp($secret, intdiv(now()->getTimestamp(), Totp::STEP_SECONDS) + $steps);
}

/** A code that is wrong for every step the window accepts. */
function wrongTotpCode(string $secret): string
{
    $right = array_map(static fn (int $steps): string => totpCode($secret, $steps), [-1, 0, 1]);

    foreach (['000000', '111111', '222222', '333333'] as $candidate) {
        if (! in_array($candidate, $right, true)) {
            return $candidate;
        }
    }

    throw new LogicException('Three codes cannot match four candidates.');
}

/**
 * Runs `$change` once, right before the next database transaction opens: what
 * another request commits after this one was authenticated and before it
 * holds its lock.
 */
function beforeNextTransaction(Closure $change): void
{
    $done = false;

    DB::connection()->beforeStartingTransaction(static function () use (&$done, $change): void {
        if (! $done) {
            $done = true;
            $change();
        }
    });
}

function consoleBrowser(): ConsoleBrowser
{
    /** @var TestCase $test */
    $test = test()->target ?? test();

    return new ConsoleBrowser($test);
}

/**
 * A team that requires two-factor authentication, owned by an account that has
 * it on; the flag is on too.
 *
 * @param  array<int, array{0: User, 1: WorkspaceRole}>  $members
 */
function requiringTeam(User $owner, array $members = [], array $attributes = []): Workspace
{
    enableTwoFactor();

    if (! $owner->hasTwoFactorEnabled()) {
        enrolInTwoFactor($owner);
    }

    $team = teamWorkspace($owner, $members, $attributes);
    requireTwoFactorOf($team);

    return $team;
}

/** Turns the requirement on without going through the endpoint. */
function requireTwoFactorOf(Workspace $workspace): void
{
    $workspace->forceFill(['two_factor_required_at' => now()])->save();
}
