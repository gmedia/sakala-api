<?php

declare(strict_types=1);

namespace App\Actions\Project;

use App\Exceptions\ApiToken\TokenVariableReservedException;
use App\Models\EnvironmentVariable;
use App\Models\Project;
use App\Models\User;
use App\Support\ApiToken\TokenReservedVariable;
use Illuminate\Support\Facades\DB;

final class DeleteEnvironmentVariableAction
{
    /** @throws TokenVariableReservedException when a token would delete a name that decides what runs */
    public function handle(User $actor, EnvironmentVariable $environmentVariable): void
    {
        TokenReservedVariable::ensureWritable($actor, $environmentVariable->key);

        DB::transaction(function () use ($environmentVariable): void {
            // The project row first, so concurrent variable changes recompute
            // the environment fingerprint one at a time.
            /** @var Project $project */
            $project = Project::query()->whereKey($environmentVariable->project_id)->lockForUpdate()->firstOrFail();

            $environmentVariable->delete();

            $project->refreshEnvironmentFingerprint();
            $project->config_changed_at = now()->toImmutable();
            $project->save();
        });
    }
}
