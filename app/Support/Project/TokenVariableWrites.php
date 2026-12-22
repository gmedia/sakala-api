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
 * as a change whatever the values are.
 *
 * Only token writes get an ID: a value nobody wrote through a token says
 * nothing about a guess, so there the value comparison stays, and a Console
 * session sees exactly what it did before.
 */
final class TokenVariableWrites
{
    /**
     * The write ID of each variable whose value a token wrote last or
     * earlier, by key and sorted; a variable no token wrote is left out.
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
     * Keys a token wrote since `$deployment` was created. A deployment
     * without a readable snapshot recorded none, so every token write counts.
     *
     * @param  iterable<EnvironmentVariable>  $variables  the project's variables now
     * @return list<string>
     */
    public static function since(Deployment $deployment, iterable $variables): array
    {
        $deployed = DeploymentConfigSnapshot::read($deployment->config_snapshot)['token_writes'] ?? [];

        return array_map(strval(...), array_keys(array_diff_assoc(self::of($variables), $deployed)));
    }

    /** Project::requiresRedeploy() as a token may see it: also true once a token wrote a variable since. */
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
     * Whether a token wrote a build-time variable since `$deployment`, so its
     * image must not be reused: reusing it only when the values are equal
     * would show in `build.mode`, and in how long the deployment takes.
     *
     * @param  iterable<EnvironmentVariable>  $variables  the project's variables now
     */
    public static function affectBuildSince(Deployment $deployment, Project $project, iterable $variables): bool
    {
        $written = self::since($deployment, $variables);

        return $written !== []
            && (VariableBuildPolicy::everyVariableIsBuildTime($project) || array_any($written, BuildTimeVariable::matches(...)));
    }
}
