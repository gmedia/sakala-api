<?php

declare(strict_types=1);

namespace App\Enums;

/** What a workspace, or one of its buckets or Valkey stores, has a limit for. */
enum WorkspaceQuota: string
{
    case Projects = 'projects';

    case ActiveContainers = 'active_containers';

    /** Part of ActiveContainers, with a limit of its own (ADR-022). */
    case WorkerContainers = 'worker_containers';

    case Schedules = 'schedules';

    case CustomDomains = 'custom_domains';

    /** Deployments queued or running at once. */
    case ActiveDeployments = 'active_deployments';

    /** Deployments that built an image in the last 60 minutes. */
    case BuildsPerHour = 'builds_per_hour';

    case Databases = 'databases';

    /** Size of all databases together. */
    case DatabaseStorage = 'database_storage';

    case Buckets = 'buckets';

    /** Sum of the bucket quotas: allocated, not used. */
    case BucketAllocation = 'bucket_allocation';

    /** What one bucket holds, of its own quota. */
    case BucketUsage = 'bucket_usage';

    case Valkeys = 'valkeys';

    /** Sum of the store sizes: allocated, not used. */
    case ValkeyAllocation = 'valkey_allocation';

    /** What one store holds, of its own `maxmemory`. */
    case ValkeyUsage = 'valkey_usage';

    /** Whether the figures are bytes; else they are a count. */
    public function isBytes(): bool
    {
        return match ($this) {
            self::DatabaseStorage, self::BucketAllocation, self::BucketUsage, self::ValkeyAllocation, self::ValkeyUsage => true,
            default => false,
        };
    }

    /**
     * Whether quotas:check tells about it. Not deployments and builds, which
     * have moved on before anyone reads it, and not allocations: reserving all of one is
     * ordinary use.
     */
    public function isNoticed(): bool
    {
        return match ($this) {
            self::ActiveDeployments, self::BuildsPerHour, self::BucketAllocation, self::ValkeyAllocation => false,
            default => true,
        };
    }

    /**
     * Whether that is also said in the app. databases:enforce-storage-quota
     * already does both levels of database storage, buckets:check-usage and
     * valkeys:check-usage only the warning of theirs.
     */
    public function isNoticedInApp(QuotaLevel $level): bool
    {
        return match ($this) {
            self::DatabaseStorage => false,
            self::BucketUsage, self::ValkeyUsage => $level === QuotaLevel::Reached,
            default => $this->isNoticed(),
        };
    }

    /** As it reads in a sentence. */
    public function label(): string
    {
        return match ($this) {
            self::Projects => 'proyek',
            self::ActiveContainers => 'container berjalan',
            self::WorkerContainers => 'container worker',
            self::Schedules => 'jadwal aktif',
            self::CustomDomains => 'custom domain',
            self::ActiveDeployments => 'deployment berjalan',
            self::BuildsPerHour => 'build per jam',
            self::Databases => 'database',
            self::DatabaseStorage => 'penyimpanan database',
            self::Buckets => 'bucket',
            self::BucketAllocation => 'alokasi bucket',
            self::BucketUsage => 'isi bucket',
            self::Valkeys => 'Valkey',
            self::ValkeyAllocation => 'alokasi Valkey',
            self::ValkeyUsage => 'memory Valkey',
        };
    }

    /** What stops working at the limit. */
    public function consequence(): string
    {
        return match ($this) {
            self::Projects => 'Saat penuh, proyek baru tidak bisa dibuat.',
            self::ActiveContainers => 'Saat penuh, proyek lain tidak bisa di-deploy dan proyek yang tidur tidak bisa bangun.',
            self::WorkerContainers => 'Saat penuh, deployment yang menambah worker ditolak.',
            self::Schedules => 'Saat penuh, jadwal lain tidak bisa diaktifkan.',
            self::CustomDomains => 'Saat penuh, domain baru tidak bisa ditambahkan.',
            self::ActiveDeployments => 'Saat penuh, deployment baru ditolak sampai yang berjalan selesai.',
            self::BuildsPerHour => 'Saat penuh, deployment yang mem-build ditolak sampai jendela satu jamnya lewat.',
            self::Databases => 'Saat penuh, database baru tidak bisa dibuat.',
            self::DatabaseStorage => 'Saat penuh, semua database di workspace ini dikunci sampai pemakaiannya turun atau kuotanya dinaikkan.',
            self::Buckets, self::BucketAllocation => 'Saat penuh, bucket baru tidak bisa dibuat.',
            self::BucketUsage => 'Saat penuh, upload baru ditolak sampai ada berkas yang dihapus atau kuotanya dinaikkan.',
            self::Valkeys, self::ValkeyAllocation => 'Saat penuh, Valkey baru tidak bisa dibuat.',
            self::ValkeyUsage => 'Saat penuh, Valkey ini menolak tulisan baru (termasuk job antrean) sampai ada data yang dihapus atau ukurannya diperbesar.',
        };
    }
}
