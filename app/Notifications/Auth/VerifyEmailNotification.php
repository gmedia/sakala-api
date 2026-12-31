<?php

declare(strict_types=1);

namespace App\Notifications\Auth;

use App\Models\User;
use App\Notifications\Messages\SakalaMailMessage;
use App\Services\Institution\CampusLoginEmailOffer;
use App\Services\Institution\CampusSignupVerification;
use App\Support\Institution\CampusLimitsCopy;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\URL;
use Throwable;

final class VerifyEmailNotification extends VerifyEmail implements ShouldQueueAfterCommit
{
    use Queueable;

    /** Set while the mail is built, so the text states the expiry the link carries. */
    private ?Carbon $expiresAt = null;

    protected function verificationUrl($notifiable): string
    {
        return URL::temporarySignedRoute(
            'verification.verify',
            $this->expiresAt ?? now()->addMinutes($this->expirationMinutes()),
            [
                'user' => $notifiable->getKey(),
                'hash' => sha1($notifiable->getEmailForVerification()),
            ],
        );
    }

    public function toMail($notifiable): SakalaMailMessage
    {
        $minutes = $this->expirationMinutes();
        $this->expiresAt = now()->addMinutes($minutes);
        $until = SakalaMailMessage::wib($this->expiresAt);

        $campus = $this->campusSentence($notifiable);

        return (new SakalaMailMessage)
            ->subject('Verifikasi email akun Sakala kamu')
            ->preheader("Klik tautannya sebelum {$until} supaya akunmu bisa dipakai masuk.")
            ->headline('Verifikasi email kamu')
            ->greeting("Halo {$notifiable->name},")
            ->line('Klik tombol di bawah untuk memverifikasi email ini. Setelah itu kamu bisa masuk ke Sakala.')
            ->action('Verifikasi email', $this->verificationUrl($notifiable))
            ->line("Tautan ini berlaku {$minutes} menit, sampai {$until}. Kalau sudah lewat, minta tautan baru dari halaman login.")
            ->when($campus !== null, fn (SakalaMailMessage $mail): SakalaMailMessage => $mail->line((string) $campus))
            ->line('Kalau kamu tidak merasa mendaftar di Sakala, abaikan email ini.')
            ->reason('Kamu menerima email ini karena alamat ini dipakai untuk mendaftar di Sakala.');
    }

    /** For a campus address while campus verification can be started (ADR-025). An extra: when it cannot be looked up, the email goes out without it. */
    private function campusSentence(mixed $notifiable): ?string
    {
        if (! $notifiable instanceof User) {
            return null;
        }

        $signup = app(CampusSignupVerification::class)->offerFor($notifiable);

        if ($signup !== null) {
            return 'Karena ini alamat kampus, tombol di halaman yang terbuka juga menyalakan verifikasi kampus, yang memberi workspace pribadimu '.CampusLimitsCopy::databases($signup).' dan bisa kamu lepas kapan saja di Pengaturan, tab Kampus.';
        }

        try {
            $offer = app(CampusLoginEmailOffer::class)->forNewAccount($notifiable);
        } catch (Throwable $exception) {
            report($exception);

            return null;
        }

        return $offer === null
            ? null
            : 'Karena ini alamat kampus, setelah masuk kamu juga bisa memakai verifikasi kampus di Pengaturan, tab Kampus, supaya workspace pribadimu mendapat '.CampusLimitsCopy::databases($offer).'.';
    }

    private function expirationMinutes(): int
    {
        return (int) config('auth.verification.expire', 60);
    }
}
