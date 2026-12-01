<?php

declare(strict_types=1);

namespace App\Data\Learn;

use App\Enums\ProjectMoveResource;

/** One personal workspace limit a moving project does not fit (ADR-026, slice A5). */
final readonly class ProjectMoveShortfallData
{
    public function __construct(
        public ProjectMoveResource $resource,
        public int $limit,
        public int $inUse,
        public int $needed,
    ) {}

    /** Indonesian, for the error message: "database (terpakai 1 dari 1, butuh 1)". */
    public function label(): string
    {
        $name = match ($this->resource) {
            ProjectMoveResource::Projects => 'proyek',
            ProjectMoveResource::ActiveContainers => 'container berjalan',
            ProjectMoveResource::WorkerContainers => 'container worker',
            ProjectMoveResource::Schedules => 'jadwal',
            ProjectMoveResource::CustomDomains => 'custom domain',
            ProjectMoveResource::Databases => 'database',
            ProjectMoveResource::DatabaseStorageMb => 'penyimpanan database (MB)',
            ProjectMoveResource::Buckets => 'bucket',
            ProjectMoveResource::BucketStorageMb => 'kuota bucket (MB)',
            ProjectMoveResource::Valkeys => 'Valkey',
            ProjectMoveResource::ValkeyMemoryMb => 'memori Valkey (MB)',
        };

        return "{$name} (terpakai {$this->inUse} dari {$this->limit}, butuh {$this->needed})";
    }

    /** @return array{resource: string, limit: int, in_use: int, needed: int} */
    public function toArray(): array
    {
        return [
            'resource' => $this->resource->value,
            'limit' => $this->limit,
            'in_use' => $this->inUse,
            'needed' => $this->needed,
        ];
    }
}
