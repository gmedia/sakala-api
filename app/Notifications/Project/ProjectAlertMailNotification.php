<?php

declare(strict_types=1);

namespace App\Notifications\Project;

use App\Data\Notification\ProjectAlertMailData;
use App\Data\Notification\UptimeAlertMailData;
use App\Enums\ProjectAlert;
use App\Notifications\Messages\SakalaMailMessage;
use App\Services\Auth\ConsoleAuthenticationRedirect;
use App\Services\Notification\NotificationUnsubscribeLinks;
use App\Services\Schedule\SchedulePolicy;
use App\Services\Uptime\UptimePolicy;
use Carbon\CarbonInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Notifications\Notification;
use LogicException;

/**
 * The email copy of a project alert, for people who left email on for its
 * category. UserNotifier decides who gets it and how often; the in-app
 * notification is sent separately and does not depend on this one.
 */
final class ProjectAlertMailNotification extends Notification implements ShouldQueueAfterCommit
{
    use Queueable;

    /** Units in the "down for" duration of the recovery email, for example "1 jam 5 menit". */
    private const DURATION_PARTS = 2;

    /** The language of that duration, like the rest of the mail. */
    private const DURATION_LOCALE = 'id';

    /** @param  int  $heldBack  Alerts of the same kind on the project that were not emailed since the last email. */
    public function __construct(
        public readonly ProjectAlertMailData $data,
        public readonly int $heldBack = 0,
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): SakalaMailMessage
    {
        $userId = data_get($notifiable, 'id');

        if (! is_int($userId)) {
            throw new LogicException('An alert email goes to a user account.');
        }

        $category = $this->data->alert->category();
        $links = app(NotificationUnsubscribeLinks::class);
        $oneClick = $links->oneClick($userId, $category);

        $message = match ($this->data->alert) {
            ProjectAlert::DeploymentFailed => $this->deploymentFailed(),
            ProjectAlert::DeploymentSucceeded => $this->deploymentSucceeded(),
            ProjectAlert::AppCrashed => $this->appCrashed(),
            ProjectAlert::AutoDeploySkipped => $this->autoDeploySkipped(),
            ProjectAlert::WorkerCrashed => $this->workerCrashed(),
            ProjectAlert::ScheduleFailing => $this->scheduleFailing(),
            ProjectAlert::SchedulePaused => $this->schedulePaused(),
            ProjectAlert::CustomDomainFailing => $this->customDomainFailing(),
            ProjectAlert::CustomDomainDisabled => $this->customDomainDisabled(),
            ProjectAlert::CustomDomainReactivated => $this->customDomainReactivated(),
            ProjectAlert::CustomDomainReleased => $this->customDomainReleased(),
            ProjectAlert::AppUnreachable => $this->appUnreachable(),
            ProjectAlert::AppRecovered => $this->appRecovered(),
        };

        return $message
            ->reason("Kamu menerima email ini karena kamu ikut mengelola proyek {$this->data->projectName} di Sakala dan email {$this->categoryName()} sedang aktif di pengaturan notifikasimu.")
            ->preferences(
                category: $this->categoryName(),
                settingsUrl: $this->console()->notificationSettings(),
                unsubscribeUrl: $links->confirmPage($oneClick),
                oneClickUrl: $oneClick,
            );
    }

    private function deploymentFailed(): SakalaMailMessage
    {
        $name = $this->data->projectName;
        $stage = $this->data->failureStage?->label();
        $message = (new SakalaMailMessage)
            ->subject($stage === null ? "Deployment {$name} di Sakala gagal" : "Deployment {$name} di Sakala gagal di tahap {$stage}")
            ->preheader($this->data->summary ?? 'Buka halaman deployment untuk melihat penyebabnya.')
            ->headline("{$this->deploymentName()} proyek {$name} gagal")
            ->line('Buka deployment ini untuk melihat penyebabnya, perbaiki, lalu deploy ulang. '.($this->data->previousVersionServing
                ? 'Versi sebelumnya masih melayani pengunjung.'
                : 'Sampai ada deployment yang berhasil, proyek ini belum bisa dibuka pengunjung.'));

        if ($stage !== null) {
            $message->line("Gagal di tahap: {$stage}.");
        }

        if ($this->data->summary !== null) {
            $message->line("Penyebab: {$this->data->summary}");
        }

        if ($this->data->recoveryHint !== null) {
            $message->line("Saran: {$this->data->recoveryHint}");
        }

        $this->heldBackLine($message, "Ada {$this->heldBack} kegagalan lagi di proyek ini sejak email terakhir.");

        return $message
            ->action('Lihat deployment', $this->deploymentUrl())
            ->line('Di halaman itu, tombol Salin ringkasan error menyalin tahap, penyebab, dan baris terakhir log, supaya mudah ditanyakan ke teman atau dosen. Periksa dulu sebelum membagikannya, karena log bisa memuat nilai rahasia.');
    }

    private function deploymentSucceeded(): SakalaMailMessage
    {
        $name = $this->data->projectName;
        $message = (new SakalaMailMessage)
            ->subject("Deployment {$name} di Sakala berhasil")
            ->preheader('Versi barunya sudah melayani pengunjung.')
            ->headline("{$this->deploymentName()} proyek {$name} berhasil")
            ->line("Versi baru proyek {$name} sudah melayani pengunjung. Tidak ada yang perlu kamu lakukan.");

        $this->heldBackLine($message, "Ada {$this->heldBack} deployment lain di proyek ini yang juga berhasil sejak email terakhir.");

        return $message->action('Lihat deployment', $this->deploymentUrl());
    }

    private function appCrashed(): SakalaMailMessage
    {
        $name = $this->data->projectName;
        $message = (new SakalaMailMessage)
            ->subject("Aplikasi {$name} di Sakala berhenti sendiri")
            ->preheader('Pengunjung bisa mendapat error sampai penyebabnya diperbaiki.')
            ->headline("Aplikasi {$name} berhenti sendiri")
            ->line('Buka log deployment yang sedang berjalan untuk melihat kenapa aplikasinya berhenti, perbaiki, lalu deploy ulang.')
            ->line('Aplikasinya mungkin sedang dimulai ulang, jadi aksesnya bisa terputus-putus. Penyebab yang sering muncul: perintah start yang keliru, port yang tidak cocok, environment variable yang belum diisi, atau memori yang habis.');

        $this->heldBackLine($message, "Aplikasi ini berhenti {$this->heldBack} kali lagi sejak email terakhir.");

        return $message->action('Lihat deployment', $this->deploymentUrl());
    }

    private function autoDeploySkipped(): SakalaMailMessage
    {
        $name = $this->data->projectName;
        $message = (new SakalaMailMessage)
            ->subject("Push terbaru ke {$name} di Sakala tidak di-deploy")
            ->preheader($this->data->summary ?? 'Auto-deploy melewati push terbaru.')
            ->headline("Auto-deploy {$name} dilewati");

        if ($this->data->summary !== null) {
            $message->line($this->data->summary);
        }

        if ($this->data->previousVersionServing) {
            $message->line('Versi yang sedang berjalan tidak berubah dan tetap melayani pengunjung.');
        }

        $this->heldBackLine($message, "Ada {$this->heldBack} push lagi yang juga tidak di-deploy sejak email terakhir.");

        return $message->action('Buka proyek', $this->console()->project($this->data->projectId));
    }

    private function workerCrashed(): SakalaMailMessage
    {
        $name = $this->data->projectName;
        $worker = $this->data->summary ?? 'worker';
        $message = (new SakalaMailMessage)
            ->subject("Worker {$worker} proyek {$name} di Sakala berhenti sendiri")
            ->preheader('Aplikasi web tetap melayani pengunjung, tetapi pekerjaan latar worker ini tertunda.')
            ->headline("Worker {$worker} proyek {$name} berhenti sendiri")
            ->line('Aplikasi web tetap melayani pengunjung. Worker ini dimulai ulang terus oleh Sakala, jadi pekerjaan latarnya, misalnya antrean, tertunda sampai penyebabnya diperbaiki.')
            ->line('Buka log deployment dan pilih proses worker ini untuk melihat pesan terakhir sebelum berhenti. Penyebab yang sering muncul: perintah worker yang keliru, environment variable yang belum diisi, atau memori yang habis.');

        $this->heldBackLine($message, "Worker di proyek ini berhenti {$this->heldBack} kali lagi sejak email terakhir.");

        return $message->action('Buka proyek', $this->console()->project($this->data->projectId));
    }

    private function scheduleFailing(): SakalaMailMessage
    {
        $name = $this->data->projectName;
        $schedule = $this->data->summary ?? 'jadwal';
        $message = (new SakalaMailMessage)
            ->subject("Jadwal {$schedule} proyek {$name} di Sakala gagal")
            ->preheader('Sakala memberi tahu lagi saat jadwal ini berhasil.')
            ->headline("Jadwal {$schedule} proyek {$name} gagal")
            ->line('Run terakhir jadwal ini gagal, melewati batas waktu, atau hilang karena server berhenti. Buka riwayat jadwal untuk melihat kode keluar dan log-nya.')
            ->line('Sakala tidak mengirim email untuk setiap kegagalan berikutnya. Kamu diberi tahu lagi saat jadwal ini berhasil, atau saat jadwal dijeda karena gagal terus.');

        $this->heldBackLine($message, "Ada {$this->heldBack} jadwal lain di proyek ini yang juga mulai gagal sejak email terakhir.");

        return $message->action('Buka proyek', $this->console()->project($this->data->projectId));
    }

    private function schedulePaused(): SakalaMailMessage
    {
        $name = $this->data->projectName;
        $schedule = $this->data->summary ?? 'jadwal';
        $failures = app(SchedulePolicy::class)->pauseAfterFailures();
        $message = (new SakalaMailMessage)
            ->subject("Jadwal {$schedule} proyek {$name} di Sakala dijeda")
            ->preheader("Jadwal ini gagal {$failures} kali berturut-turut.")
            ->headline("Jadwal {$schedule} proyek {$name} dijeda")
            ->line("Jadwal ini gagal {$failures} kali berturut-turut, jadi Sakala menjedanya supaya tidak terus memakai kapasitas. Tidak ada run baru sampai jadwal ini diaktifkan lagi.")
            ->line('Buka riwayat jadwal untuk melihat kode keluar dan log-nya, perbaiki perintahnya atau aplikasinya, lalu aktifkan lagi jadwal ini.');

        $this->heldBackLine($message, "Ada {$this->heldBack} jadwal lain di proyek ini yang juga dijeda sejak email terakhir.");

        return $message->action('Buka proyek', $this->console()->project($this->data->projectId));
    }

    private function customDomainFailing(): SakalaMailMessage
    {
        $name = $this->data->projectName;
        $domain = $this->data->summary ?? 'custom domain';
        $when = $this->data->detail ?? 'segera';
        $message = (new SakalaMailMessage)
            ->subject("Domain {$domain} proyek {$name} di Sakala akan dinonaktifkan")
            ->preheader('Pemeriksaan DNS domain ini gagal terus. Perbaiki record-nya supaya domain tetap aktif.')
            ->headline("Domain {$domain} akan dinonaktifkan {$when}")
            ->line("Sakala memeriksa DNS {$domain} secara berkala, dan pemeriksaannya gagal terus. Kalau record-nya belum diperbaiki, domain ini dinonaktifkan {$when}: pengunjung {$domain} tidak lagi sampai ke proyek {$name}. Alamat proyek di Sakala tetap jalan.");

        if ($this->data->recoveryHint !== null) {
            $message->line("Yang perlu diperbaiki: {$this->data->recoveryHint}");
        }

        $this->heldBackLine($message, "Ada {$this->heldBack} domain lain di proyek ini yang juga gagal sejak email terakhir.");

        return $message
            ->action('Buka proyek', $this->console()->project($this->data->projectId))
            ->line('Setelah record diperbaiki, tekan Periksa sekarang di daftar domain proyek, atau tunggu pemeriksaan berikutnya.');
    }

    private function customDomainDisabled(): SakalaMailMessage
    {
        $name = $this->data->projectName;
        $domain = $this->data->summary ?? 'custom domain';
        $message = (new SakalaMailMessage)
            ->subject("Domain {$domain} proyek {$name} di Sakala dinonaktifkan")
            ->preheader('Pengunjung domain ini tidak lagi sampai ke proyekmu. Alamat proyek di Sakala tetap jalan.')
            ->headline("Domain {$domain} dinonaktifkan")
            ->line("Pengunjung {$domain} tidak lagi sampai ke proyek {$name}. Alamat proyek di Sakala tetap jalan, dan domain ini tetap tercatat di proyek sampai kamu menghapusnya.");

        if ($this->data->recoveryHint !== null) {
            $message->line($this->data->recoveryHint);
        }

        $this->heldBackLine($message, "Ada {$this->heldBack} domain lain di proyek ini yang juga dinonaktifkan sejak email terakhir.");

        return $message
            ->action('Buka proyek', $this->console()->project($this->data->projectId))
            ->line('Domain yang dinonaktifkan karena DNS aktif lagi sendiri kalau record-nya diperbaiki dalam 30 hari. Sakala memeriksanya sekali sehari, atau saat kamu menekan Periksa sekarang.');
    }

    private function customDomainReactivated(): SakalaMailMessage
    {
        $name = $this->data->projectName;
        $domain = $this->data->summary ?? 'custom domain';

        return (new SakalaMailMessage)
            ->subject("Domain {$domain} proyek {$name} di Sakala aktif lagi")
            ->preheader('Pemeriksaan DNS domain ini lolos lagi.')
            ->headline("Domain {$domain} aktif lagi")
            ->line("Pemeriksaan DNS {$domain} lolos lagi, jadi pengunjung domain ini kembali sampai ke proyek {$name}. Tidak ada yang perlu kamu lakukan.")
            ->action('Buka proyek', $this->console()->project($this->data->projectId));
    }

    private function customDomainReleased(): SakalaMailMessage
    {
        $name = $this->data->projectName;
        $domain = $this->data->summary ?? 'custom domain';

        return (new SakalaMailMessage)
            ->subject("Domain {$domain} sekarang dipakai proyek lain di Sakala")
            ->preheader('Domain yang dinonaktifkan di proyekmu diklaim pemilik DNS-nya untuk proyek lain.')
            ->headline("Domain {$domain} dipakai proyek lain")
            ->line("{$domain} sudah dinonaktifkan di proyek {$name}. Sekarang proyek lain membuktikan kepemilikan domain ini lewat record TXT-nya, jadi domain itu aktif di sana dan tidak bisa aktif lagi di proyek {$name}.")
            ->line('Kalau domain ini masih milikmu, periksa siapa yang bisa mengubah DNS-nya. Hapus domain ini dari daftar domain proyekmu.')
            ->action('Buka proyek', $this->console()->project($this->data->projectId));
    }

    private function appUnreachable(): SakalaMailMessage
    {
        $name = $this->data->projectName;
        $uptime = $this->uptime();
        $since = SakalaMailMessage::wibClock($uptime->since);
        $message = (new SakalaMailMessage)
            ->subject("Aplikasi {$name} di Sakala tidak menjawab")
            ->preheader("Pemeriksaan Sakala gagal {$uptime->failures} kali berturut-turut sejak {$since}.")
            ->headline("Aplikasi {$name} tidak menjawab")
            ->line("Sakala membuka halaman utama aplikasimu (GET /) dari dalam server setiap menit. Sejak {$since}, {$uptime->failures} pemeriksaan berturut-turut gagal: {$uptime->reason->sentence($uptime->statusCode)}.")
            ->line('Pengunjung kemungkinan melihat halaman error. Buka log runtime untuk melihat pesan terakhir aplikasimu, lalu restart atau deploy ulang. Sakala memberi tahu lagi saat aplikasinya menjawab.');

        $this->heldBackLine($message, "Aplikasi ini berhenti menjawab {$this->heldBack} kali lagi sejak email terakhir.");

        // The log search exists only while runtime log search is on.
        return UptimePolicy::runtimeLogSearchEnabled()
            ? $message->action('Lihat log', $this->console()->projectLogs(
                $this->data->projectId,
                $uptime->since->subMinutes(UptimePolicy::LOG_LINK_LEAD_MINUTES),
            ))
            : $message->action('Buka proyek', $this->console()->project($this->data->projectId));
    }

    private function appRecovered(): SakalaMailMessage
    {
        $name = $this->data->projectName;
        $uptime = $this->uptime();
        $recoveredAt = $uptime->recoveredAt ?? $uptime->since;
        $duration = $uptime->since->diffForHumans($recoveredAt, [
            'syntax' => CarbonInterface::DIFF_ABSOLUTE,
            'parts' => self::DURATION_PARTS,
            'locale' => self::DURATION_LOCALE,
        ]);

        return (new SakalaMailMessage)
            ->subject("Aplikasi {$name} di Sakala menjawab lagi")
            ->preheader("Tidak menjawab selama sekitar {$duration}.")
            ->headline("Aplikasi {$name} menjawab lagi")
            ->line('Aplikasi '.$name.' menjawab lagi pukul '.SakalaMailMessage::wibClock($recoveredAt).', setelah tidak menjawab sejak '.SakalaMailMessage::wibClock($uptime->since)." (sekitar {$duration}). Tidak ada yang perlu kamu lakukan.")
            ->action('Buka proyek', $this->console()->project($this->data->projectId));
    }

    private function uptime(): UptimeAlertMailData
    {
        return $this->data->uptime ?? throw new LogicException('An uptime alert carries its incident.');
    }

    private function heldBackLine(SakalaMailMessage $message, string $sentence): void
    {
        if ($this->heldBack < 1) {
            return;
        }

        $minutes = (int) config('sakala.notifications.email_coalesce_minutes');

        $message->line("{$sentence} Sakala mengirim paling banyak satu email setiap {$minutes} menit untuk kabar yang sama di satu proyek.");
    }

    /** For example "Deployment #5", or "Deployment" when the number is unknown. */
    private function deploymentName(): string
    {
        return $this->data->deploymentSequence === null ? 'Deployment' : "Deployment #{$this->data->deploymentSequence}";
    }

    private function deploymentUrl(): string
    {
        return $this->data->deploymentId === null
            ? $this->console()->project($this->data->projectId)
            : $this->console()->deployment($this->data->projectId, $this->data->deploymentId);
    }

    /** For example "deployment gagal", as the footer says it. */
    private function categoryName(): string
    {
        return mb_strtolower($this->data->alert->category()->label());
    }

    private function console(): ConsoleAuthenticationRedirect
    {
        return app(ConsoleAuthenticationRedirect::class);
    }
}
