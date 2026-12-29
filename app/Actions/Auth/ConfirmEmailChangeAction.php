<?php

declare(strict_types=1);

namespace App\Actions\Auth;

use App\Enums\NotificationCategory;
use App\Models\User;
use App\Notifications\Auth\EmailChangeNoticeNotification;
use App\Services\Notification\UserNotifier;
use App\Support\User\AccountAudit;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

final class ConfirmEmailChangeAction
{
    public function __construct(
        private readonly UserNotifier $notifier,
    ) {}

    /**
     * Applies the pending email when the link matches it; the caller has
     * checked its signature. A newer
     * request replaces `pending_email`, which is what kills older links; a
     * used link finds nothing pending and also fails.
     */
    public function handle(int $userId, string $hash): bool
    {
        try {
            $applied = DB::transaction(function () use ($userId, $hash): ?array {
                $user = User::query()->lockForUpdate()->find($userId);

                if (! $user instanceof User
                    || $user->pending_email === null
                    || ! hash_equals(sha1($user->pending_email), $hash)) {
                    return null;
                }

                $oldEmail = $user->email;
                $newEmail = $user->pending_email;

                $user->forceFill([
                    'email' => $newEmail,
                    'email_verified_at' => now(),
                    'pending_email' => null,
                ])->save();
                AccountAudit::record($user, AccountAudit::EMAIL_CHANGED);

                Notification::route('mail', $oldEmail)->notify(new EmailChangeNoticeNotification(
                    name: $user->name,
                    newEmail: $newEmail,
                    applied: true,
                ));

                $this->notifier->send(
                    $user,
                    NotificationCategory::AccountSecurity,
                    'Email diganti',
                    "Email akun Sakala kamu sekarang {$newEmail}. Kalau ini bukan kamu, segera hubungi admin Sakala.",
                );

                return ['email' => $newEmail];
            });
        } catch (UniqueConstraintViolationException) {
            // Another account took the address after the link was sent.
            return false;
        }

        return $applied !== null;
    }

    /** Whether the change this link is about is in place already, so a repeated click is not an error. */
    public function applied(int $userId, string $hash): bool
    {
        $user = User::query()->find($userId);

        return $user !== null && $user->email_verified_at !== null && hash_equals(sha1($user->email), $hash);
    }
}
