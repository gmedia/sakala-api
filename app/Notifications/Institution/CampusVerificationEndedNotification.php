<?php

declare(strict_types=1);

namespace App\Notifications\Institution;

use App\Notifications\Messages\SakalaMailMessage;
use App\Services\Auth\ConsoleAuthenticationRedirect;
use App\Support\Institution\CampusLimitsCopy;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Notifications\Notification;

/**
 * A verification ended: the grace period ran out, or an admin revoked it
 * (ADR-025). When the campus profile set the personal workspace's limits it
 * is released, and the database quota sweep locks the databases that no
 * longer fit within a minute. When an admin's profile sets them, nothing
 * about the limits changes, and the email says so. To the account email.
 */
final class CampusVerificationEndedNotification extends Notification implements ShouldQueueAfterCommit
{
    use Queueable;

    public function __construct(
        /** Whether the campus profile was detached from the personal workspace. */
        public readonly bool $profileReleased,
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
        $revoked = $this->revokedReason !== null;
        $message = new SakalaMailMessage;

        if ($this->databasesLocked) {
            $message->subject('Batas kampus di Sakala dilepas, database dikunci')
                ->preheader('Datanya tidak dihapus. Verifikasi email kampus lagi untuk membukanya.')
                ->headline('Database di workspace pribadimu dikunci');
        } elseif ($this->profileReleased) {
            $message->subject('Batas kampus di Sakala dilepas')
                ->preheader('Workspace pribadimu kembali memakai batas akun biasa.')
                ->headline('Batas kampus dilepas');
        } else {
            $message->subject($revoked ? 'Verifikasi email kampus di Sakala dicabut' : 'Verifikasi email kampus di Sakala berakhir')
                ->preheader(CampusLimitsCopy::UNCHANGED)
                ->headline($revoked ? 'Verifikasi kampus dicabut' : 'Verifikasi kampus berakhir');
        }

        $released = $this->profileReleased ? ', jadi batas "Kampus terverifikasi" dilepas.' : '.';

        if ($this->revokedReason === null) {
            $message->line("Masa tenggang verifikasi email kampus di akun Sakala kamu sudah habis{$released}");
        } else {
            $message->line("Admin Sakala mencabut verifikasi email kampus di akun kamu{$released}")
                ->line(CampusLimitsCopy::revokedReason($this->revokedReason));
        }

        $message->line(match (true) {
            $this->databasesLocked => 'Database di workspace pribadimu dikunci karena tidak muat di batas akun biasa: aplikasi tidak bisa terhubung, tetapi datanya tidak dihapus dan backup tetap berjalan. Kunci terbuka sendiri setelah kamu verifikasi email kampus lagi.',
            $this->profileReleased => 'Workspace pribadimu kembali memakai batas akun biasa. Verifikasi email kampus lagi kapan saja untuk memakai batas kampus.',
            default => CampusLimitsCopy::UNCHANGED,
        });

        return $message
            ->action('Buka pengaturan kampus', app(ConsoleAuthenticationRedirect::class)->campusSettings())
            ->reason('Kamu menerima email ini karena akun Sakala kamu memakai verifikasi email kampus.');
    }
}
