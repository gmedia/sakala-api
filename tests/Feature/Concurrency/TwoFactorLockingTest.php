<?php

declare(strict_types=1);

use App\Actions\Admin\ChangeUserRoleAction;
use App\Actions\Admin\ResetUserTwoFactorAction;
use App\Actions\ApiToken\CreateApiTokenAction;
use App\Actions\ApiToken\RegenerateApiTokenAction;
use App\Actions\Auth\ChangePasswordAction;
use App\Actions\Auth\DisableTwoFactorAction;
use App\Data\ApiToken\CreateApiTokenData;
use App\Data\Auth\TwoFactorProofData;
use App\Enums\ApiTokenScope;
use App\Enums\TwoFactorMethod;
use App\Enums\UserRole;
use App\Exceptions\TwoFactor\TwoFactorCodeInvalidException;
use App\Exceptions\TwoFactor\TwoFactorNotEnabledException;
use App\Exceptions\TwoFactor\TwoFactorResetTargetIsAdminException;
use App\Models\PersonalAccessToken;
use App\Models\User;
use App\Models\UserRecoveryCode;
use App\Models\UserTwoFactor;
use App\Services\Auth\RecoveryCodes;
use App\Services\Auth\Totp;
use App\Services\Auth\TwoFactorVerifier;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

beforeEach(function (): void {
    concurrencyRequiresPostgres();

    $this->artisan('migrate:fresh');
    enableTwoFactor();
    Notification::fake();
    $this->freezeTime();
});

test('two requests with one code at once: the second waits and is refused', function (TwoFactorMethod $method): void {
    $user = User::factory()->create();
    $secret = enrolInTwoFactor($user, ['7K2QM-X9D4T']);
    $proof = new TwoFactorProofData($method, $method === TwoFactorMethod::Totp ? totpCode($secret) : '7K2QM-X9D4T');
    $verifier = app(TwoFactorVerifier::class);

    $blocked = whileTransactionHoldsLocks(
        fn () => $verifier->spend($user, $proof),
        fn () => $verifier->spend($user, $proof),
    );

    expect(lockTimeoutTable($blocked))->toBe('users')
        ->and(fn () => $verifier->spend($user, $proof))->toThrow(TwoFactorCodeInvalidException::class);
})->with(TwoFactorMethod::cases());

// Without the row lock on the account, the update itself must still let one of two through.
test('the update that spends a recovery code lets one of two sessions through', function (): void {
    $user = User::factory()->create();
    enrolInTwoFactor($user, ['7K2QM-X9D4T']);
    $codes = app(RecoveryCodes::class);
    // Both requests matched the code before either spent it.
    $first = $codes->match($user, '7K2QM-X9D4T');
    $second = $codes->match($user, '7K2QM-X9D4T');

    $blocked = whileTransactionHoldsLocks(fn () => $codes->spend($first), fn () => $codes->spend($second));

    expect($blocked->getMessage())->toContain('update "user_recovery_codes"')
        ->and($codes->spend($second))->toBeFalse()
        ->and(UserRecoveryCode::query()->unused()->count())->toBe(0);
});

test('the last used step only moves forward', function (): void {
    $user = User::factory()->create();
    $secret = enrolInTwoFactor($user);
    app(TwoFactorVerifier::class)->spend($user, new TwoFactorProofData(TwoFactorMethod::Totp, totpCode($secret, 1)));
    $step = UserTwoFactor::query()->sole()->last_used_step;

    expect(fn () => app(TwoFactorVerifier::class)->spend($user, new TwoFactorProofData(TwoFactorMethod::Totp, totpCode($secret))))
        ->toThrow(TwoFactorCodeInvalidException::class)
        ->and(UserTwoFactor::query()->sole()->last_used_step)->toBe($step)
        ->and($step)->toBe(intdiv(now()->getTimestamp(), Totp::STEP_SECONDS) + 1);
});

test('a challenge that races disabling waits for it and then finds no factor', function (): void {
    $user = User::factory()->create();
    $secret = enrolInTwoFactor($user);
    $verifier = app(TwoFactorVerifier::class);
    $proof = new TwoFactorProofData(TwoFactorMethod::Totp, totpCode($secret));

    $blocked = whileTransactionHoldsLocks(
        fn () => app(DisableTwoFactorAction::class)->handle($user),
        fn () => $verifier->spend($user, $proof),
    );

    expect(lockTimeoutTable($blocked))->toBe('users')
        ->and(fn () => $verifier->spend($user, $proof))->toThrow(TwoFactorNotEnabledException::class)
        ->and(DB::table('user_two_factor')->count())->toBe(0);
});

/** @return array<string, array{Closure}> what ends the sessions and revokes the tokens of an account */
function sessionEndingChanges(): array
{
    return [
        'disable' => [static fn (User $user) => app(DisableTwoFactorAction::class)->handle($user)],
        'admin reset' => [static fn (User $user) => app(ResetUserTwoFactorAction::class)->handle(User::query()->where('role', UserRole::Admin)->sole(), $user, 'tes')],
        'password change' => [static fn (User $user) => app(ChangePasswordAction::class)->handle(User::query()->findOrFail($user->id), 'KataSandiBaru123')],
    ];
}

test('a token request that waited for the sessions to end makes no token', function (Closure $change, bool $regenerate): void {
    adminApiAdmin();
    $user = User::factory()->create();
    enrolInTwoFactor($user);
    $tokenId = issueApiToken($user)->token->id;
    $workspaceId = (string) $user->personalWorkspace()->value('id');
    // As the guard loaded it, before the change commits.
    $authenticated = User::query()->findOrFail($user->id);
    $request = fn () => $regenerate
        ? app(RegenerateApiTokenAction::class)->handle($authenticated, $tokenId)
        : app(CreateApiTokenAction::class)->handle($authenticated, new CreateApiTokenData('ci', $workspaceId, [ApiTokenScope::ProjectsRead], 30));

    $blocked = whileTransactionHoldsLocks(fn () => $change($user), $request);

    expect(lockTimeoutTable($blocked))->toBe('users')
        ->and($request)->toThrow(AuthenticationException::class)
        ->and(PersonalAccessToken::query()->count())->toBe(0);
})->with(sessionEndingChanges())->with(['create' => false, 'regenerate' => true]);

test('ending the sessions waits for a token request that came first, and takes its token along', function (Closure $change): void {
    adminApiAdmin();
    $user = User::factory()->create();
    enrolInTwoFactor($user);
    $workspaceId = (string) $user->personalWorkspace()->value('id');

    $blocked = whileTransactionHoldsLocks(
        fn () => app(CreateApiTokenAction::class)->handle($user, new CreateApiTokenData('ci', $workspaceId, [ApiTokenScope::ProjectsRead], 30)),
        fn () => $change(User::query()->findOrFail($user->id)),
    );

    // A password change waits in its UPDATE, the others in their lock.
    expect($blocked->getMessage())->toContain('"users"')
        ->and(PersonalAccessToken::query()->count())->toBe(1);
    $change(User::query()->findOrFail($user->id));
    expect(PersonalAccessToken::query()->count())->toBe(0);
})->with(sessionEndingChanges());

test('a reset and a role change of the same account wait for each other', function (): void {
    $user = User::factory()->create();
    $admin = adminApiAdmin();
    enrolInTwoFactor($user);
    $reset = fn () => app(ResetUserTwoFactorAction::class)->handle($admin, $user, 'tes');

    $blocked = whileTransactionHoldsLocks(
        fn () => app(ChangeUserRoleAction::class)->handle($admin, $user, UserRole::Admin, 'tes'),
        $reset,
    );

    expect(lockTimeoutTable($blocked))->toBe('users')
        ->and($reset)->toThrow(TwoFactorResetTargetIsAdminException::class);
});

test('a reset waits for a change to the admin who asked for it, and is then refused', function (Closure $change, string $refusal): void {
    $admin = adminApiAdmin();
    adminApiAdmin();
    $user = User::factory()->create();
    enrolInTwoFactor($user);
    $authenticated = User::query()->findOrFail($admin->id);
    $reset = fn () => app(ResetUserTwoFactorAction::class)->handle($authenticated, $user, 'tes');

    $blocked = whileTransactionHoldsLocks(fn () => $change($admin), $reset);

    expect(lockTimeoutTable($blocked))->toBe('users')
        ->and($reset)->toThrow($refusal)
        ->and($user->hasTwoFactorEnabled())->toBeTrue();
})->with([
    'demoted' => [static fn (User $admin) => app(ChangeUserRoleAction::class)->handleFromConsole($admin, UserRole::User, 'tes'), AuthorizationException::class],
    'password changed' => [static fn (User $admin) => app(ChangePasswordAction::class)->handle($admin, 'KataSandiBaru123'), AuthenticationException::class],
]);
