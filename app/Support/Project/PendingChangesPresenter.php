<?php

declare(strict_types=1);

namespace App\Support\Project;

use App\Enums\PendingResourceChange;
use App\Enums\PendingResourceType;
use App\Enums\PendingSettingChange;
use App\Models\Project;
use App\Support\Runtime\RuntimeFeatures;

/**
 * `pending_changes` of ProjectResource: what a redeploy would apply, as the
 * difference between the active deployment's DeploymentConfigSnapshot and the
 * project's current one. Names and kinds only, never a value.
 *
 * Null while `redeploy_required` is false, when the active deployment has no
 * snapshot of this version (created before this feature shipped), and when
 * every list is empty, as after SAKALA_WORKERS_ENABLED or
 * SAKALA_VALKEY_ENABLED is turned off with a process or store deployed: the
 * fingerprint still differs, but nothing nameable does. The Console then
 * shows the plain notice. Like `redeploy_required`, a change set back to its
 * old value is no longer listed. Decrypts the project's variables to sign
 * them, so only the one-project resource carries it, and only while a
 * redeploy is required.
 *
 * @phpstan-import-type Snapshot from DeploymentConfigSnapshot
 *
 * @phpstan-type NameChanges array{added: list<string>, changed: list<string>, removed: list<string>}
 * @phpstan-type PendingChanges array{
 *     deployment_id: string,
 *     deployment_sequence: int,
 *     variables: NameChanges,
 *     settings: list<PendingSettingChange>,
 *     processes: NameChanges,
 *     resources: list<array{type: PendingResourceType, change: PendingResourceChange}>
 * }
 */
final class PendingChangesPresenter
{
    /**
     * With `$forToken`, for a request made with a personal access token, a
     * variable a token wrote since the active deployment is listed as changed
     * whatever its value, so the answer never confirms a guess
     * (TokenVariableWrites).
     *
     * @return PendingChanges|null
     */
    public static function present(Project $project, bool $forToken = false): ?array
    {
        if (! ($forToken ? TokenVariableWrites::requiresRedeploy($project) : $project->requiresRedeploy())) {
            return null;
        }

        $deployment = $project->activeDeployment;
        $deployed = DeploymentConfigSnapshot::read($deployment?->config_snapshot);

        if ($deployment === null || $deployed === null) {
            return null;
        }

        $current = DeploymentConfigSnapshot::forProject(
            $project,
            $project->loadMissing('environmentVariables')->environmentVariables,
        );

        $variables = self::names($deployed['variables'], $current['variables']);

        if ($forToken) {
            $rewritten = array_intersect(
                TokenVariableWrites::since($deployment, $project->environmentVariables),
                array_map(strval(...), array_keys($deployed['variables'])),
            );
            $variables['changed'] = self::sorted(array_unique([...$variables['changed'], ...$rewritten]));
        }

        $settings = self::settings($deployed['settings'], $current['settings']);
        $processes = RuntimeFeatures::workersEnabled()
            ? self::names($deployed['processes'], $current['processes'])
            : self::names([], []);
        $resources = self::resources($deployed['resources'], $current['resources']);

        if (self::isEmpty($variables) && $settings === [] && self::isEmpty($processes) && $resources === []) {
            return null;
        }

        return [
            'deployment_id' => $deployment->id,
            'deployment_sequence' => $deployment->sequence,
            'variables' => $variables,
            'settings' => $settings,
            'processes' => $processes,
            'resources' => $resources,
        ];
    }

    /** @param  NameChanges  $changes */
    private static function isEmpty(array $changes): bool
    {
        return $changes['added'] === [] && $changes['changed'] === [] && $changes['removed'] === [];
    }

    /**
     * Names added, changed, and removed between two signed maps, each sorted.
     *
     * @param  array<string, string>  $before
     * @param  array<string, string>  $after
     * @return NameChanges
     */
    private static function names(array $before, array $after): array
    {
        $added = array_keys(array_diff_key($after, $before));
        $removed = array_keys(array_diff_key($before, $after));
        $changed = array_keys(array_filter(
            array_intersect_key($after, $before),
            static fn (string $part, string $name): bool => ! hash_equals($before[$name], $part),
            ARRAY_FILTER_USE_BOTH,
        ));

        return [
            'added' => self::sorted($added),
            'changed' => self::sorted($changed),
            'removed' => self::sorted($removed),
        ];
    }

    /**
     * In PendingSettingChange's order, so the list reads the same every time.
     *
     * @param  array<string, string|int|null>  $before
     * @param  array<string, string|int|null>  $after
     * @return list<PendingSettingChange>
     */
    private static function settings(array $before, array $after): array
    {
        return array_values(array_filter(
            PendingSettingChange::cases(),
            static fn (PendingSettingChange $setting): bool => ($before[$setting->value] ?? null) !== ($after[$setting->value] ?? null),
        ));
    }

    /**
     * @param  array<string, array{id: string, fingerprint: string}|null>  $before
     * @param  array<string, array{id: string, fingerprint: string}|null>  $after
     * @return list<array{type: PendingResourceType, change: PendingResourceChange}>
     */
    private static function resources(array $before, array $after): array
    {
        $changes = [];

        foreach (PendingResourceType::cases() as $type) {
            if ($type === PendingResourceType::Valkey && ! RuntimeFeatures::valkeyEnabled()) {
                continue;
            }

            $change = self::resourceChange($before[$type->value] ?? null, $after[$type->value] ?? null);

            if ($change !== null) {
                $changes[] = ['type' => $type, 'change' => $change];
            }
        }

        return $changes;
    }

    /**
     * @param  array{id: string, fingerprint: string}|null  $before
     * @param  array{id: string, fingerprint: string}|null  $after
     */
    private static function resourceChange(?array $before, ?array $after): ?PendingResourceChange
    {
        return match (true) {
            $before === null && $after === null => null,
            $before === null => PendingResourceChange::Attached,
            $after === null => PendingResourceChange::Detached,
            $before['id'] !== $after['id'] => PendingResourceChange::Replaced,
            ! hash_equals($before['fingerprint'], $after['fingerprint']) => PendingResourceChange::Updated,
            default => null,
        };
    }

    /**
     * @param  array<int, int|string>  $names
     * @return list<string>
     */
    private static function sorted(array $names): array
    {
        $names = array_map(strval(...), $names);
        sort($names, SORT_STRING);

        return $names;
    }
}
