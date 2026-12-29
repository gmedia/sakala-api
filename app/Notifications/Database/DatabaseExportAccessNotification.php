<?php

declare(strict_types=1);

namespace App\Notifications\Database;

use App\Enums\NotificationCategory;
use App\Models\User;
use App\Models\Workspace;
use App\Notifications\Messages\SakalaMailMessage;
use App\Services\Auth\ConsoleAuthenticationRedirect;
use DateTimeInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Notifications\Messages\BroadcastMessage;
use Illuminate\Notifications\Notification;

/**
 * Someone will be able to export databases a day from now: an account became
 * an owner, or got its first password (DatabaseExportEligibility::accountRefusal()).
 * The wait is only worth something when the people it protects hear about it,
 * so this ignores preferences like DatabaseExportNotification and goes by
 * email too.
 */
final class DatabaseExportAccessNotification extends Notification implements ShouldQueueAfterCommit
{
    use Queueable;

    /** Without a workspace it is about the first password of the account it is sent to. */
    private function __construct(
        public readonly DateTimeInterface $happenedAt,
        public readonly ?string $ownerName = null,
        public readonly ?string $workspaceId = null,
        public readonly ?string $workspaceName = null,
    ) {}

    public static function newOwner(User $owner, Workspace $workspace, DateTimeInterface $at): self
    {
        return new self($at, $owner->name, $workspace->id, $workspace->name);
    }

    public static function firstPassword(DateTimeInterface $at): self
    {
        return new self($at);
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        $channels = ['database', 'broadcast'];

        if (config('sakala.email_delivery_enabled') && ($notifiable->email_verified_at ?? null) !== null) {
            $channels[] = 'mail';
        }

        return $channels;
    }

    public function title(): string
    {
        return $this->workspaceId === null ? 'Kata sandi pertama dibuat' : 'Ada pemilik workspace baru';
    }

    public function message(): string
    {
        $when = SakalaMailMessage::wib($this->happenedAt);

        return $this->workspaceId === null
            ? "Akun Sakala kamu mendapat kata sandi pertamanya pada {$when}. Mulai sekarang akunmu juga bisa dibuka dengan email dan kata sandi itu. Kalau ini bukan kamu, segera reset kata sandi."
            : "{$this->ownerName} menjadi pemilik workspace {$this->workspaceName} pada {$when}. Mulai 24 jam setelahnya, akun itu bisa mengunduh seluruh isi database di workspace ini. Kalau kamu tidak mengenalinya, turunkan perannya di pengaturan workspace, lalu ganti kata sandi akunmu.";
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

    /** @return array{category: string, title: string, message: string, project_id: null, deployment_id: null, invitation_id: null, workspace_id: string|null} */
    public function toArray(object $notifiable): array
    {
        return [
            'category' => ($this->workspaceId === null ? NotificationCategory::AccountSecurity : NotificationCategory::Workspace)->value,
            'title' => $this->title(),
            'message' => $this->message(),
            'project_id' => null,
            'deployment_id' => null,
            'invitation_id' => null,
            'workspace_id' => $this->workspaceId,
        ];
    }

    public function toBroadcast(object $notifiable): BroadcastMessage
    {
        return new BroadcastMessage($this->toArray($notifiable));
    }

    public function toMail(object $notifiable): SakalaMailMessage
    {
        $redirect = app(ConsoleAuthenticationRedirect::class);
        $mail = (new SakalaMailMessage)
            ->subject($this->workspaceId === null
                ? 'Kata sandi pertama dibuat di akun Sakala kamu'
                : "{$this->ownerName} menjadi pemilik workspace {$this->workspaceName} di Sakala")
            ->preheader($this->workspaceId === null
                ? 'Kalau ini bukan kamu, reset kata sandi sekarang.'
                : 'Kalau kamu tidak mengenalinya, turunkan perannya sekarang.')
            ->headline($this->title())
            ->line($this->message());

        return $this->workspaceId === null
            ? $mail->action('Reset kata sandi', $redirect->forgotPassword())
                ->reason('Kamu menerima email ini karena alamat ini adalah email akun Sakala tersebut.')
            : $mail->action('Buka workspace', $redirect->workspace($this->workspaceId))
                ->reason("Kamu menerima email ini karena kamu pemilik workspace {$this->workspaceName} di Sakala.");
    }
}
