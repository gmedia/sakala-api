<?php

declare(strict_types=1);

namespace App\Notifications\Account;

use App\Enums\NotificationCategory;
use App\Enums\TwoFactorNotice;
use App\Notifications\Messages\SakalaMailMessage;
use App\Services\Auth\ConsoleAuthenticationRedirect;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Notifications\Messages\BroadcastMessage;
use Illuminate\Notifications\Notification;

/**
 * Something about the account's second factor changed, or someone keeps
 * failing it. Always in-app, whatever the preference, in the stored shape of
 * UserAlertNotification; by email too while email delivery is on and the
 * address is verified. Never carries a secret or a code.
 */
final class TwoFactorNotification extends Notification implements ShouldQueueAfterCommit
{
    use Queueable;

    /** @param  int|null  $recoveryCodesRemaining  For RecoveryCodeUsed. */
    public function __construct(
        public readonly TwoFactorNotice $notice,
        public readonly ?int $recoveryCodesRemaining = null,
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        $channels = ['database', 'broadcast'];

        if (config('sakala.email_delivery_enabled') && ($notifiable->email_verified_at ?? null) !== null) {
            $channels[] = 'mail';
        }

        return $channels;
    }

    public function title(): string
    {
        return match ($this->notice) {
            TwoFactorNotice::Enabled => 'Verifikasi dua langkah aktif',
            TwoFactorNotice::Disabled => 'Verifikasi dua langkah dimatikan',
            TwoFactorNotice::ResetByAdmin => 'Verifikasi dua langkah direset admin',
            TwoFactorNotice::RecoveryCodesRegenerated => 'Kode cadangan baru dibuat',
            TwoFactorNotice::RecoveryCodeUsed => 'Kode cadangan dipakai',
            TwoFactorNotice::ChallengeFailures => 'Verifikasi dua langkah gagal berulang kali',
        };
    }

    public function message(): string
    {
        return match ($this->notice) {
            TwoFactorNotice::Enabled => 'Mulai sekarang, masuk ke akun Sakala kamu butuh kode dari aplikasi autentikator. Perangkat lain yang sedang masuk sudah dikeluarkan. Kalau ini bukan kamu, segera hubungi admin Sakala.',
            TwoFactorNotice::Disabled => 'Akun Sakala kamu tidak lagi meminta kode saat masuk. Semua perangkat sudah dikeluarkan dan semua token API dicabut. Kalau ini bukan kamu, segera reset kata sandi.',
            TwoFactorNotice::ResetByAdmin => 'Admin Sakala mematikan verifikasi dua langkah di akun kamu. Semua perangkat sudah dikeluarkan dan semua token API dicabut. Masuk lagi, lalu aktifkan kembali dari pengaturan akun. Kalau kamu tidak memintanya, segera reset kata sandi dan hubungi admin Sakala.',
            TwoFactorNotice::RecoveryCodesRegenerated => 'Kode cadangan yang lama sudah tidak berlaku. Kalau ini bukan kamu, segera reset kata sandi.',
            TwoFactorNotice::RecoveryCodeUsed => sprintf(
                'Satu kode cadangan akun Sakala kamu baru saja dipakai. Sisa kode cadangan: %d. Kalau ini bukan kamu, segera reset kata sandi lalu buat kode cadangan baru.',
                $this->recoveryCodesRemaining ?? 0,
            ),
            TwoFactorNotice::ChallengeFailures => 'Seseorang berhasil melewati langkah masuk pertama ke akun Sakala kamu, tetapi berulang kali salah memasukkan kode verifikasi. Akunmu belum terbuka. Kalau ini bukan kamu, segera ganti kata sandi, juga kata sandi GitHub atau Google yang kamu pakai untuk masuk.',
        };
    }

    /** The event name the console subscribes to on `users.{id}`, like UserAlertNotification. */
    public function broadcastAs(): string
    {
        return 'notification.created';
    }

    public function broadcastType(): string
    {
        return 'notification.created';
    }

    /** @return array{category: string, title: string, message: string, project_id: null, deployment_id: null, invitation_id: null, workspace_id: null} */
    public function toArray(object $notifiable): array
    {
        return [
            'category' => NotificationCategory::AccountSecurity->value,
            'title' => $this->title(),
            'message' => $this->message(),
            'project_id' => null,
            'deployment_id' => null,
            'invitation_id' => null,
            'workspace_id' => null,
        ];
    }

    public function toBroadcast(object $notifiable): BroadcastMessage
    {
        return new BroadcastMessage($this->toArray($notifiable));
    }

    public function toMail(object $notifiable): SakalaMailMessage
    {
        $redirect = app(ConsoleAuthenticationRedirect::class);

        $mail = (new SakalaMailMessage)
            ->subject($this->title().' di akun Sakala kamu')
            ->preheader($this->preheader())
            ->headline($this->title())
            ->line($this->message())
            ->reason('Kamu menerima email ini karena alamat ini adalah email akun Sakala tersebut.');

        // The account may be in someone else's hands, or about to be, in these cases.
        return in_array($this->notice, [TwoFactorNotice::Disabled, TwoFactorNotice::ResetByAdmin, TwoFactorNotice::ChallengeFailures], true)
            ? $mail->action('Reset kata sandi', $redirect->forgotPassword())
            : $mail->action('Buka keamanan akun', $redirect->accountSettings());
    }

    private function preheader(): string
    {
        return match ($this->notice) {
            TwoFactorNotice::Enabled => 'Masuk ke akunmu sekarang butuh kode dari aplikasi autentikator.',
            TwoFactorNotice::Disabled => 'Akunmu tidak lagi meminta kode saat masuk. Kalau bukan kamu, reset kata sandi sekarang.',
            TwoFactorNotice::ResetByAdmin => 'Akunmu tidak lagi meminta kode saat masuk. Kalau kamu tidak memintanya, reset kata sandi sekarang.',
            TwoFactorNotice::RecoveryCodesRegenerated => 'Kode cadangan yang lama sudah tidak berlaku.',
            TwoFactorNotice::RecoveryCodeUsed => sprintf('Sisa kode cadangan: %d.', $this->recoveryCodesRemaining ?? 0),
            TwoFactorNotice::ChallengeFailures => 'Seseorang mungkin tahu kata sandimu. Ganti sekarang kalau itu bukan kamu.',
        };
    }
}
