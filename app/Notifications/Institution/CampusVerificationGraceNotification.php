<?php

declare(strict_types=1);

namespace App\Notifications\Institution;

use App\Notifications\Messages\SakalaMailMessage;
use App\Services\Auth\ConsoleAuthenticationRedirect;
use App\Support\Institution\CampusLimitsCopy;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Notifications\Notification;

/**
 * A verification entered its 30-day grace period, because it reached its end
 * or because the user released it (ADR-025). To the account email. When an
 * admin's profile sets the personal workspace's limits, the campus limits
 * never applied, so the email only says how long the address stays held.
 */
final class CampusVerificationGraceNotification extends Notification implements ShouldQueueAfterCommit
{
    use Queueable;

    public function __construct(
        public readonly CarbonImmutable $graceEndsAt,
        public readonly bool $released,
        /** Whether the campus profile sets the personal workspace's limits, rather than an admin's. */
        public readonly bool $campusLimits,
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): SakalaMailMessage
    {
        $lockAt = SakalaMailMessage::wib($this->graceEndsAt);
        $opening = $this->released
            ? 'Kamu melepas verifikasi email kampus di akun Sakala kamu.'
            : 'Verifikasi email kampus di akun Sakala kamu sudah berakhir.';

        $message = (new SakalaMailMessage)
            ->subject('Verifikasi email kampus di Sakala berakhir')
            ->headline('Verifikasi kampus berakhir');

        if ($this->campusLimits) {
            $message->preheader("Batas kampus masih berlaku sampai {$lockAt}.")
                ->line("{$opening} Batas \"Kampus terverifikasi\" masih berlaku sampai {$lockAt}.")
                ->line('Setelah itu, batas workspace pribadimu kembali seperti akun biasa, dan database yang tidak muat di batas itu dikunci: aplikasi tidak bisa terhubung, tetapi datanya tidak dihapus dan backup tetap berjalan. Verifikasi lagi kapan saja untuk membukanya.');
        } else {
            $message->preheader("Email kampusmu tetap tercatat di akunmu sampai {$lockAt}.")
                ->line("{$opening} Email kampus itu tetap tercatat di akunmu sampai {$lockAt}, lalu dilepas.")
                ->line(CampusLimitsCopy::UNCHANGED.' Verifikasi lagi kapan saja kalau ingin tetap memakai email kampus ini.');
        }

        return $message
            ->action('Verifikasi lagi', app(ConsoleAuthenticationRedirect::class)->campusSettings())
            ->reason('Kamu menerima email ini karena akun Sakala kamu memakai verifikasi email kampus.');
    }
}
