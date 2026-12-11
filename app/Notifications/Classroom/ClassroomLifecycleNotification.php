<?php

declare(strict_types=1);

namespace App\Notifications\Classroom;

use App\Enums\ClassroomNotice;
use App\Notifications\Messages\SakalaMailMessage;
use App\Services\Auth\ConsoleAuthenticationRedirect;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Notifications\Notification;

/**
 * The end of a class, told to a participant (ADR-026, slice A5): before it
 * ends, when it ends, before its data is deleted, and on being removed. The
 * text is fixed; nothing the teacher typed besides the class name. Every
 * notice says when the seat and its projects are deleted and that a project
 * can move to the personal workspace until then.
 */
final class ClassroomLifecycleNotification extends Notification implements ShouldQueueAfterCommit
{
    use Queueable;

    /**
     * @param  CarbonImmutable|null  $endsAt  When the class ends; for EndingSoon.
     * @param  CarbonImmutable  $deletesAt  When the seat and its projects are deleted.
     */
    public function __construct(
        public readonly ClassroomNotice $notice,
        public readonly string $classroomId,
        public readonly string $classroomName,
        public readonly CarbonImmutable $deletesAt,
        public readonly ?CarbonImmutable $endsAt = null,
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    /** The in-app title, also the email headline. */
    public function title(): string
    {
        return match ($this->notice) {
            ClassroomNotice::EndingSoon => "Kelas {$this->classroomName} segera selesai",
            ClassroomNotice::Ended => "Kelas {$this->classroomName} sudah selesai",
            ClassroomNotice::PurgeSoon => "Ruang pesertamu di kelas {$this->classroomName} segera dihapus",
            ClassroomNotice::Removed => "Kamu dikeluarkan dari kelas {$this->classroomName}",
        };
    }

    /** The in-app message: one paragraph with the dates. */
    public function summary(): string
    {
        $deletes = SakalaMailMessage::wib($this->deletesAt);

        return match ($this->notice) {
            ClassroomNotice::EndingSoon => 'Kelas ini selesai '.SakalaMailMessage::wib($this->endsAt ?? $this->deletesAt).". Setelah itu proyek di ruang pesertamu ditidurkan dan tidak bisa di-deploy lagi, lalu dihapus {$deletes}. Pindahkan proyek yang ingin kamu simpan ke workspace pribadimu sebelum tanggal itu.",
            ClassroomNotice::Ended => "Proyek di ruang pesertamu sudah ditidurkan dan tidak bisa di-deploy lagi, tetapi masih bisa dibuka. Ruang ini dan proyeknya dihapus {$deletes}. Pindahkan proyek yang ingin kamu simpan ke workspace pribadimu sebelum tanggal itu.",
            ClassroomNotice::PurgeSoon => "Ruang pesertamu dan proyek di dalamnya dihapus {$deletes}. Pindahkan proyek yang ingin kamu simpan ke workspace pribadimu sebelum tanggal itu.",
            ClassroomNotice::Removed => "Pengajar mengeluarkanmu dari kelas ini. Proyek di ruang pesertamu sudah ditidurkan dan tidak bisa di-deploy lagi. Ruang ini dan proyeknya dihapus {$deletes}. Pindahkan proyek yang ingin kamu simpan ke workspace pribadimu sebelum tanggal itu.",
        };
    }

    public function toMail(object $notifiable): SakalaMailMessage
    {
        $console = app(ConsoleAuthenticationRedirect::class);
        // A removed participant no longer opens the class page; the dashboard lists the seat.
        [$button, $url] = $this->notice === ClassroomNotice::Removed
            ? ['Buka Console', $console->dashboard()]
            : ['Buka kelas', $console->classroom($this->classroomId)];

        return (new SakalaMailMessage)
            ->subject($this->title().' di Sakala')
            ->preheader('Ruang pesertamu dihapus '.SakalaMailMessage::wib($this->deletesAt).'.')
            ->headline($this->title())
            ->line($this->summary())
            ->line('Pindahkan proyek lewat halaman proyeknya: proyek, deployment, variabel, alamat URL, dan database, bucket, atau Valkey yang terpasang ikut pindah, kalau batas workspace pribadimu cukup.')
            ->action($button, $url)
            ->reason("Kamu menerima email ini karena kamu peserta kelas {$this->classroomName} di Sakala.");
    }
}
