<?php

declare(strict_types=1);

namespace App\Notifications\Institution;

use App\Notifications\Messages\SakalaMailMessage;
use App\Services\Institution\CampusVerificationPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Notifications\Notification;

/**
 * The 6-digit code, sent to the campus address (ADR-025). The text is fixed:
 * no name, username, or anything else a user typed, so the feature cannot
 * carry someone's words to campus inboxes. No link, so a link scanner cannot
 * confirm anything.
 */
final class CampusVerificationCodeNotification extends Notification implements ShouldQueueAfterCommit
{
    use Queueable;

    public function __construct(
        public readonly string $code,
        public readonly CarbonImmutable $expiresAt,
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): SakalaMailMessage
    {
        $minutes = CampusVerificationPolicy::CODE_TTL_MINUTES;

        return (new SakalaMailMessage)
            ->subject("Kode verifikasi kampus Sakala: {$this->code}")
            ->preheader("Ketik kode ini di Sakala dalam {$minutes} menit.")
            ->headline('Kode verifikasi email kampus')
            ->line('Ketik kode ini di halaman Pengaturan, tab Kampus, di Sakala:')
            ->line("**{$this->code}**")
            ->line("Kode berlaku {$minutes} menit, sampai ".SakalaMailMessage::wib($this->expiresAt).'. Jangan berikan kode ini kepada siapa pun.')
            ->line('Kalau bukan kamu yang meminta, abaikan email ini. Tanpa kode ini, alamatmu tidak bisa dipakai.')
            ->reason('Kamu menerima email ini karena alamat ini dimasukkan untuk verifikasi email kampus di Sakala.');
    }
}
