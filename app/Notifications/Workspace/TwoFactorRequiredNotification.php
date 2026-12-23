<?php

declare(strict_types=1);

namespace App\Notifications\Workspace;

use App\Enums\NotificationCategory;
use App\Notifications\Messages\SakalaMailMessage;
use App\Services\Auth\ConsoleAuthenticationRedirect;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Notifications\Messages\BroadcastMessage;
use Illuminate\Notifications\Notification;

/**
 * A team started to require two-factor authentication. Always in-app, whatever
 * the preference, in the stored shape of UserAlertNotification: a member
 * without it has just lost access. By email only to them, while email delivery
 * is on and the address is verified.
 */
final class TwoFactorRequiredNotification extends Notification implements ShouldQueueAfterCommit
{
    use Queueable;

    public function __construct(
        public readonly string $workspaceId,
        public readonly string $workspaceName,
        public readonly string $ownerName,
        public readonly bool $mustEnrol,
        public readonly bool $byEmail,
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        $channels = ['database', 'broadcast'];

        if ($this->byEmail && config('sakala.email_delivery_enabled') && ($notifiable->email_verified_at ?? null) !== null) {
            $channels[] = 'mail';
        }

        return $channels;
    }

    public function title(): string
    {
        return $this->mustEnrol ? 'Aktifkan verifikasi dua langkah' : 'Tim mewajibkan verifikasi dua langkah';
    }

    public function message(): string
    {
        $what = "{$this->ownerName} mewajibkan verifikasi dua langkah untuk semua anggota {$this->workspaceName}.";

        return $this->mustEnrol
            ? "{$what} Akunmu belum memakainya, jadi tim itu dan token API-mu di sana tidak bisa dipakai dulu. Aktifkan di pengaturan akun, dan aksesmu langsung kembali. Aplikasi yang sedang berjalan tidak terganggu."
            : "{$what} Akunmu sudah memakainya, jadi tidak ada yang perlu kamu lakukan.";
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

    /** @return array{category: string, title: string, message: string, project_id: null, deployment_id: null, invitation_id: null, workspace_id: string} */
    public function toArray(object $notifiable): array
    {
        return [
            'category' => NotificationCategory::Workspace->value,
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
        return (new SakalaMailMessage)
            ->subject("Aktifkan verifikasi dua langkah untuk membuka {$this->workspaceName} di Sakala")
            ->preheader('Aksesmu ke tim ini kembali begitu verifikasi dua langkah aktif.')
            ->headline($this->title())
            ->line($this->message())
            ->action('Buka keamanan akun', app(ConsoleAuthenticationRedirect::class)->accountSettings())
            ->reason("Kamu menerima email ini karena kamu anggota workspace {$this->workspaceName} di Sakala.");
    }
}
