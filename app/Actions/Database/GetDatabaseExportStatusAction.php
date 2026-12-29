<?php

declare(strict_types=1);

namespace App\Actions\Database;

use App\Data\Database\DatabaseExportStatusData;
use App\Models\DatabaseExport;
use App\Models\ManagedDatabase;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Database\DatabaseExportEligibility;
use Illuminate\Support\Facades\Gate;

/** The newest export of a database, and whether another may be asked for now. */
final class GetDatabaseExportStatusAction
{
    public function __construct(
        private readonly DatabaseExportEligibility $eligibility,
    ) {}

    public function handle(User $user, Workspace $workspace, ManagedDatabase $database): DatabaseExportStatusData
    {
        $export = $database->exports()
            ->with(['requester:id,name', 'linkTaker:id,name'])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->first();

        $canRequest = Gate::forUser($user)->allows('create', [DatabaseExport::class, $database]);

        return new DatabaseExportStatusData(
            export: $export,
            refusal: ($canRequest ? $this->eligibility->accountRefusal($user, $workspace) : null)
                ?? $this->eligibility->refusal($database->loadMissing('node'), $workspace),
            canRequest: $canRequest,
            canDelete: $export !== null && Gate::forUser($user)->allows('delete', [$export, $database]),
        );
    }
}
