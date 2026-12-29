<?php

declare(strict_types=1);

namespace App\Support\Mail;

use App\Actions\Abuse\SuspendScanningProjectAction;
use App\Data\Institution\CampusOfferData;
use App\Data\Legal\LegalChangeData;
use App\Data\Notification\ProjectAlertMailData;
use App\Data\Notification\UptimeAlertMailData;
use App\Data\Workspace\QuotaGaugeData;
use App\Enums\AbuseReportCategory;
use App\Enums\ClassroomNotice;
use App\Enums\DatabaseExportNotice;
use App\Enums\DeploymentStatus;
use App\Enums\EdgeHealthReason;
use App\Enums\LegalDocument;
use App\Enums\ProjectAlert;
use App\Enums\TwoFactorNotice;
use App\Enums\UptimeFailureReason;
use App\Enums\WorkspaceQuota;
use App\Models\User;
use App\Models\Workspace;
use App\Notifications\Abuse\AbuseReportReceivedNotification;
use App\Notifications\Abuse\SuspensionAppealDecidedNotification;
use App\Notifications\Account\AccountDeletedNotification;
use App\Notifications\Account\ApiTokenCreatedNotification;
use App\Notifications\Account\TwoFactorNotification;
use App\Notifications\Auth\ConfirmEmailChangeNotification;
use App\Notifications\Auth\EmailChangeNoticeNotification;
use App\Notifications\Auth\ExistingAccountRegistrationNotification;
use App\Notifications\Auth\ResetPasswordNotification;
use App\Notifications\Auth\VerifyEmailNotification;
use App\Notifications\Classroom\ClassroomInvitationNotification;
use App\Notifications\Classroom\ClassroomLifecycleNotification;
use App\Notifications\Database\DatabaseExportAccessNotification;
use App\Notifications\Database\DatabaseExportNotification;
use App\Notifications\Edge\EdgeRecoveredNotification;
use App\Notifications\Edge\EdgeUnhealthyNotification;
use App\Notifications\Institution\CampusEmailInUseNotification;
use App\Notifications\Institution\CampusInvitationNotification;
use App\Notifications\Institution\CampusVerificationCodeNotification;
use App\Notifications\Institution\CampusVerificationEndedNotification;
use App\Notifications\Institution\CampusVerificationGraceNotification;
use App\Notifications\Institution\CampusVerificationReminderNotification;
use App\Notifications\Legal\LegalDocumentChangedNotification;
use App\Notifications\Legal\LegalDocumentsChangedNotification;
use App\Notifications\Messages\SakalaMailMessage;
use App\Notifications\Project\ProjectAlertMailNotification;
use App\Notifications\Project\ProjectSuspendedNotification;
use App\Notifications\Workspace\QuotaNoticeMailNotification;
use App\Notifications\Workspace\TwoFactorRequiredNotification;
use App\Notifications\Workspace\WorkspaceInvitationNotification;
use App\Services\Learn\ClassroomRules;
use App\Support\Formatting\ByteSize;
use App\Support\Legal\LegalChangeCatalog;
use Carbon\CarbonImmutable;
use Illuminate\Mail\Markdown;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\URL;
use LogicException;

/**
 * Every email the API sends, built with made-up data, for `php artisan
 * mail:preview` and the mail tests. Nothing here sends anything. Adding a
 * notification with a mail channel means adding it here; MailCatalogTest fails
 * otherwise.
 */
final class MailPreviewCatalog
{
    /** @return array<string, array{trigger: string, notification: Notification, notifiable: object}> */
    public function previews(): array
    {
        $user = (new User)->forceFill([
            'id' => 42,
            'name' => 'Rani Lestari',
            'email' => 'rani@example.test',
        ]);
        $address = (new AnonymousNotifiable)->route('mail', 'rani@example.test');
        $newAddress = (new AnonymousNotifiable)->route('mail', 'rani.baru@example.test');
        $expiry = now()->addMinutes((int) config('auth.verification.expire', 60));
        $edgeUnhealthySince = CarbonImmutable::parse('2026-11-18 07:05:00', 'UTC');
        $classEnd = CarbonImmutable::parse('2027-01-31 10:00:00', 'UTC');
        $campusAddress = (new AnonymousNotifiable)->route('mail', 'rani@mhs.kampus.ac.id');
        $campusUntil = CarbonImmutable::parse('2027-11-30 05:00:00', 'UTC');
        $workspaceId = '019a0000-0000-7000-8000-000000000031';
        $databaseId = '019a0000-0000-7000-8000-000000000032';
        $projectId = '019a0000-0000-7000-8000-000000000003';
        $deploymentId = '019a0000-0000-7000-8000-000000000004';
        $failedDeployment = new ProjectAlertMailData(
            alert: ProjectAlert::DeploymentFailed,
            projectId: $projectId,
            projectName: 'toko-kopi-web',
            deploymentId: $deploymentId,
            deploymentSequence: 5,
            failureStage: DeploymentStatus::Building,
            summary: 'Deployment gagal saat proses build aplikasi.',
            recoveryHint: 'Buka log deployment untuk melihat error-nya, perbaiki di repository (dependency, script build, atau Dockerfile), lalu commit dan deploy ulang.',
            previousVersionServing: true,
        );
        $unreachableSince = CarbonImmutable::parse('2026-12-05 07:02:00', 'UTC');
        $unreachable = new ProjectAlertMailData(
            alert: ProjectAlert::AppUnreachable,
            projectId: $projectId,
            projectName: 'toko-kopi-web',
            deploymentId: $deploymentId,
            deploymentSequence: 6,
            uptime: new UptimeAlertMailData(
                since: $unreachableSince,
                failures: 3,
                reason: UptimeFailureReason::Http5xx,
                statusCode: 502,
            ),
        );

        return [
            'verify-email' => [
                'trigger' => 'Daftar dengan email, atau minta kirim ulang verifikasi',
                'notification' => new VerifyEmailNotification,
                'notifiable' => $user,
            ],
            'reset-password' => [
                'trigger' => 'Lupa kata sandi',
                'notification' => new ResetPasswordNotification('contoh-token-reset'),
                'notifiable' => $user,
            ],
            'existing-account' => [
                'trigger' => 'Daftar dengan email yang sudah punya akun',
                'notification' => new ExistingAccountRegistrationNotification,
                'notifiable' => $user,
            ],
            'email-change-confirm' => [
                'trigger' => 'Ganti email: dikirim ke alamat baru',
                'notification' => new ConfirmEmailChangeNotification(
                    'Rani Lestari',
                    URL::temporarySignedRoute('email-change.confirm', $expiry, ['user' => 42, 'hash' => sha1('rani.baru@example.test')]),
                ),
                'notifiable' => $newAddress,
            ],
            'email-change-requested' => [
                'trigger' => 'Ganti email: dikirim ke alamat lama saat diminta',
                'notification' => new EmailChangeNoticeNotification('Rani Lestari', 'rani.baru@example.test', false),
                'notifiable' => $address,
            ],
            'email-change-applied' => [
                'trigger' => 'Ganti email: dikirim ke alamat lama setelah dikonfirmasi',
                'notification' => new EmailChangeNoticeNotification('Rani Lestari', 'rani.baru@example.test', true),
                'notifiable' => $address,
            ],
            'workspace-invitation' => [
                'trigger' => 'Owner workspace tim mengundang alamat email',
                'notification' => new WorkspaceInvitationNotification(
                    invitationId: '019a0000-0000-7000-8000-000000000001',
                    token: 'contoh-token-undangan',
                    workspaceName: 'Tim Facility',
                    inviterName: 'Budi Santoso',
                    role: 'member',
                    ttlHours: (int) config('sakala.workspaces.invitation_ttl_hours', 168),
                    expiresAt: now()->addHours((int) config('sakala.workspaces.invitation_ttl_hours', 168)),
                    email: 'rani@example.test',
                ),
                'notifiable' => $address,
            ],
            'workspace-invitation-owner' => [
                'trigger' => 'Owner workspace tim mengundang alamat email sebagai pemilik',
                'notification' => new WorkspaceInvitationNotification(
                    invitationId: '019a0000-0000-7000-8000-000000000001',
                    token: 'contoh-token-undangan',
                    workspaceName: 'Tim Facility',
                    inviterName: 'Budi Santoso',
                    role: 'owner',
                    ttlHours: (int) config('sakala.workspaces.invitation_ttl_hours', 168),
                    expiresAt: now()->addHours((int) config('sakala.workspaces.invitation_ttl_hours', 168)),
                    email: 'rani@example.test',
                ),
                'notifiable' => $address,
            ],
            'project-suspended' => [
                'trigger' => 'Admin menangguhkan proyek',
                'notification' => new ProjectSuspendedNotification(
                    '019a0000-0000-7000-8000-000000000002',
                    'toko-saya',
                    'Halaman login yang meniru situs bank.',
                ),
                'notifiable' => $user,
            ],
            'project-suspended-automatically' => [
                'trigger' => 'Detektor koneksi keluar menangguhkan proyek',
                'notification' => new ProjectSuspendedNotification('019a0000-0000-7000-8000-000000000002', 'toko-saya', SuspendScanningProjectAction::REASON, automatic: true),
                'notifiable' => $user,
            ],
            'suspension-appeal-lifted' => [
                'trigger' => 'Admin menerima banding dan membuka penangguhan',
                'notification' => new SuspensionAppealDecidedNotification('019a0000-0000-7000-8000-000000000002', 'toko-saya', true, 'Halaman itu ternyata contoh untuk tugas kuliah.'),
                'notifiable' => $user,
            ],
            'suspension-appeal-upheld' => [
                'trigger' => 'Admin menolak banding dan penangguhan tetap berlaku',
                'notification' => new SuspensionAppealDecidedNotification('019a0000-0000-7000-8000-000000000002', 'toko-saya', false, 'Halaman login tiruannya masih ada di repository.'),
                'notifiable' => $user,
            ],
            'abuse-report-received' => [
                'trigger' => 'Seseorang mengirim formulir laporan penyalahgunaan dan mengisi email',
                'notification' => new AbuseReportReceivedNotification('LP-7KQ2M9XWTB', AbuseReportCategory::Phishing),
                'notifiable' => $address,
            ],
            'edge-unhealthy' => [
                'trigger' => 'edge:check-health melihat Sakala Edge menjadi tidak sehat',
                'notification' => new EdgeUnhealthyNotification(
                    edgeName: 'edge-jkt-1',
                    unhealthySince: $edgeUnhealthySince,
                    reasons: [EdgeHealthReason::Stale, EdgeHealthReason::Status, EdgeHealthReason::RevisionBehind],
                    lastSeenAt: $edgeUnhealthySince->subMinutes(5),
                    status: 'below_expected_minimum',
                    appliedRevision: '5f2c0e9d4b6a7c1e3f8a2d9b0c4e6f1a7b3d5c9e2f0a8b6d4c1e7f3a9b5d2c0e',
                    currentRevision: '9a1b3c5d7e9f0a2b4c6d8e0f1a3b5c7d9e1f3a5b7c9d0e2f4a6b8c0d2e4f6a8b',
                ),
                'notifiable' => $user,
            ],
            'edge-recovered' => [
                'trigger' => 'edge:check-health melihat Sakala Edge sehat kembali',
                'notification' => new EdgeRecoveredNotification('edge-jkt-1', $edgeUnhealthySince, $edgeUnhealthySince->addMinutes(65)),
                'notifiable' => $user,
            ],
            'project-deployment-failed' => [
                'trigger' => 'Deployment gagal, untuk yang memintanya dan owner workspace dengan email deployment gagal aktif',
                'notification' => new ProjectAlertMailNotification($failedDeployment),
                'notifiable' => $user,
            ],
            'project-deployment-failed-repeated' => [
                'trigger' => 'Deployment gagal lagi setelah jendela penggabungan, dengan kegagalan yang tidak dikirim di antaranya',
                'notification' => new ProjectAlertMailNotification($failedDeployment, heldBack: 3),
                'notifiable' => $user,
            ],
            'project-deployment-succeeded' => [
                'trigger' => 'Deployment berhasil, hanya kalau email deployment berhasil dinyalakan',
                'notification' => new ProjectAlertMailNotification(new ProjectAlertMailData(
                    alert: ProjectAlert::DeploymentSucceeded,
                    projectId: $projectId,
                    projectName: 'toko-kopi-web',
                    deploymentId: $deploymentId,
                    deploymentSequence: 6,
                )),
                'notifiable' => $user,
            ],
            'project-app-crashed' => [
                'trigger' => 'Heartbeat melaporkan aplikasi yang sedang berjalan berhenti sendiri',
                'notification' => new ProjectAlertMailNotification(new ProjectAlertMailData(
                    alert: ProjectAlert::AppCrashed,
                    projectId: $projectId,
                    projectName: 'toko-kopi-web',
                    deploymentId: $deploymentId,
                    deploymentSequence: 6,
                )),
                'notifiable' => $user,
            ],
            'project-auto-deploy-skipped' => [
                'trigger' => 'Push ke GitHub tidak di-deploy karena batas workspace atau sebab lain',
                'notification' => new ProjectAlertMailNotification(new ProjectAlertMailData(
                    alert: ProjectAlert::AutoDeploySkipped,
                    projectId: $projectId,
                    projectName: 'toko-kopi-web',
                    summary: 'Workspace ini sudah mencapai batas 20 build per jam, jadi push terbaru tidak di-deploy. Deploy manual atau push ulang sekitar 25 menit lagi.',
                    previousVersionServing: true,
                )),
                'notifiable' => $user,
            ],
            'project-worker-crashed' => [
                'trigger' => 'Heartbeat melaporkan worker proyek berhenti sendiri berulang kali (ADR-022)',
                'notification' => new ProjectAlertMailNotification(new ProjectAlertMailData(
                    alert: ProjectAlert::WorkerCrashed,
                    projectId: $projectId,
                    projectName: 'toko-kopi-web',
                    deploymentId: $deploymentId,
                    deploymentSequence: 6,
                    summary: 'queue',
                )),
                'notifiable' => $user,
            ],
            'project-schedule-failing' => [
                'trigger' => 'Run jadwal gagal setelah sebelumnya berhasil (ADR-022)',
                'notification' => new ProjectAlertMailNotification(new ProjectAlertMailData(
                    alert: ProjectAlert::ScheduleFailing,
                    projectId: $projectId,
                    projectName: 'toko-kopi-web',
                    summary: 'laporan-harian',
                )),
                'notifiable' => $user,
            ],
            'project-schedule-paused' => [
                'trigger' => 'Jadwal dijeda setelah gagal berturut-turut (ADR-022)',
                'notification' => new ProjectAlertMailNotification(new ProjectAlertMailData(
                    alert: ProjectAlert::SchedulePaused,
                    projectId: $projectId,
                    projectName: 'toko-kopi-web',
                    summary: 'laporan-harian',
                )),
                'notifiable' => $user,
            ],
            'project-app-unreachable' => [
                'trigger' => 'Pemeriksaan uptime aplikasi yang berjalan gagal 3 kali berturut-turut',
                'notification' => new ProjectAlertMailNotification($unreachable),
                'notifiable' => $user,
            ],
            'project-app-unreachable-repeated' => [
                'trigger' => 'Aplikasi tidak menjawab lagi setelah jendela penggabungan, dengan kejadian yang tidak dikirim di antaranya',
                'notification' => new ProjectAlertMailNotification($unreachable, heldBack: 2),
                'notifiable' => $user,
            ],
            'project-app-recovered' => [
                'trigger' => 'Aplikasi yang dilaporkan tidak menjawab lewat email menjawab 2 pemeriksaan berturut-turut',
                'notification' => new ProjectAlertMailNotification(new ProjectAlertMailData(
                    alert: ProjectAlert::AppRecovered,
                    projectId: $projectId,
                    projectName: 'toko-kopi-web',
                    deploymentId: $deploymentId,
                    deploymentSequence: 6,
                    uptime: new UptimeAlertMailData(
                        since: $unreachableSince,
                        failures: 3,
                        reason: UptimeFailureReason::Http5xx,
                        statusCode: 502,
                        recoveredAt: $unreachableSince->addMinutes(17),
                    ),
                )),
                'notifiable' => $user,
            ],
            'workspace-quota-notice' => [
                'trigger' => 'Satu kuota workspace mencapai 80% (quotas:check)',
                'notification' => new QuotaNoticeMailNotification($projectId, 'Tim Proyek Akhir', false, [
                    new QuotaGaugeData(WorkspaceQuota::Projects, 4, 5),
                ]),
                'notifiable' => $user,
            ],
            'workspace-quota-notice-several' => [
                'trigger' => 'Beberapa kuota workspace melewati batasnya di pemeriksaan yang sama',
                'notification' => new QuotaNoticeMailNotification($projectId, 'Tim Proyek Akhir', false, [
                    new QuotaGaugeData(WorkspaceQuota::ActiveContainers, 5, 5),
                    new QuotaGaugeData(WorkspaceQuota::BucketUsage, 220 * ByteSize::BYTES_PER_MEGABYTE, 256 * ByteSize::BYTES_PER_MEGABYTE, $deploymentId, 'foto-produk'),
                ]),
                'notifiable' => $user,
            ],
            'account-deleted' => [
                'trigger' => 'Pengguna menghapus akunnya',
                'notification' => new AccountDeletedNotification,
                'notifiable' => $address,
            ],
            'api-token-created' => [
                'trigger' => 'Pengguna membuat token API di Console (api #130), saat pengiriman email menyala',
                'notification' => new ApiTokenCreatedNotification('github-actions', 'Tim Proyek Akhir', CarbonImmutable::parse('2027-03-12 08:00:00', 'UTC')),
                'notifiable' => $user,
            ],
            'database-export-requested' => [
                'trigger' => 'Pemilik workspace meminta berkas isi database, saat pengiriman email menyala',
                'notification' => new DatabaseExportNotification(DatabaseExportNotice::Requested, $databaseId, 'toko', $workspaceId, 'Tim Proyek Akhir', 'Rina Wulandari', CarbonImmutable::parse('2027-01-12 03:00:00', 'UTC')),
                'notifiable' => $user,
            ],
            'database-export-new-owner' => [
                'trigger' => 'Pemilik workspace menjadikan akun lain pemilik, saat ekspor database menyala',
                'notification' => DatabaseExportAccessNotification::newOwner(
                    (new User)->forceFill(['name' => 'Rina Wulandari']),
                    (new Workspace)->forceFill(['id' => $workspaceId, 'name' => 'Tim Proyek Akhir']),
                    CarbonImmutable::parse('2027-01-12 03:00:00', 'UTC'),
                ),
                'notifiable' => $user,
            ],
            'database-export-first-password' => [
                'trigger' => 'Akun tanpa kata sandi membuat kata sandi pertamanya, saat ekspor database menyala',
                'notification' => DatabaseExportAccessNotification::firstPassword(CarbonImmutable::parse('2027-01-12 03:00:00', 'UTC')),
                'notifiable' => $user,
            ],
            'database-export-link-issued' => [
                'trigger' => 'Pemilik workspace pertama kali mengambil tautan unduhan berkas isi database',
                'notification' => new DatabaseExportNotification(DatabaseExportNotice::LinkIssued, $databaseId, 'toko', $workspaceId, 'Tim Proyek Akhir', 'Rina Wulandari', CarbonImmutable::parse('2027-01-12 03:00:00', 'UTC')),
                'notifiable' => $user,
            ],
            'two-factor-enabled' => [
                'trigger' => 'Pengguna menyalakan verifikasi dua langkah',
                'notification' => new TwoFactorNotification(TwoFactorNotice::Enabled),
                'notifiable' => $user,
            ],
            'two-factor-disabled' => [
                'trigger' => 'Pengguna mematikan verifikasi dua langkah',
                'notification' => new TwoFactorNotification(TwoFactorNotice::Disabled),
                'notifiable' => $user,
            ],
            'two-factor-reset' => [
                'trigger' => 'Admin mereset verifikasi dua langkah akun ini',
                'notification' => new TwoFactorNotification(TwoFactorNotice::ResetByAdmin),
                'notifiable' => $user,
            ],
            'two-factor-codes-regenerated' => [
                'trigger' => 'Pengguna membuat ulang kode cadangan',
                'notification' => new TwoFactorNotification(TwoFactorNotice::RecoveryCodesRegenerated),
                'notifiable' => $user,
            ],
            'two-factor-code-used' => [
                'trigger' => 'Satu kode cadangan dipakai untuk masuk atau konfirmasi',
                'notification' => new TwoFactorNotification(TwoFactorNotice::RecoveryCodeUsed, 9),
                'notifiable' => $user,
            ],
            'two-factor-failures' => [
                'trigger' => 'Sepuluh kode salah saat masuk dalam satu jam, paling banyak sekali per jam',
                'notification' => new TwoFactorNotification(TwoFactorNotice::ChallengeFailures),
                'notifiable' => $user,
            ],
            'workspace-two-factor-required' => [
                'trigger' => 'Pemilik tim mewajibkan verifikasi dua langkah: dikirim ke anggota yang belum mengaktifkannya',
                'notification' => new TwoFactorRequiredNotification('019a0000-0000-7000-8000-000000000001', 'Tim Kopi', 'Budi Santoso', mustEnrol: true, byEmail: true),
                'notifiable' => $user,
            ],
            'campus-verification-code' => [
                'trigger' => 'Verifikasi email kampus: kode dikirim ke alamat kampus (ADR-025)',
                'notification' => new CampusVerificationCodeNotification('482915', CarbonImmutable::parse('2026-12-01 03:30:00', 'UTC')),
                'notifiable' => $campusAddress,
            ],
            'campus-email-in-use' => [
                'trigger' => 'Verifikasi email kampus: alamat sudah terverifikasi di akun lain, dikirim ke alamat itu sebagai ganti kode',
                'notification' => new CampusEmailInUseNotification,
                'notifiable' => $campusAddress,
            ],
            'campus-verification-reminder' => [
                'trigger' => 'Verifikasi kampus berakhir 30 atau 7 hari lagi, ke email akun dan alamat kampus',
                'notification' => new CampusVerificationReminderNotification($campusUntil, $campusUntil->addDays(30)),
                'notifiable' => $user,
            ],
            'campus-verification-grace' => [
                'trigger' => 'Verifikasi kampus mencapai akhir masa berlaku dan masuk masa tenggang 30 hari',
                'notification' => new CampusVerificationGraceNotification($campusUntil->addDays(30), false, true),
                'notifiable' => $user,
            ],
            'campus-verification-released' => [
                'trigger' => 'Pengguna melepas verifikasi kampus; masa tenggang 30 hari dimulai',
                'notification' => new CampusVerificationGraceNotification($campusUntil->addDays(30), true, true),
                'notifiable' => $user,
            ],
            'campus-verification-expired' => [
                'trigger' => 'Masa tenggang verifikasi kampus habis; profil kampus dilepas dan database dikunci',
                'notification' => new CampusVerificationEndedNotification(true, true),
                'notifiable' => $user,
            ],
            'campus-verification-revoked' => [
                'trigger' => 'Admin mencabut verifikasi kampus',
                'notification' => new CampusVerificationEndedNotification(true, true, 'Satu email kampus dipakai bergantian oleh beberapa orang.'),
                'notifiable' => $user,
            ],
            'campus-invitation' => [
                'trigger' => 'Maintainer menjalankan institutions:invite-campus-accounts',
                'notification' => new CampusInvitationNotification(new CampusOfferData(maxDatabases: 1, maxDatabaseStorageMb: 256)),
                'notifiable' => $user,
            ],
            'legal-document-changed' => [
                'trigger' => 'Maintainer menjalankan legal:announce-change untuk versi dokumen hukum yang baru',
                'notification' => new LegalDocumentChangedNotification(
                    change: app(LegalChangeCatalog::class)->find('privasi-v6') ?? throw new LogicException('privasi-v6 has no summary.'),
                    effectiveAt: CarbonImmutable::parse('2027-01-05 00:00:00', SakalaMailMessage::TIMEZONE),
                ),
                'notifiable' => $user,
            ],
            'classroom-invitation' => [
                'trigger' => 'Pengajar mengimpor CSV peserta kelas, atau mengirim ulang undangan (ADR-026)',
                'notification' => new ClassroomInvitationNotification(
                    token: 'contoh-token-undangan-kelas',
                    classroomName: 'Pemrograman Web A',
                    hostName: 'Prodi Informatika',
                    teacherName: 'Budi Santoso',
                    expiresAt: now()->addDays(ClassroomRules::INVITATION_TTL_DAYS),
                ),
                'notifiable' => $address,
            ],
            'classroom-ending-soon' => [
                'trigger' => 'classrooms:sweep, 7 hari sebelum kelas selesai (ADR-026)',
                'notification' => new ClassroomLifecycleNotification(ClassroomNotice::EndingSoon, '01938a6e-0000-7000-8000-000000000001', 'Pemrograman Web A', $classEnd->addDays(ClassroomRules::DEFAULT_ARCHIVE_DAYS), $classEnd),
                'notifiable' => $user,
            ],
            'classroom-ended' => [
                'trigger' => 'classrooms:sweep saat kelas selesai, atau pengajar mengakhiri kelas lebih awal (ADR-026)',
                'notification' => new ClassroomLifecycleNotification(ClassroomNotice::Ended, '01938a6e-0000-7000-8000-000000000001', 'Pemrograman Web A', $classEnd->addDays(ClassroomRules::DEFAULT_ARCHIVE_DAYS)),
                'notifiable' => $user,
            ],
            'classroom-purge-soon' => [
                'trigger' => 'classrooms:sweep, 14 dan 3 hari sebelum ruang peserta dihapus (ADR-026)',
                'notification' => new ClassroomLifecycleNotification(ClassroomNotice::PurgeSoon, '01938a6e-0000-7000-8000-000000000001', 'Pemrograman Web A', $classEnd->addDays(ClassroomRules::DEFAULT_ARCHIVE_DAYS)),
                'notifiable' => $user,
            ],
            'classroom-participant-removed' => [
                'trigger' => 'Pengajar mengeluarkan peserta dari kelas (ADR-026)',
                'notification' => new ClassroomLifecycleNotification(ClassroomNotice::Removed, '01938a6e-0000-7000-8000-000000000001', 'Pemrograman Web A', $classEnd->subDays(ClassroomRules::DEFAULT_ARCHIVE_DAYS)->addDays(ClassroomRules::REMOVED_SEAT_RETENTION_DAYS)),
                'notifiable' => $user,
            ],
            'legal-documents-changed' => [
                'trigger' => 'Maintainer menjalankan legal:announce-change dengan --with untuk beberapa dokumen yang berlaku di waktu yang sama',
                'notification' => new LegalDocumentsChangedNotification(
                    changes: [
                        // Made up: neither document has had a second version yet.
                        new LegalChangeData(LegalDocument::Terms, 'syarat-v2', 'syarat-v1', ['Contoh perubahan Syarat Layanan.', 'Contoh perubahan kedua.']),
                        new LegalChangeData(LegalDocument::AcceptableUse, 'penggunaan-wajar-v2', 'penggunaan-wajar-v1', ['Contoh perubahan Kebijakan Penggunaan Wajar.']),
                        new LegalChangeData(LegalDocument::PrivacyNotice, 'privasi-v3', 'privasi-v2', app(LegalChangeCatalog::class)->find('privasi-v3')->changes ?? throw new LogicException('privasi-v3 has no summary.')),
                    ],
                    effectiveAt: CarbonImmutable::parse('2027-03-01 00:00:00', SakalaMailMessage::TIMEZONE),
                ),
                'notifiable' => $user,
            ],
        ];
    }

    public function mail(Notification $notification, object $notifiable): MailMessage
    {
        if (! method_exists($notification, 'toMail')) {
            throw new LogicException($notification::class.' has no mail version.');
        }

        $mail = $notification->toMail($notifiable);

        if (! $mail instanceof MailMessage) {
            throw new LogicException($notification::class.' does not build a MailMessage.');
        }

        return $mail;
    }

    /** @return array{subject: string, html: string, text: string} */
    public function render(MailMessage $mail): array
    {
        return [
            'subject' => (string) $mail->subject,
            'html' => (string) $mail->render(),
            'text' => (string) app(Markdown::class)->renderText($mail->markdown, $mail->data()),
        ];
    }
}
