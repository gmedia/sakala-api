<?php

declare(strict_types=1);

namespace App\Notifications\Database;

use App\Enums\DatabaseExportNotice;
use App\Enums\NotificationCategory;
use App\Notifications\Messages\SakalaMailMessage;
use App\Services\Auth\ConsoleAuthenticationRedirect;
use DateTimeInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Notifications\Messages\BroadcastMessage;
use Illuminate\Notifications\Notification;

/**
 * A file with the contents of a database was asked for, or first downloaded.
 * Always in-app, whatever the preference, in the stored shape of
 * UserAlertNotification; by email too while email delivery is on and the
 * address is verified. Leads to the database's page in the Console and never
 * carries the download link or the name of the file.
 */
final class DatabaseExportNotification extends Notification implements ShouldQueueAfterCommit
{
    use Queueable;

    public function __construct(
        public readonly DatabaseExportNotice $notice,
        public readonly string $databaseId,
        public readonly string $databaseName,
        public readonly string $workspaceId,
        public readonly string $workspaceName,
        public readonly string $actorName,
        public readonly DateTimeInterface $happenedAt,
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

    public function title(): string
    {
        return match ($this->notice) {
            DatabaseExportNotice::Requested => 'Isi database diminta untuk diunduh',
            DatabaseExportNotice::LinkIssued => 'Tautan isi database diambil',
        };
    }

    public function message(): string
    {
        $when = SakalaMailMessage::wib($this->happenedAt);

        return match ($this->notice) {
            DatabaseExportNotice::Requested => "{$this->actorName} meminta berkas berisi seluruh isi database {$this->databaseName} di workspace {$this->workspaceName} pada {$when}. {$this->advice()}",
            DatabaseExportNotice::LinkIssued => "{$this->actorName} mengambil tautan unduhan berkas berisi seluruh isi database {$this->databaseName} di workspace {$this->workspaceName} pada {$when}. {$this->advice()}",
        };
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
            ->subject(match ($this->notice) {
                DatabaseExportNotice::Requested => "{$this->actorName} meminta isi database {$this->databaseName} di Sakala",
                DatabaseExportNotice::LinkIssued => "{$this->actorName} mengambil tautan isi database {$this->databaseName} di Sakala",
            })
            ->preheader('Kalau ini bukan kamu atau rekanmu, hapus berkasnya di Console lalu amankan akun itu.')
            ->headline($this->title())
            ->line($this->message())
            ->action('Buka halaman database', app(ConsoleAuthenticationRedirect::class)->database($this->databaseId, $this->workspaceId))
            ->reason("Kamu menerima email ini karena kamu pemilik workspace {$this->workspaceName} di Sakala.");
    }

    private function advice(): string
    {
        return 'Kalau kamu tidak mengenali permintaan ini, hapus berkasnya di halaman database, lalu ganti kata sandi akun yang dipakai.';
    }
}
