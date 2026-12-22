<?php

declare(strict_types=1);

namespace App\Actions\Project;

use App\Data\Project\EnvironmentVariableData;
use App\Exceptions\ApiToken\TokenVariableReservedException;
use App\Models\EnvironmentVariable;
use App\Models\Project;
use App\Models\User;
use App\Support\ApiToken\TokenReservedVariable;
use Illuminate\Support\Facades\DB;

final class CreateEnvironmentVariableAction
{
    /** @throws TokenVariableReservedException when a token would create a name that decides what runs */
    public function handle(User $actor, EnvironmentVariableData $data): EnvironmentVariable
    {
        TokenReservedVariable::ensureWritable($actor, $data->key);

        return DB::transaction(function () use ($actor, $data): EnvironmentVariable {
            // The project row first, so concurrent variable changes recompute
            // the environment fingerprint one at a time.
            /** @var Project $project */
            $project = Project::query()->whereKey($data->projectId)->lockForUpdate()->firstOrFail();

            $variable = new EnvironmentVariable([
                'project_id' => $project->id,
                'key' => $data->key,
                'encrypted_value' => $data->value,
                'is_secret' => $data->isSecret,
            ]);

            if ($actor->actsThroughAccessToken()) {
                $variable->markWrittenByToken();
            }

            $variable->save();

            $project->refreshEnvironmentFingerprint();
            $project->config_changed_at = now()->toImmutable();
            $project->save();

            return $variable;
        });
    }
}
