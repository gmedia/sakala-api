<?php

declare(strict_types=1);

namespace App\Notifications\Classroom;

use App\Notifications\Messages\SakalaMailMessage;
use App\Services\Learn\ClassroomRules;
use DateTimeInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Notifications\Notification;

/**
 * A class invitation from a CSV roster (ADR-026, design section 5). The text
 * is fixed: the class name, the teacher's name, one button, and the expiry.
 * Nothing the teacher types besides the class name, and nothing from the CSV
 * row (no name, no student number), so a wrong address learns nothing about
 * the person meant and the feature cannot carry a message of the teacher's
 * choosing. The link carries the only copy of the token; the row keeps its
 * hash.
 */
final class ClassroomInvitationNotification extends Notification implements ShouldQueueAfterCommit
{
    use Queueable;

    public function __construct(
        public readonly string $token,
        public readonly string $classroomName,
        public readonly string $hostName,
        public readonly string $teacherName,
        public readonly DateTimeInterface $expiresAt,
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): SakalaMailMessage
    {
        $url = rtrim((string) config('sakala.console_url'), '/').'/kelas/gabung/'.rawurlencode($this->token);
        $until = SakalaMailMessage::wib($this->expiresAt);

        return (new SakalaMailMessage)
            ->subject("Undangan kelas {$this->classroomName} di Sakala")
            ->preheader("Gabung ke kelas ini sebelum {$until}.")
            ->headline("Undangan kelas {$this->classroomName}")
            ->line('Buka undangan lewat tombol di bawah, lalu tekan Gabung untuk masuk ke kelas.')
            ->line("{$this->teacherName} mengundangmu ke kelas {$this->classroomName} dari tim {$this->hostName} di Sakala. Di kelas ini kamu mendapat ruang sendiri untuk men-deploy tugasmu, dan pengajar kelas bisa melihat proyek, deployment, dan log di ruang itu, tanpa nilai rahasianya.")
            ->action('Buka undangan', $url)
            ->line('Undangan ini berlaku '.ClassroomRules::INVITATION_TTL_DAYS." hari, sampai {$until}, dan hanya bisa dipakai sekali. Kalau belum punya akun Sakala, daftar dulu dengan email mana pun, verifikasi emailnya, lalu buka tautan ini lagi.")
            ->line('Tautan ini khusus untukmu. Jangan teruskan ke orang lain: siapa pun yang membukanya dengan akun Sakala bisa mengambil tempatmu di kelas, dan pengajar akan melihat akun itu.')
            ->line("Kalau kamu tidak mengenal {$this->teacherName} atau kelas ini, abaikan email ini.")
            ->reason("Kamu menerima email ini karena {$this->teacherName} memasukkan alamat ini ke daftar peserta kelas di Sakala.");
    }
}
