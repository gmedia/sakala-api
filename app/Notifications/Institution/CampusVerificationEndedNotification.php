<?php

declare(strict_types=1);

namespace App\Notifications\Institution;

use App\Notifications\Messages\SakalaMailMessage;
use App\Services\Auth\ConsoleAuthenticationRedirect;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Notifications\Notification;

/**
 * The campus profile was released: the grace period ended, or an admin
 * revoked the verification (ADR-025). The database quota sweep locks the
 * personal workspace's databases within a minute. To the account email.
 */
final class CampusVerificationEndedNotification extends Notification implements ShouldQueueAfterCommit
{
    use Queueable;

    public function __construct(
        /** Whether the personal workspace's databases no longer fit the limits without the campus profile. */
        public readonly bool $databasesLocked,
        public readonly ?string $revokedReason = null,
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): SakalaMailMessage
    {
        $message = (new SakalaMailMessage)
            ->subject($this->databasesLocked ? 'Batas kampus di Sakala dilepas, database dikunci' : 'Batas kampus di Sakala dilepas')
            ->preheader($this->databasesLocked ? 'Datanya tidak dihapus. Verifikasi email kampus lagi untuk membukanya.' : 'Workspace pribadimu kembali memakai batas akun biasa.')
            ->headline($this->databasesLocked ? 'Database di workspace pribadimu dikunci' : 'Batas kampus dilepas');

        if ($this->revokedReason === null) {
            $message->line('Masa tenggang verifikasi email kampus di akun Sakala kamu sudah habis, jadi batas "Kampus terverifikasi" dilepas.');
        } else {
            $message->line('Admin Sakala mencabut verifikasi email kampus di akun kamu, jadi batas "Kampus terverifikasi" dilepas.')
                ->line("Alasan dari admin: {$this->revokedReason}");
        }

        $message->line($this->databasesLocked
            ? 'Database di workspace pribadimu dikunci karena tidak muat di batas akun biasa: aplikasi tidak bisa terhubung, tetapi datanya tidak dihapus dan backup tetap berjalan. Kunci terbuka sendiri setelah kamu verifikasi email kampus lagi.'
            : 'Workspace pribadimu kembali memakai batas akun biasa. Verifikasi email kampus lagi kapan saja untuk memakai batas kampus.');

        return $message
            ->action('Buka pengaturan kampus', app(ConsoleAuthenticationRedirect::class)->campusSettings())
            ->reason('Kamu menerima email ini karena akun Sakala kamu memakai verifikasi email kampus.');
    }
}
