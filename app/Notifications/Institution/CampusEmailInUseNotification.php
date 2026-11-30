<?php

declare(strict_types=1);

namespace App\Notifications\Institution;

use App\Notifications\Messages\SakalaMailMessage;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Notifications\Notification;

/**
 * Sent to a campus address already verified on another account, instead of a
 * code (ADR-025). The person asking gets the same answer either way; the
 * holder of the mailbox learns someone tried.
 */
final class CampusEmailInUseNotification extends Notification implements ShouldQueueAfterCommit
{
    use Queueable;

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): SakalaMailMessage
    {
        $contact = (string) config('sakala.contact.abuse_email');

        return (new SakalaMailMessage)
            ->subject('Email kampus ini sudah dipakai di Sakala')
            ->preheader('Ada yang mencoba memakai alamat ini untuk verifikasi kampus di akun lain.')
            ->headline('Alamat ini sudah terverifikasi di akun lain')
            ->line('Baru saja ada yang mencoba memakai alamat ini untuk verifikasi email kampus di Sakala. Alamat ini sudah terverifikasi di akun lain, jadi kode tidak dikirim.')
            ->line('Kalau kamu sendiri yang mencoba dari akun lain, abaikan email ini.')
            ->lineWithAddress('Kalau alamat ini milikmu tetapi kamu tidak pernah memverifikasinya di Sakala, kirim email ke :address dari alamat ini.', $contact)
            ->reason('Kamu menerima email ini karena alamat ini dimasukkan untuk verifikasi email kampus di Sakala.');
    }
}
