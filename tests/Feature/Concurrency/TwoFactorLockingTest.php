<?php

declare(strict_types=1);

use App\Actions\Auth\DisableTwoFactorAction;
use App\Data\Auth\TwoFactorProofData;
use App\Enums\TwoFactorMethod;
use App\Exceptions\TwoFactor\TwoFactorCodeInvalidException;
use App\Exceptions\TwoFactor\TwoFactorNotEnabledException;
use App\Models\User;
use App\Models\UserRecoveryCode;
use App\Models\UserTwoFactor;
use App\Services\Auth\RecoveryCodes;
use App\Services\Auth\Totp;
use App\Services\Auth\TwoFactorVerifier;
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
