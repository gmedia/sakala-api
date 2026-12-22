<?php

declare(strict_types=1);

namespace App\Actions\Project;

use App\Exceptions\ApiToken\TokenVariableReservedException;
use App\Models\EnvironmentVariable;
use App\Models\Project;
use App\Models\User;
use App\Support\ApiToken\TokenReservedVariable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class UpdateEnvironmentVariableAction
{
    /**
     * @throws ValidationException when a token would make a stored secret readable
     * @throws TokenVariableReservedException when a token would change a name that decides what runs
     */
    public function handle(User $actor, EnvironmentVariable $variable, ?string $value, ?bool $isSecret): EnvironmentVariable
    {
        // The key of a variable never changes, so this needs no lock.
        TokenReservedVariable::ensureWritable($actor, $variable->key);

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

            // A token's write always counts as a change: whether it did would
            // confirm a guess (TokenVariableWrites).
            $writtenByToken = $value !== null && $actor->actsThroughAccessToken();
            $valueChanged = $writtenByToken || ($value !== null && $value !== $variable->encrypted_value);

            // A Console write over a token's value renews the ID too: a token
            // would otherwise learn whether it equals what the token wrote.
            if ($writtenByToken || ($value !== null && $variable->token_write_id !== null)) {
                $variable->renewTokenWriteId();
                // Shown to the token as well, so it moves whatever the value.
                $project->updated_at = now()->toImmutable();
            }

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
