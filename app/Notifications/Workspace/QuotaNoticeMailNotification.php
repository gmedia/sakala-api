<?php

declare(strict_types=1);

namespace App\Notifications\Workspace;

use App\Data\Workspace\QuotaGaugeData;
use App\Enums\NotificationCategory;
use App\Enums\QuotaLevel;
use App\Notifications\Messages\SakalaMailMessage;
use App\Services\Auth\ConsoleAuthenticationRedirect;
use App\Services\Notification\NotificationUnsubscribeLinks;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Notifications\Notification;
use LogicException;

/** One email about every quota of a workspace that crossed a level. UserNotifier decides who gets it. */
final class QuotaNoticeMailNotification extends Notification implements ShouldQueueAfterCommit
{
    use Queueable;

    /** @param  non-empty-list<QuotaGaugeData>  $quotas */
    public function __construct(
        public readonly string $workspaceId,
        public readonly string $workspaceName,
        public readonly bool $isClassSeat,
        public readonly array $quotas,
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
            throw new LogicException('A quota email goes to a user account.');
        }

        $name = $this->workspaceName;
        $what = count($this->quotas) === 1 ? "Kuota {$this->quotas[0]->label()}" : count($this->quotas).' kuota';
        $state = array_all($this->quotas, static fn (QuotaGaugeData $gauge): bool => $gauge->level() === QuotaLevel::Reached)
            ? 'habis'
            : 'hampir habis';

        $message = (new SakalaMailMessage)
            ->subject("{$what} workspace {$name} di Sakala {$state}")
            ->preheader(ucfirst($this->quotas[0]->describe()).'.')
            ->headline("{$what} workspace {$name} {$state}")
            ->line('Hapus yang tidak dipakai lagi supaya ada ruang. '.($this->isClassSeat
                ? 'Batas ruang peserta mengikuti kelasnya, jadi hubungi pengajar kalau memang butuh lebih.'
                : 'Kalau memang butuh lebih, minta admin Sakala menaikkan kuotanya.'));

        foreach ($this->quotas as $gauge) {
            $message->line(ucfirst($gauge->describe()).'. '.$gauge->quota->consequence());
        }

        $category = NotificationCategory::Quota;
        $links = app(NotificationUnsubscribeLinks::class);
        $console = app(ConsoleAuthenticationRedirect::class);
        $oneClick = $links->oneClick($userId, $category);

        return $message
            ->action('Buka workspace', $console->workspace($this->workspaceId))
            ->reason("Kamu menerima email ini karena kamu pemilik workspace {$name} di Sakala dan email ".mb_strtolower($category->label()).' sedang aktif di pengaturan notifikasimu.')
            ->preferences(
                category: mb_strtolower($category->label()),
                settingsUrl: $console->notificationSettings(),
                unsubscribeUrl: $links->confirmPage($oneClick),
                oneClickUrl: $oneClick,
            );
    }
}
