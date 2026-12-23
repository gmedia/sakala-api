<?php

declare(strict_types=1);

namespace App\Actions\Admin;

use App\Actions\ApiToken\RevokeAllApiTokensAction;
use App\Enums\TwoFactorNotice;
use App\Enums\UserRole;
use App\Exceptions\TwoFactor\TwoFactorNotEnabledException;
use App\Exceptions\TwoFactor\TwoFactorResetTargetIsAdminException;
use App\Exceptions\TwoFactor\TwoFactorSelfResetException;
use App\Models\User;
use App\Models\UserTwoFactor;
use App\Notifications\Account\TwoFactorNotification;
use App\Services\Auth\RecoveryCodes;
use App\Services\Auth\SessionGeneration;
use App\Services\Auth\TwoFactorAttempts;
use App\Support\Admin\AdminAudit;
use App\Support\ApiToken\ApiTokenAudit;
use App\Support\Database\RowLock;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Support\Facades\DB;

/**
 * Removes the second factor of an account whose owner lost the device and the
 * recovery codes, from the admin API or from `artisan user:reset-two-factor`.
 * Every session and personal access token of the account ends with it, and the
 * owner is told. How to verify who is asking: docs/AUTHENTICATION.md.
 *
 * Locks the admin rows by ID and then the account, the order of
 * ChangeUserRoleAction, so neither can deadlock with the other and the roles
 * checked here cannot change before the reset commits.
 */
final class ResetUserTwoFactorAction
{
    public const string AUDIT_ACTION = 'user.two_factor_reset';

    public function __construct(
        private readonly RecoveryCodes $recoveryCodes,
        private readonly RevokeAllApiTokensAction $revokeTokens,
        private readonly TwoFactorAttempts $attempts,
    ) {}

    /**
     * @param  User  $actor  the instance the guard signed the request in with, not a re-read one
     *
     * @throws AuthenticationException when the admin's sessions ended meanwhile
     * @throws AuthorizationException when the admin lost the role meanwhile
     * @throws TwoFactorSelfResetException
     * @throws TwoFactorResetTargetIsAdminException
     * @throws TwoFactorNotEnabledException
     */
    public function handle(User $actor, User $target, string $reason): User
    {
        if ($actor->is($target)) {
            throw new TwoFactorSelfResetException;
        }

        return $this->reset($actor, $target, $reason);
    }

    /**
     * The operator on the server may reset any account, admins included: it is
     * the way back in for the only admin.
     *
     * @throws TwoFactorNotEnabledException
     */
    public function handleFromConsole(User $target, string $reason): User
    {
        return $this->reset(null, $target, $reason);
    }

    private function reset(?User $actor, User $target, string $reason): User
    {
        $account = DB::transaction(function () use ($actor, $target, $reason): User {
            $admins = User::query()
                ->where('role', UserRole::Admin)
                ->orderBy('id')
                ->lock(RowLock::NO_KEY_UPDATE)
                ->get();

            if ($actor !== null) {
                // The admin passed these checks before the locks; a demotion,
                // a password reset, or a reset of their own may have landed since.
                SessionGeneration::ensureUnchanged($actor, $admins->find($actor->id) ?? throw new AuthorizationException);
            }

            $locked = User::query()->lock(RowLock::NO_KEY_UPDATE)->findOrFail($target->id);

            if ($actor !== null && $locked->role === UserRole::Admin) {
                throw new TwoFactorResetTargetIsAdminException;
            }

            if (UserTwoFactor::query()->whereNotNull('confirmed_at')->whereKey($locked->id)->delete() === 0) {
                throw new TwoFactorNotEnabledException;
            }

            $this->recoveryCodes->forget($locked);
            SessionGeneration::advance($locked);
            $this->revokeTokens->handle($locked, ApiTokenAudit::REASON_TWO_FACTOR_RESET, $actor);

            if ($actor !== null) {
                AdminAudit::record($actor, self::AUDIT_ACTION, $locked, $reason);
            } else {
                AdminAudit::recordFromConsole(self::AUDIT_ACTION, $locked, $reason);
            }

            $locked->notify(new TwoFactorNotification(TwoFactorNotice::ResetByAdmin));

            return $locked;
        });

        // Failures against the old factor must not lock the owner out of the next one.
        $this->attempts->forget($account);

        return $account;
    }
}
