<?php

declare(strict_types=1);

namespace App\Support\Project;

use App\Models\Deployment;
use App\Models\EnvironmentVariable;
use App\Models\Project;

/**
 * What a personal access token may learn about variables written since a
 * deployment. A token writes secrets and never reads them (api #130), so an
 * answer that compares values would confirm a guess: write it, then look
 * whether anything still differs. Every value a token writes therefore gets a
 * new `token_write_id`, also when it equals the stored one, a deployment
 * records the IDs in its DeploymentConfigSnapshot, and a differing ID counts
 * as a change whatever the values are. Once a variable has an ID, a Console
 * write renews it as well, and a variable that lost its ID (deleted and added
 * again in the Console) differs too: comparing those values would tell a
 * token whether the new secret is the one it wrote.
 *
 * A variable no token ever wrote has no ID and is compared by value, which
 * says nothing about a guess. A Console session always compares values, as
 * before.
 */
final class TokenVariableWrites
{
    /**
     * The write ID of each variable a token wrote, by key and sorted; one no
     * token wrote is left out.
     *
     * @param  iterable<EnvironmentVariable>  $variables
     * @return array<string, string>
     */
    public static function of(iterable $variables): array
    {
        $writes = [];

        foreach ($variables as $variable) {
            if ($variable->token_write_id !== null) {
                $writes[$variable->key] = $variable->token_write_id;
            }
        }

        ksort($writes, SORT_STRING);

        return $writes;
    }

    /**
     * Keys whose write ID differs from the one `$deployment` was created with.
     * A deployment without a readable snapshot recorded none, so every token
     * write counts.
     *
     * @param  iterable<EnvironmentVariable>  $variables  the project's variables now
     * @return list<string>
     */
    public static function since(Deployment $deployment, iterable $variables): array
    {
        return self::differing(DeploymentConfigSnapshot::read($deployment->config_snapshot)['token_writes'] ?? [], $variables);
    }

    /**
     * The write IDs behind `$deployment`'s `build_fingerprint`: its own, or
     * for one that ran with recorded settings (a rollback) those of the
     * deployment the fingerprint came from.
     *
     * @return array<string, string>
     */
    public static function ofBuild(Deployment $deployment): array
    {
        $snapshot = DeploymentConfigSnapshot::read($deployment->config_snapshot);

        return $snapshot['build_token_writes'] ?? $snapshot['token_writes'] ?? [];
    }

    /**
     * @param  array<string, string>  $recorded
     * @param  iterable<EnvironmentVariable>  $variables
     * @return list<string>
     */
    private static function differing(array $recorded, iterable $variables): array
    {
        $keys = [];

        foreach ($variables as $variable) {
            if ($variable->token_write_id !== ($recorded[$variable->key] ?? null)) {
                $keys[] = $variable->key;
            }
        }

        return $keys;
    }

    /** Project::requiresRedeploy() as a token may see it: also true once a write ID differs. */
    public static function requiresRedeploy(Project $project): bool
    {
        if ($project->requiresRedeploy()) {
            return true;
        }

        $active = $project->active_deployment_id === null ? null : $project->activeDeployment;

        return $active !== null
            && self::since($active, $project->loadMissing('environmentVariables')->environmentVariables) !== [];
    }

    /**
     * Whether a build-time variable has another write ID than the one
     * `$deployment`'s build fingerprint was made with (ofBuild()), so its
     * image must not be reused: reusing it only when the values are equal
     * would show in `build.mode`, and in how long the deployment takes.
     *
     * @param  iterable<EnvironmentVariable>  $variables  the project's variables now
     */
    public static function affectBuildSince(Deployment $deployment, Project $project, iterable $variables): bool
    {
        $written = self::differing(self::ofBuild($deployment), $variables);

        return $written !== []
            && (VariableBuildPolicy::everyVariableIsBuildTime($project) || array_any($written, BuildTimeVariable::matches(...)));
    }
}
