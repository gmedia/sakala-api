<?php

declare(strict_types=1);

namespace App\Actions\Project;

use App\Models\EnvironmentVariable;
use App\Models\Project;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class UpdateEnvironmentVariableAction
{
    /**
     * @throws ValidationException when a token would make a stored secret readable
     */
    public function handle(User $actor, EnvironmentVariable $variable, ?string $value, ?bool $isSecret): EnvironmentVariable
    {
        return DB::transaction(function () use ($actor, $variable, $value, $isSecret): EnvironmentVariable {
            // The project row first, so concurrent variable changes recompute
            // the environment fingerprint one at a time.
            /** @var Project $project */
            $project = Project::query()->whereKey($variable->project_id)->lockForUpdate()->firstOrFail();

            $variable->refresh();

            // A personal access token writes secrets and never reads them (api #130):
            // clearing the flag alone would return the stored value.
            if ($actor->actsThroughAccessToken() && $variable->is_secret && $isSecret === false && $value === null) {
                throw ValidationException::withMessages([
                    'is_secret' => 'Token tidak bisa membuka nilai secret yang tersimpan. Kirim value baru bersama is_secret false, atau ubah di Console.',
                ]);
            }

            $valueChanged = $value !== null && $value !== $variable->encrypted_value;

            $variable->update(array_filter([
                'encrypted_value' => $value,
                'is_secret' => $isSecret,
            ], static fn (mixed $attribute): bool => $attribute !== null));

            $project->refreshEnvironmentFingerprint();

            // `is_secret` only changes who may read it, not what a container gets.
            if ($valueChanged) {
                $project->config_changed_at = now()->toImmutable();
            }

            $project->save();

            return $variable;
        });
    }
}
