<?php

declare(strict_types=1);

namespace App\Notifications\Institution;

use App\Data\Institution\CampusOfferData;
use App\Models\CampusInvitation;
use App\Models\User;
use App\Notifications\Messages\SakalaMailMessage;
use App\Services\Auth\ConsoleAuthenticationRedirect;
use App\Services\Institution\CampusInvitationRules;
use App\Services\Institution\CampusLoginEmailOffer;
use App\Services\Institution\CampusVerificationPolicy;
use App\Support\Institution\CampusLimitsCopy;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Notifications\Notification;

/**
 * Tells an account whose login email is a campus address that campus
 * verification exists (ADR-025). Sent once per account by
 * `institutions:invite-campus-accounts`; it turns nothing on.
 */
final class CampusInvitationNotification extends Notification implements ShouldQueueAfterCommit
{
    use Queueable;

    /** One attempt. A later `queue:retry` sends nothing either, because the sending was claimed (markSent). */
    public int $tries = 1;

    /** An account deleted before its turn is simply skipped. */
    public bool $deleteWhenMissingModels = true;

    public function __construct(
        public readonly CampusOfferData $offer,
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    /** Objections, claims, and changes since the email was queued still count. Saying yes claims the one sending. */
    public function shouldSend(object $notifiable, string $channel): bool
    {
        if (! $notifiable instanceof User) {
            return false;
        }

        if (app(CampusInvitationRules::class)->eligible($notifiable) && app(CampusLoginEmailOffer::class)->current() !== null) {
            return CampusInvitation::markSent($notifiable->id);
        }

        CampusInvitation::forgetUnsent($notifiable->id);

        return false;
    }

    public function toMail(object $notifiable): SakalaMailMessage
    {
        $databases = CampusLimitsCopy::databases($this->offer);
        $message = new SakalaMailMessage;

        if (is_string($name = data_get($notifiable, 'name')) && $name !== '') {
            $message->greeting("Halo {$name},");
        }

        return $message
            ->subject('Email kampusmu bisa membuka database di Sakala')
            ->preheader("Verifikasi kampus memberi workspace pribadimu {$databases}.")
            ->headline('Verifikasi kampus untuk akunmu')
            ->line("Email akun Sakala kamu adalah alamat kampus. Kalau kamu memakai verifikasi kampus, workspace pribadimu mendapat {$databases}.")
            ->line('Caranya: buka Pengaturan, tab Kampus, kirim kode ke alamat ini, lalu ketik kodenya di sana. Verifikasi berlaku '.CampusVerificationPolicy::VALIDITY_MONTHS.' bulan dan bisa kamu lepas kapan saja.')
            ->action('Buka verifikasi kampus', app(ConsoleAuthenticationRedirect::class)->campusSettings())
            ->line('Email ini tidak menyalakan apa pun. Kalau kamu abaikan, akunmu tetap seperti sekarang. Ajakan ini hanya dikirim sekali.')
            ->lineWithAddress('Kalau ada pertanyaan atau keberatan tentang ajakan ini, kirim email ke :address.', (string) config('sakala.contact.privacy_email'))
            ->reason('Kamu menerima email ini karena email akun Sakala kamu adalah alamat kampus dan akunmu belum pernah memakai verifikasi kampus.');
    }
}
