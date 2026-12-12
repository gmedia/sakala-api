<?php

declare(strict_types=1);

namespace App\Notifications\Account;

use App\Enums\NotificationCategory;
use App\Notifications\Messages\SakalaMailMessage;
use App\Services\Auth\ConsoleAuthenticationRedirect;
use DateTimeInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Notifications\Messages\BroadcastMessage;
use Illuminate\Notifications\Notification;

/**
 * A personal access token was created on the account (api #130), so someone
 * holding only the session cannot add a credential unnoticed. Always in-app
 * (`account_security`, whatever the preference: it is a security notice), in
 * the stored shape of UserAlertNotification; by email too while email
 * delivery is on and the address is verified. Never carries the token.
 */
final class ApiTokenCreatedNotification extends Notification implements ShouldQueueAfterCommit
{
    use Queueable;

    public const TITLE = 'Token API baru dibuat';

    public function __construct(
        public readonly string $tokenName,
        public readonly string $workspaceName,
        public readonly DateTimeInterface $expiresAt,
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        $channels = ['database', 'broadcast'];

        if (config('sakala.email_delivery_enabled') && ($notifiable->email_verified_at ?? null) !== null) {
            $channels[] = 'mail';
        }

        return $channels;
    }

    /** The copy of the design, section 5. */
    public function message(): string
    {
        return sprintf(
            'Token API baru dibuat: %s untuk workspace %s, berlaku sampai %s. Kalau bukan kamu, cabut token itu di Console lalu ganti kata sandimu.',
            $this->tokenName,
            $this->workspaceName,
            SakalaMailMessage::wib($this->expiresAt),
        );
    }

    /** The event name the console subscribes to on `users.{id}`, like UserAlertNotification. */
    public function broadcastAs(): string
    {
        return 'notification.created';
    }

    public function broadcastType(): string
    {
        return 'notification.created';
    }

    /** @return array{category: string, title: string, message: string, project_id: null, deployment_id: null, invitation_id: null, workspace_id: null} */
    public function toArray(object $notifiable): array
    {
        return [
            'category' => NotificationCategory::AccountSecurity->value,
            'title' => self::TITLE,
            'message' => $this->message(),
            'project_id' => null,
            'deployment_id' => null,
            'invitation_id' => null,
            'workspace_id' => null,
        ];
    }

    public function toBroadcast(object $notifiable): BroadcastMessage
    {
        return new BroadcastMessage($this->toArray($notifiable));
    }

    public function toMail(object $notifiable): SakalaMailMessage
    {
        return (new SakalaMailMessage)
            ->subject('Token API baru dibuat di akun Sakala kamu')
            ->preheader("Token {$this->tokenName} untuk workspace {$this->workspaceName}. Kalau bukan kamu, cabut sekarang.")
            ->headline(self::TITLE)
            ->line($this->message())
            ->action('Buka Token API', app(ConsoleAuthenticationRedirect::class)->apiTokenSettings())
            ->reason('Kamu menerima email ini karena alamat ini adalah email akun Sakala tempat token itu dibuat.');
    }
}
