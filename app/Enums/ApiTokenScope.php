<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * What a personal access token may do (api #130), stored in Sanctum's
 * `abilities` column. A token never does more than its user's role in the
 * token's workspace allows: creating one with a scope above that role is
 * refused, and policies read the role again on every request, so a demotion
 * takes effect at once. No scope reads a secret value, manages tokens, or
 * carries admin powers.
 */
enum ApiTokenScope: string
{
    /** List and show projects, deployments, deployment events, and uptime. */
    case ProjectsRead = 'projects:read';

    /** Build logs and runtime log search. Kept apart: log redaction is imperfect. */
    case LogsRead = 'logs:read';

    /** Deploy or redeploy, roll back, and cancel. */
    case Deploy = 'deploy';

    /** Variable names, `is_secret`, and non-secret values. */
    case VariablesRead = 'variables:read';

    /** Create, update, and delete variables; a secret can be written, never read back. */
    case VariablesWrite = 'variables:write';

    /** The lowest workspace role that may hold this scope. */
    public function minimumRole(): WorkspaceRole
    {
        return match ($this) {
            self::ProjectsRead, self::LogsRead, self::VariablesRead => WorkspaceRole::Viewer,
            self::Deploy, self::VariablesWrite => WorkspaceRole::Member,
        };
    }

    public function allowedFor(WorkspaceRole $role): bool
    {
        return $this->minimumRole() === WorkspaceRole::Viewer || $role->managesProjects();
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(static fn (self $scope): string => $scope->value, self::cases());
    }

    /**
     * The scopes of `$scopes` that `$role` may not hold, in declaration order.
     *
     * @param  list<self>  $scopes
     * @return list<self>
     */
    public static function notAllowedFor(array $scopes, WorkspaceRole $role): array
    {
        return array_values(array_filter(self::cases(), static fn (self $scope): bool => in_array($scope, $scopes, true) && ! $scope->allowedFor($role)));
    }

    /**
     * Known scopes of a stored `abilities` list, in declaration order; an
     * unknown value is dropped, never granted.
     *
     * @param  array<mixed>|null  $abilities
     * @return list<self>
     */
    public static function fromAbilities(?array $abilities): array
    {
        $abilities ??= [];

        return array_values(array_filter(self::cases(), static fn (self $scope): bool => in_array($scope->value, $abilities, true)));
    }

    /**
     * The stored `abilities` of `$scopes`: each value once, in declaration order.
     *
     * @param  list<self>  $scopes
     * @return list<string>
     */
    public static function toAbilities(array $scopes): array
    {
        return array_values(array_map(
            static fn (self $scope): string => $scope->value,
            array_filter(self::cases(), static fn (self $scope): bool => in_array($scope, $scopes, true)),
        ));
    }

    /**
     * The presets the Console offers: `read_only` (Baca saja), `ci_deploy`
     * (Deploy dari CI), and `full` (Lengkap).
     *
     * @return array<string, list<self>>
     */
    public static function presets(): array
    {
        return [
            'read_only' => [self::ProjectsRead, self::LogsRead],
            'ci_deploy' => [self::ProjectsRead, self::LogsRead, self::Deploy],
            'full' => self::cases(),
        ];
    }
}
