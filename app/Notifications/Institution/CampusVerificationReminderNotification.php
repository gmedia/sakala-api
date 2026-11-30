<?php

declare(strict_types=1);

namespace App\Notifications\Institution;

use App\Notifications\Messages\SakalaMailMessage;
use App\Services\Auth\ConsoleAuthenticationRedirect;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Notifications\Notification;

/** 30 and 7 days before a verification ends, to the account email and the campus address (ADR-025). */
final class CampusVerificationReminderNotification extends Notification implements ShouldQueueAfterCommit
{
    use Queueable;

    public function __construct(
        public readonly CarbonImmutable $verifiedUntil,
        public readonly CarbonImmutable $graceEndsAt,
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): SakalaMailMessage
    {
        $until = SakalaMailMessage::wib($this->verifiedUntil);

        return (new SakalaMailMessage)
            ->subject('Verifikasi email kampus di Sakala segera berakhir')
            ->preheader("Verifikasi ulang sebelum {$until} supaya database kamu tetap bisa dipakai.")
            ->headline('Verifikasi kampus segera berakhir')
            ->line("Verifikasi email kampus di akun Sakala kamu berlaku sampai {$until}. Verifikasi ulang dengan kode baru supaya batas \"Kampus terverifikasi\" tetap berlaku 12 bulan lagi.")
            ->line('Kalau tidak diverifikasi ulang, batasnya masih berlaku 30 hari setelah itu. Sesudah '.SakalaMailMessage::wib($this->graceEndsAt).', batas workspace pribadimu kembali seperti akun biasa, dan database yang tidak muat di batas itu dikunci. Datanya tidak dihapus, dan kunci terbuka lagi setelah kamu verifikasi ulang.')
            ->action('Verifikasi ulang', app(ConsoleAuthenticationRedirect::class)->campusSettings())
            ->reason('Kamu menerima email ini karena akun Sakala kamu memakai verifikasi email kampus.');
    }
}
