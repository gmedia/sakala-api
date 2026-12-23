<?php

declare(strict_types=1);

namespace App\Notifications\Abuse;

use App\Enums\AbuseReportCategory;
use App\Notifications\Messages\SakalaMailMessage;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Notifications\Notification;

/**
 * Tells someone who left an address that their report arrived. Anyone can
 * type any address in the form, so nothing they typed is in here: not the
 * name, the reported address, or the description. Nor whether the address
 * belongs to a project. Encrypted in the queue, because the payload holds
 * the reporter's address.
 */
final class AbuseReportReceivedNotification extends Notification implements ShouldBeEncrypted, ShouldQueueAfterCommit
{
    use Queueable;

    public function __construct(
        public readonly string $reference,
        public readonly AbuseReportCategory $category,
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): SakalaMailMessage
    {
        return (new SakalaMailMessage)
            ->subject("Laporanmu ke Sakala sudah diterima ({$this->reference})")
            ->preheader('Maintainer Sakala akan memeriksanya.')
            ->headline('Laporanmu sudah diterima')
            ->line("Terima kasih sudah melapor. Laporanmu tercatat dengan nomor {$this->reference}, kategori {$this->category->label()}.")
            ->line('Maintainer Sakala akan memeriksanya. Identitasmu tidak pernah diberitahukan ke pemilik proyek yang dilaporkan.')
            ->lineWithAddress('Kalau ada bukti tambahan, kirim ke :address dan sebut nomor itu.', (string) config('sakala.contact.abuse_email'))
            ->reason('Kamu menerima email ini karena alamat ini diisi di formulir laporan penyalahgunaan Sakala. Kalau bukan kamu yang mengisinya, abaikan saja.');
    }
}
