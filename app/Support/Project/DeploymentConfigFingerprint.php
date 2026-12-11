<?php

declare(strict_types=1);

namespace App\Support\Project;

use App\Models\EnvironmentVariable;
use App\Models\ManagedBucket;
use App\Models\ManagedDatabase;
use App\Models\ManagedValkey;
use App\Models\Project;
use App\Models\ProjectProcess;
use App\Support\Runtime\RuntimeFeatures;

/**
 * The one definition of what is deploy-relevant: what the next deployment
 * receives that the serving one may not have. A deployment stores the
 * fingerprint of the project it was created from, and `redeploy_required`
 * compares it with the project's current one, so changing a value and
 * changing it back asks for nothing.
 *
 * Deploy-relevant: the branch, the effective port (what `container_port`
 * gets, so a newly detected port counts while none is configured), the build,
 * start, and release commands, the root directory, the project's `replicas`
 * setting, the environment variables' keys and values, and the attached
 * managed database's and bucket's credentials, the worker process
 * definitions (ADR-022), and the attached Valkey store's network, address,
 * and password (ADR-023) while SAKALA_VALKEY_ENABLED is on. Not: the name, thumbnail, auto-deploy,
 * region, or `is_secret`. Resources are requested per deployment, not stored
 * on the project. The database node's address and the bucket endpoint and
 * region are not either: it comes from a
 * heartbeat at deploy time, and a node that moves needs a redeploy anyway.
 *
 * Both fingerprints are HMAC-SHA256 keyed with APP_KEY, because environment
 * values are secrets and a bare hash of a short one can be guessed from a
 * database dump. Rotating APP_KEY therefore changes every environment
 * fingerprint and shows one needless redeploy hint per project; that is
 * acceptable, since the environment values need the key anyway.
 *
 * The build fingerprint (forBuild()) is a narrower definition: what changes
 * the image a build produces, so a deployment whose build fingerprint and
 * commit match the live one may reuse its image.
 *
 * DeploymentConfigSnapshot records the same parts one by one, so
 * `pending_changes` can name the part that differs.
 */
final class DeploymentConfigFingerprint
{
    private const ALGORITHM = 'sha256';

    /** Leads the build fingerprint's input, so it never equals another fingerprint over the same values. */
    private const BUILD_SCOPE = 'build';

    /**
     * Leads it instead when every project variable is build-time
     * (VariableBuildPolicy), so it never equals the plain-server fingerprint
     * over the same values.
     */
    private const BUILD_ALL_VARIABLES_SCOPE = 'build:all-variables';

    /** Leads a part's input (forPart()), so a part never equals a fingerprint over the same values. */
    private const PART_SCOPE = 'part';

    /**
     * Pure: reads only the project's own attributes, so a list of projects
     * needs no extra query. `environment_fingerprint` must be current, which
     * the environment variable actions and CreateDeploymentAction ensure.
     */
    public static function forProject(Project $project): string
    {
        return self::sign([
            $project->branch,
            $project->effectivePort(),
            $project->build_command,
            $project->start_command,
            $project->root_directory,
            $project->replicas,
            $project->environment_fingerprint,
            // Appended only when set, so a project without one keeps the
            // fingerprint its deployments stored before the field existed.
            ...($project->hasReleaseCommand() ? [$project->release_command] : []),
            // Same for an attached database: detaching it gives back the
            // fingerprint of before it was attached.
            ...($project->database_fingerprint !== null ? ['database', $project->database_fingerprint] : []),
            // And for an attached bucket.
            ...($project->bucket_fingerprint !== null ? ['bucket', $project->bucket_fingerprint] : []),
            // And for worker definitions, while the next deployment would
            // carry them (ADR-022).
            ...($project->processes_fingerprint !== null && RuntimeFeatures::workersEnabled() ? ['processes', $project->processes_fingerprint] : []),
            // And for an attached Valkey store, while the next deployment
            // would carry it (ADR-023).
            ...($project->valkey_fingerprint !== null && RuntimeFeatures::valkeyEnabled() ? ['valkey', $project->valkey_fingerprint] : []),
        ]);
    }

    /**
     * What the worker definitions hand a deployment, sorted by name: name,
     * command, replicas, and resources. Null without any, so deleting the
     * last one gives back the fingerprint of before.
     *
     * @param  iterable<ProjectProcess>  $processes
     */
    public static function forProcesses(iterable $processes): ?string
    {
        $items = [];

        foreach ($processes as $process) {
            $items[$process->name] = [$process->name, $process->command, $process->replicas, $process->memory_mb, $process->cpu_millis];
        }

        if ($items === []) {
            return null;
        }

        ksort($items, SORT_STRING);

        return self::sign(array_values($items));
    }

    /**
     * What an attached bucket hands a deployment: its identity, name on the
     * node, access key ID, and secret, so attaching, detaching, and rotating
     * the key all change it. The endpoint and region are left out, like the
     * database endpoint. Null without a bucket.
     */
    public static function forBucket(?ManagedBucket $bucket): ?string
    {
        if ($bucket === null) {
            return null;
        }

        return self::sign([$bucket->id, $bucket->s3_bucket, $bucket->access_key_id, (string) $bucket->secret_access_key]);
    }

    /**
     * What an attached Valkey store hands a deployment: its identity,
     * network, address, port, and password, so attaching, detaching, and
     * rotating all change it. The address comes from CreateValkey's result,
     * not a heartbeat, so it counts. Null without a store.
     */
    public static function forValkey(?ManagedValkey $valkey): ?string
    {
        if ($valkey === null) {
            return null;
        }

        return self::sign([$valkey->id, $valkey->network, $valkey->host, $valkey->port, (string) $valkey->password]);
    }

    /**
     * What an attached database hands a deployment: its identity, names, and
     * password, so attaching, detaching, and rotating the password all change
     * it. Null without a database.
     */
    public static function forDatabase(?ManagedDatabase $database): ?string
    {
        if ($database === null) {
            return null;
        }

        return self::sign([$database->id, $database->pg_database, $database->pg_role, (string) $database->password]);
    }

    /**
     * Keys and plaintext values sorted by key, never the ciphertext: it is
     * different on every write, and reverting a value must give the same
     * fingerprint.
     *
     * @param  iterable<EnvironmentVariable>  $variables
     */
    public static function forEnvironment(iterable $variables): string
    {
        $pairs = [];

        foreach ($variables as $variable) {
            $pairs[$variable->key] = [$variable->key, (string) $variable->encrypted_value];
        }

        ksort($pairs, SORT_STRING);

        return self::sign(array_values($pairs));
    }

    /**
     * What decides the image a build produces: the root directory, the build
     * command, the start command (Railpack bakes it into the image), and the
     * build-time variables with their plaintext values, sorted by key. An
     * empty command counts as none, as in the payload. Stored as
     * `deployments.build_fingerprint` and compared by
     * PlanDeploymentBuildAction. Pass the project variables already loaded for
     * the payload, so both see the same values; an attached database's
     * connection variables are not among them, so they never count.
     *
     * Which variables are build-time is VariableBuildPolicy's call: all of
     * them, under their own scope marker, for a static site, a prerendering
     * framework, or an unknown stack; otherwise only BuildTimeVariable's, with
     * exactly the input of v0.9.0, so live plain-server deployments keep
     * matching.
     *
     * @param  iterable<EnvironmentVariable>  $variables
     */
    public static function forBuild(Project $project, iterable $variables): string
    {
        return self::build($project, $variables, VariableBuildPolicy::everyVariableIsBuildTime($project));
    }

    /**
     * What forBuild() gives the same project and variables while it has no
     * usable inspection (VariableBuildPolicy rule 5): every variable under its
     * own scope marker. A static site and a prerendering framework get this
     * value too, which is why the two can only be told apart by inspection.
     *
     * @param  iterable<EnvironmentVariable>  $variables
     */
    public static function forBuildWithoutInspection(Project $project, iterable $variables): string
    {
        return self::build($project, $variables, true);
    }

    /** @param  iterable<EnvironmentVariable>  $variables */
    private static function build(Project $project, iterable $variables, bool $everyVariable): string
    {
        $pairs = [];

        foreach ($variables as $variable) {
            if ($everyVariable || BuildTimeVariable::matches($variable->key)) {
                $pairs[$variable->key] = [$variable->key, (string) $variable->encrypted_value];
            }
        }

        ksort($pairs, SORT_STRING);

        return self::sign([
            $everyVariable ? self::BUILD_ALL_VARIABLES_SCOPE : self::BUILD_SCOPE,
            self::presentOrNull($project->root_directory),
            self::presentOrNull($project->build_command),
            self::presentOrNull($project->start_command),
            array_values($pairs),
        ]);
    }

    /**
     * One part of a project's configuration, signed like the fingerprints,
     * for DeploymentConfigSnapshot: equal parts of the same project give equal
     * strings, and a short secret value cannot be guessed from it.
     *
     * The project's ID leads the input, so the same key and value in two
     * projects never give the same string: a database dump cannot show which
     * projects share a secret, and one's own project cannot confirm a guess
     * at another's. The input is enough; a key derived per project would bind
     * the same way with more to get wrong.
     *
     * @param  list<mixed>  $canonical
     */
    public static function forPart(string $projectId, array $canonical): string
    {
        return self::sign([self::PART_SCOPE, $projectId, ...$canonical]);
    }

    private static function presentOrNull(?string $value): ?string
    {
        return $value === null || $value === '' ? null : $value;
    }

    /** @param  list<mixed>  $canonical */
    private static function sign(array $canonical): string
    {
        return hash_hmac(
            self::ALGORITHM,
            json_encode($canonical, JSON_THROW_ON_ERROR),
            (string) config('app.key'),
        );
    }
}
