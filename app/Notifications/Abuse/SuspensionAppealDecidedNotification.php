<?php

declare(strict_types=1);

namespace App\Notifications\Abuse;

use App\Notifications\Messages\SakalaMailMessage;
use App\Services\Auth\ConsoleAuthenticationRedirect;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Notifications\Notification;

/** The email copy of an appeal's outcome; the in-app one goes through UserNotifier. */
final class SuspensionAppealDecidedNotification extends Notification implements ShouldQueueAfterCommit
{
    use Queueable;

    public function __construct(
        public readonly string $projectId,
        public readonly string $projectName,
        public readonly bool $lifted,
        public readonly string $message,
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): SakalaMailMessage
    {
        $mail = new SakalaMailMessage;

        if (is_string($name = data_get($notifiable, 'name')) && $name !== '') {
            $mail->greeting("Halo {$name},");
        }

        $mail
            ->subject($this->lifted ? "Banding diterima: proyek {$this->projectName} di Sakala dibuka kembali" : "Banding ditolak: proyek {$this->projectName} di Sakala tetap ditangguhkan")
            ->preheader('Admin Sakala sudah meninjau banding untuk proyek ini.')
            ->headline($this->lifted ? "Proyek {$this->projectName} dibuka kembali" : "Proyek {$this->projectName} tetap ditangguhkan")
            ->line($this->lifted
                ? "Admin Sakala sudah meninjau banding untuk proyek {$this->projectName} dan membuka penangguhannya. Buka proyeknya di Console untuk melihat apakah perlu di-deploy ulang."
                : "Admin Sakala sudah meninjau banding untuk proyek {$this->projectName} dan memutuskan penangguhannya tetap berlaku.")
            ->line("Pesan dari admin: {$this->message}");

        if (! $this->lifted) {
            $mail->lineWithAddress('Kalau ada informasi baru, balas lewat email ke :address dari email akunmu dan sebutkan nama proyeknya.', (string) config('sakala.contact.abuse_email'));
        }

        return $mail
            ->action('Buka proyek', app(ConsoleAuthenticationRedirect::class)->project($this->projectId))
            ->reason("Kamu menerima email ini karena kamu ikut mengelola proyek {$this->projectName} di Sakala. Hasil banding selalu dikirim, apa pun pengaturan notifikasimu.");
    }
}
