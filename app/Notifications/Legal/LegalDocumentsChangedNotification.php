<?php

declare(strict_types=1);

namespace App\Notifications\Legal;

use App\Data\Legal\LegalChangeData;
use App\Enums\LegalAcceptanceAction;
use App\Enums\LegalDocument;
use App\Notifications\Messages\SakalaMailMessage;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;

/**
 * Announces new versions of two or three legal documents that take effect at
 * the same moment, in one email. Who gets it and how it is queued is as in
 * LegalDocumentChangedNotification, which announces a single one.
 */
final class LegalDocumentsChangedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    /** An account deleted before its turn is simply skipped. */
    public bool $deleteWhenMissingModels = true;

    /** @param  non-empty-list<LegalChangeData>  $changes  One per document, in the order they are shown. */
    public function __construct(
        public readonly array $changes,
        public readonly CarbonImmutable $effectiveAt,
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): SakalaMailMessage
    {
        $date = self::date($this->effectiveAt);
        $documents = array_map(static fn (LegalChangeData $change): LegalDocument => $change->document, $this->changes);
        $names = self::names($documents);
        $asking = array_values(array_filter($documents, static fn (LegalDocument $document): bool => $document->action() === LegalAcceptanceAction::Accepted));
        $message = new SakalaMailMessage;

        if (is_string($name = data_get($notifiable, 'name')) && $name !== '') {
            $message->greeting("Halo {$name},");
        }

        $message
            ->subject("Dokumen hukum Sakala berubah mulai {$date}")
            ->preheader("{$names}. Console meminta persetujuanmu mulai tanggal itu.")
            ->headline("Dokumen hukum Sakala berubah mulai {$date}")
            ->line("Kami memperbarui {$names}. Versi barunya berlaku mulai {$date}. Sampai tanggal itu, versi yang lama masih berlaku.")
            ->line('Mulai tanggal itu, Console meminta persetujuanmu untuk '.self::names($asking).(count($asking) > 1 ? ', cukup sekali untuk semuanya' : '').'. Selama kamu belum menyetujuinya, kamu tidak bisa membuat proyek atau men-deploy, dan auto-deploy dilewati. Di Console, halaman selain Pengaturan baru terbuka setelah kamu menyetujuinya. Aplikasi yang sudah berjalan tidak dihentikan karena itu.');

        if (count($asking) < count($documents)) {
            $message->line(self::names(array_values(array_filter($documents, static fn (LegalDocument $document): bool => ! in_array($document, $asking, true)))).' tidak meminta persetujuan.');
        }

        foreach ($this->changes as $change) {
            $message->line("Yang berubah di {$change->document->title()} ({$change->version}, menggantikan {$change->previousVersion}):");

            foreach ($change->changes as $line) {
                $message->line("- {$line}");
            }

            $message->lineWithLink("Baca {$change->document->title()}: ", $change->document->url());
        }

        $byContact = [];

        foreach ($documents as $document) {
            $byContact[$document->contactEmail()][] = $document;
        }

        foreach ($byContact as $address => $about) {
            $message->lineWithAddress('Kalau ada pertanyaan tentang '.self::names($about).', kirim email ke :address.', $address);
        }

        return $message->reason('Kamu menerima email ini karena kamu punya akun Sakala. Perubahan dokumen hukum Sakala selalu diumumkan lewat email akun, apa pun pengaturan notifikasimu.');
    }

    /**
     * For example "Syarat Layanan dan Pemberitahuan Privasi".
     *
     * @param  array<LegalDocument>  $documents
     */
    private static function names(array $documents): string
    {
        $titles = array_map(static fn (LegalDocument $document): string => $document->title(), array_values($documents));

        return Arr::join($titles, ', ', count($titles) > 2 ? ', dan ' : ' dan ');
    }

    /** For example "30 November 2026", in WIB. */
    private static function date(CarbonImmutable $time): string
    {
        $local = Carbon::instance($time)->setTimezone(SakalaMailMessage::TIMEZONE);
        // Sets the locale on this instance only, whatever the app locale is.
        $local->locale('id');

        return $local->translatedFormat('j F Y');
    }
}
