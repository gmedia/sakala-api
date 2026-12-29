<?php

declare(strict_types=1);

namespace App\Support\Database;

use App\Actions\Agent\ExpireAgentCommandsAction;
use App\Actions\Agent\FailAgentCommandAction;
use App\Enums\DatabaseExportDeletionReason;
use App\Services\Database\DatabaseExportRules;
use App\Support\Formatting\ByteSize;

/**
 * Why an export failed or its file is gone, for people. The codes are the
 * agent's (sakala-agent docs/AGENT_API.md "Ekspor database (ExportDatabase)"),
 * the control plane's expiry codes, and the two this API adds.
 */
final class DatabaseExportFailure
{
    public const string DATABASE_TOO_LARGE = 'database_export_database_too_large';

    public const string FILE_TOO_LARGE = 'database_export_file_too_large';

    public const string ROW_TOO_LARGE = 'database_export_row_too_large';

    public const string REFUSED = 'database_export_refused';

    public const string TIMEOUT = 'database_export_timeout';

    public const string LOCK_TIMEOUT = 'database_export_lock_timeout';

    public const string DISK_FULL = 'database_export_disk_full';

    public const string STORAGE_FULL = 'database_export_storage_full';

    public const string STORAGE_UNAVAILABLE = 'database_export_storage_unavailable';

    public const string UPLOAD_FAILED = 'database_export_upload_failed';

    public const string URL_INVALID = 'database_export_url_invalid';

    public const string BUSY = 'database_export_busy';

    public const string FAILED = 'database_export_failed';

    /** The API's own: a project of the workspace was suspended while the export ran. */
    public const string BLOCKED = 'database_export_blocked';

    /** The API's own: the node's report does not match what it was asked. */
    public const string RESULT_INVALID = 'database_export_result_invalid';

    /** With these codes the agent never started pg_dump, so the attempt does not count towards the limits. */
    private const array DUMP_NEVER_RAN = [
        DatabaseCommandFailure::INVALID_RUNTIME_COMMAND,
        DatabaseCommandFailure::UNSUPPORTED_RUNTIME_COMMAND,
        DatabaseCommandFailure::NAME_INVALID,
        DatabaseCommandFailure::NOT_FOUND,
        DatabaseCommandFailure::CONFLICT,
        DatabaseCommandFailure::ADMIN_UNAVAILABLE,
        DatabaseCommandFailure::OPERATION_FAILED,
        self::URL_INVALID,
        self::BUSY,
        self::STORAGE_UNAVAILABLE,
        self::DISK_FULL,
        self::DATABASE_TOO_LARGE,
        ExpireAgentCommandsAction::CODE_QUEUE_EXPIRED,
    ];

    public static function dumpNeverRan(string $code): bool
    {
        return in_array($code, self::DUMP_NEVER_RAN, true);
    }

    public static function message(?string $code): string
    {
        return match ($code) {
            self::DATABASE_TOO_LARGE => sprintf('Database ini lebih besar dari %s, batas unduhan dari Console. Ikuti panduan mengambil isi database lewat proyek.', self::size(DatabaseExportRules::maxDatabaseBytes())),
            self::FILE_TOO_LARGE => sprintf('Hasil ekspor melebihi %s, jadi dihentikan. Database tidak berubah. Ikuti panduan mengambil isi database lewat proyek.', self::size(DatabaseExportRules::maxFileBytes())),
            self::ROW_TOO_LARGE => 'Ekspor berhenti karena ada baris data yang terlalu besar, misalnya berkas yang disimpan di dalam tabel. Ikuti panduan mengambil isi database lewat proyek.',
            self::REFUSED => 'Sakala tidak bisa membaca seluruh isi database ini. Hubungi admin Sakala supaya penyebabnya diperiksa.',
            self::TIMEOUT => sprintf('Ekspor dihentikan setelah %d menit. Database tidak berubah. Coba lagi saat aplikasimu sedang sepi.', intdiv(DatabaseExportRules::DUMP_TIMEOUT_SECONDS, 60)),
            self::LOCK_TIMEOUT => 'Ekspor tidak bisa mulai karena ada tabel yang sedang diubah, misalnya oleh migration. Coba lagi setelah migration selesai.',
            self::DISK_FULL, self::STORAGE_FULL => 'Ruang untuk berkas ekspor sedang penuh. Database tidak berubah. Coba lagi besok, atau hubungi admin Sakala.',
            self::BLOCKED => 'Ekspor ditutup karena ada proyek yang ditangguhkan di workspace ini. Ekspor dibuka lagi setelah penangguhannya dicabut admin.',
            self::BUSY, ExpireAgentCommandsAction::CODE_QUEUE_EXPIRED => 'Server database belum sempat mengerjakan ekspor ini, jadi ekspor dibatalkan. Coba lagi nanti.',
            DatabaseCommandFailure::ADMIN_UNAVAILABLE => 'Server database tidak menjawab, jadi ekspor belum dibuat. Coba lagi nanti.',
            FailAgentCommandAction::CODE_CANCELLED, ExpireAgentCommandsAction::CODE_LEASE_EXPIRED => 'Ekspor terhenti di tengah jalan karena server database dimulai ulang atau tidak menjawab. Database tidak berubah. Coba lagi.',
            self::STORAGE_UNAVAILABLE => 'Penyimpanan berkas ekspor tidak menjawab, jadi ekspor belum dibuat. Coba lagi nanti.',
            self::UPLOAD_FAILED => 'Berkas ekspor gagal disimpan. Database tidak berubah. Coba lagi beberapa saat lagi.',
            default => 'Ekspor gagal dibuat. Database tidak berubah. Coba lagi; kalau terulang, hubungi admin Sakala.',
        };
    }

    public static function deletionMessage(DatabaseExportDeletionReason $reason): string
    {
        return match ($reason) {
            DatabaseExportDeletionReason::Expired => sprintf('Berkas ini sudah dihapus karena lebih dari %d jam. Buat ekspor baru untuk mengunduh isi terbaru.', DatabaseExportRules::lifetimeHours()),
            DatabaseExportDeletionReason::Replaced => 'Berkas ini sudah diganti ekspor yang lebih baru. Setiap workspace hanya menyimpan satu berkas.',
            DatabaseExportDeletionReason::DatabaseDeleted, DatabaseExportDeletionReason::DatabaseMoved => 'Berkas ini sudah dihapus karena database-nya dihapus atau dipindahkan.',
            DatabaseExportDeletionReason::Requested, DatabaseExportDeletionReason::Operator => 'Berkas ini sudah dihapus. Buat ekspor baru untuk mengunduh isi database.',
        };
    }

    private static function size(int $bytes): string
    {
        return number_format(intdiv($bytes, ByteSize::BYTES_PER_MEGABYTE), 0, ',', '.').' MB';
    }
}
