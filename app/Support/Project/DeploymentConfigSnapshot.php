<?php

declare(strict_types=1);

namespace App\Support\Project;

use App\Enums\PendingResourceType;
use App\Enums\PendingSettingChange;
use App\Models\EnvironmentVariable;
use App\Models\Project;
use App\Models\ProjectProcess;
use App\Support\Runtime\RuntimeFeatures;
use Illuminate\Database\Eloquent\Model;

/**
 * The deploy-relevant configuration of DeploymentConfigFingerprint::forProject(),
 * signed part by part instead of as one value: each setting, each variable by
 * key, each worker process by name, and each attached resource with its ID. A
 * deployment stores it as `config_snapshot` when it is created, and
 * PendingChangesPresenter compares it with the project's current one to name
 * what a redeploy would apply.
 *
 * Holds variable and process names and resource IDs, never a value: every part
 * is signed with DeploymentConfigFingerprint::forPart(), so a secret cannot be
 * read or guessed from it. Rotating APP_KEY changes every part, like the
 * fingerprints, and the next comparison names every variable once.
 *
 * Worker processes are recorded only while RuntimeFeatures::workersEnabled(),
 * and the Valkey store only while RuntimeFeatures::valkeyEnabled(), as the
 * fingerprint counts them.
 *
 * @phpstan-type ResourcePart array{id: string, fingerprint: string}
 * @phpstan-type Snapshot array{
 *     version: int,
 *     settings: array<string, string>,
 *     variables: array<string, string>,
 *     processes: array<string, string>,
 *     resources: array<string, ResourcePart|null>
 * }
 */
final class DeploymentConfigSnapshot
{
    /** Raised when the shape changes, so an older snapshot is never compared with a newer one. */
    public const VERSION = 1;

    /**
     * @param  iterable<EnvironmentVariable>  $variables  the project's variables, as loaded for the payload
     * @return Snapshot
     */
    public static function forProject(Project $project, iterable $variables): array
    {
        return [
            'version' => self::VERSION,
            'settings' => self::settings($project),
            'variables' => self::variables($variables),
            'processes' => RuntimeFeatures::workersEnabled()
                ? self::processes($project->loadMissing('processes')->processes)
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
        ];
    }

    /**
     * The stored snapshot when it has this version's shape, else null: a
     * deployment from before snapshots, or from another version.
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
     * same values: the release command only when the project has one.
     *
     * @return array<string, string>
     */
    private static function settings(Project $project): array
    {
        $values = [
            PendingSettingChange::Branch->value => $project->branch,
            PendingSettingChange::Port->value => $project->effectivePort(),
            PendingSettingChange::BuildCommand->value => $project->build_command,
            PendingSettingChange::StartCommand->value => $project->start_command,
            PendingSettingChange::ReleaseCommand->value => $project->hasReleaseCommand() ? $project->release_command : null,
            PendingSettingChange::RootDirectory->value => $project->root_directory,
            PendingSettingChange::Replicas->value => $project->replicas,
        ];

        return array_map(
            static fn (mixed $value): string => DeploymentConfigFingerprint::forPart([$value]),
            $values,
        );
    }

    /**
     * Each key with its plaintext value signed, never the ciphertext, as in
     * DeploymentConfigFingerprint::forEnvironment().
     *
     * @param  iterable<EnvironmentVariable>  $variables
     * @return array<string, string>
     */
    private static function variables(iterable $variables): array
    {
        $parts = [];

        foreach ($variables as $variable) {
            $parts[$variable->key] = DeploymentConfigFingerprint::forPart([$variable->key, (string) $variable->encrypted_value]);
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
    private static function processes(iterable $processes): array
    {
        $parts = [];

        foreach ($processes as $process) {
            $parts[$process->name] = DeploymentConfigFingerprint::forPart(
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
