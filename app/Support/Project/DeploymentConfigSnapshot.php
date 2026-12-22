<?php

declare(strict_types=1);

namespace App\Support\Project;

use App\Enums\PendingResourceType;
use App\Enums\PendingSettingChange;
use App\Models\Deployment;
use App\Models\EnvironmentVariable;
use App\Models\Project;
use App\Models\ProjectProcess;
use App\Support\Runtime\RuntimeFeatures;
use Illuminate\Database\Eloquent\Model;

/**
 * The deploy-relevant configuration of DeploymentConfigFingerprint::forProject(),
 * recorded part by part instead of as one value: each setting, each variable
 * by key, each worker process by name, and each attached resource with its ID.
 * A deployment stores it as `config_snapshot` when it is created, and
 * PendingChangesPresenter compares it with the project's current one to name
 * what a redeploy would apply.
 *
 * Never holds a variable's value: each variable and each process is signed
 * with DeploymentConfigFingerprint::forPart(), bound to the project, so a
 * secret cannot be read or guessed from it, nor matched with another
 * project's. The resources keep their ID and the project's fingerprint of them.
 * The settings are kept as they are: none is a secret, and anyone who can read
 * the project already reads them on it. Rotating APP_KEY therefore changes the
 * variable and process parts only, and the next comparison names each of them
 * once; settings and resources compare as before.
 *
 * Worker processes are recorded only while RuntimeFeatures::workersEnabled(),
 * and the Valkey store only while RuntimeFeatures::valkeyEnabled(), as the
 * fingerprint counts them.
 *
 * `token_writes` holds the write IDs of the variables a personal access token
 * wrote (TokenVariableWrites), and is absent when there are none.
 * `build_token_writes` is set only on a deployment that ran with recorded
 * settings: the write IDs of the deployment its build fingerprint came from.
 *
 * @phpstan-type ResourcePart array{id: string, fingerprint: string}
 * @phpstan-type Snapshot array{
 *     version: int,
 *     settings: array<string, string|int|null>,
 *     variables: array<string, string>,
 *     processes: array<string, string>,
 *     resources: array<string, ResourcePart|null>,
 *     token_writes?: array<string, string>,
 *     build_token_writes?: array<string, string>
 * }
 */
final class DeploymentConfigSnapshot
{
    /** Raised when the shape changes, so an older snapshot is never compared with a newer one. */
    public const VERSION = 2;

    /**
     * @param  iterable<EnvironmentVariable>  $variables  the project's variables, as loaded for the payload
     * @param  Deployment|null  $buildSource  the deployment whose recorded settings and build fingerprint the new one runs with, if any
     * @return Snapshot
     */
    public static function forProject(Project $project, iterable $variables, ?Deployment $buildSource = null): array
    {
        $tokenWrites = TokenVariableWrites::of($variables);

        return [
            'version' => self::VERSION,
            'settings' => self::settings($project),
            'variables' => self::variables((string) $project->getKey(), $variables),
            'processes' => RuntimeFeatures::workersEnabled()
                ? self::processes((string) $project->getKey(), $project->loadMissing('processes')->processes)
                : [],
            'resources' => [
                PendingResourceType::Database->value => self::resource(
                    $project->loadMissing('databases')->databases->first(),
                    $project->database_fingerprint,
                ),
                PendingResourceType::Bucket->value => self::resource(
                    $project->loadMissing('buckets')->buckets->first(),
                    $project->bucket_fingerprint,
                ),
                PendingResourceType::Valkey->value => RuntimeFeatures::valkeyEnabled()
                    ? self::resource($project->loadMissing('valkeys')->valkeys->first(), $project->valkey_fingerprint)
                    : null,
            ],
            ...($tokenWrites === [] ? [] : ['token_writes' => $tokenWrites]),
            ...($buildSource === null ? [] : ['build_token_writes' => TokenVariableWrites::ofBuild($buildSource)]),
        ];
    }

    /**
     * The stored snapshot when it has this version's shape, else null: a
     * deployment from before snapshots, or from another version (version 1
     * signed its parts without the project and its settings too).
     *
     * @param  array<array-key, mixed>|null  $stored
     * @return Snapshot|null
     */
    public static function read(?array $stored): ?array
    {
        if ($stored === null || ($stored['version'] ?? null) !== self::VERSION) {
            return null;
        }

        foreach (['settings', 'variables', 'processes', 'resources'] as $part) {
            if (! is_array($stored[$part] ?? null)) {
                return null;
            }
        }

        /** @var Snapshot $stored */
        return $stored;
    }

    /**
     * The settings DeploymentConfigFingerprint::forProject() covers, with the
     * same values, unsigned: the release command only when the project has one.
     *
     * @return array<string, string|int|null>
     */
    private static function settings(Project $project): array
    {
        return [
            PendingSettingChange::Branch->value => $project->branch,
            PendingSettingChange::Port->value => $project->effectivePort(),
            PendingSettingChange::BuildCommand->value => $project->build_command,
            PendingSettingChange::StartCommand->value => $project->start_command,
            PendingSettingChange::ReleaseCommand->value => $project->hasReleaseCommand() ? $project->release_command : null,
            PendingSettingChange::RootDirectory->value => $project->root_directory,
            PendingSettingChange::Replicas->value => $project->replicas,
        ];
    }

    /**
     * Each key with its plaintext value signed, never the ciphertext, as in
     * DeploymentConfigFingerprint::forEnvironment().
     *
     * @param  iterable<EnvironmentVariable>  $variables
     * @return array<string, string>
     */
    private static function variables(string $projectId, iterable $variables): array
    {
        $parts = [];

        foreach ($variables as $variable) {
            $parts[$variable->key] = DeploymentConfigFingerprint::forPart($projectId, [$variable->key, (string) $variable->encrypted_value]);
        }

        ksort($parts, SORT_STRING);

        return $parts;
    }

    /**
     * What DeploymentConfigFingerprint::forProcesses() covers, per process.
     *
     * @param  iterable<ProjectProcess>  $processes
     * @return array<string, string>
     */
    private static function processes(string $projectId, iterable $processes): array
    {
        $parts = [];

        foreach ($processes as $process) {
            $parts[$process->name] = DeploymentConfigFingerprint::forPart(
                $projectId,
                [$process->name, $process->command, $process->replicas, $process->memory_mb, $process->cpu_millis],
            );
        }

        ksort($parts, SORT_STRING);

        return $parts;
    }

    /**
     * The attached resource's ID and the project's fingerprint of it, so a
     * replacement and a rotation can be told apart. Null without one.
     *
     * @return ResourcePart|null
     */
    private static function resource(?Model $resource, ?string $fingerprint): ?array
    {
        if ($resource === null || $fingerprint === null) {
            return null;
        }

        return ['id' => (string) $resource->getKey(), 'fingerprint' => $fingerprint];
    }
}
