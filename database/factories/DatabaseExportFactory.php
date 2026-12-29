<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\DatabaseExportStatus;
use App\Models\DatabaseExport;
use App\Models\ManagedDatabase;
use App\Services\Database\DatabaseExportRules;
use App\Services\Database\DatabaseExportStorage;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A ready export of a new database, unless a test names one.
 *
 * @extends Factory<DatabaseExport>
 */
class DatabaseExportFactory extends Factory
{
    protected $model = DatabaseExport::class;

    public function definition(): array
    {
        $expiresAt = now()->addHours(DatabaseExportRules::DEFAULT_LIFETIME_HOURS)->toImmutable();

        return [
            'database_id' => ManagedDatabase::factory(),
            'status' => DatabaseExportStatus::Ready,
            'object_key' => DatabaseExportStorage::newKey($expiresAt),
            'size_bytes' => 1_048_576,
            'sha256' => hash('sha256', 'dump'),
            'started_at' => now(),
            'ready_at' => now(),
            'expires_at' => $expiresAt,
        ];
    }

    public function of(ManagedDatabase $database): static
    {
        return $this->state(fn (): array => ['database_id' => $database->id, 'workspace_id' => $database->workspace_id]);
    }

    public function queued(): static
    {
        return $this->state(fn (): array => [
            'status' => DatabaseExportStatus::Queued,
            'size_bytes' => null,
            'sha256' => null,
            'started_at' => null,
            'ready_at' => null,
        ]);
    }
}
