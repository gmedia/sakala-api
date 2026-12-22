<?php

declare(strict_types=1);

namespace App\Services\ApiToken;

use App\Models\ManagedBucket;
use App\Models\ManagedDatabase;
use App\Models\ManagedValkey;
use App\Models\PersonalAccessToken;
use App\Models\Project;
use App\Models\User;
use App\Models\Workspace;

/**
 * The workspace binding of personal access tokens, for policies' `before()`
 * (api #130). A request made with a token reaches only resources of the
 * token's workspace and never gets the admin bypass (User::isAdmin() is
 * already false for it). Fails closed: a token that is not this app's model,
 * has no workspace, or is checked against something without a workspace
 * reaches nothing.
 */
final class TokenWorkspaceBinding
{
    /**
     * The answer of a policy's `before()` for a token request: null (go on to
     * the role checks) when `$subject` belongs to the token's workspace, false
     * otherwise. Only call it when User::actsThroughAccessToken() is true.
     */
    public static function verdict(User $user, mixed $subject): ?bool
    {
        return self::reaches($user, self::workspaceIdOf($subject)) ? null : false;
    }

    /**
     * verdict() for the arguments a policy's `before()` receives. The Gate
     * passes the model class first on class-level abilities (`viewAny`,
     * `create`), so a leading class name is skipped and the workspace after it
     * is the subject.
     *
     * @param  array<array-key, mixed>  $arguments
     */
    public static function verdictFor(User $user, array $arguments): ?bool
    {
        $arguments = array_values($arguments);

        if (is_string($arguments[0] ?? null)) {
            array_shift($arguments);
        }

        return self::verdict($user, $arguments[0] ?? null);
    }

    /** Whether the user's current token is bound to `$workspaceId`. */
    public static function reaches(User $user, ?string $workspaceId): bool
    {
        $token = $user->currentAccessToken();

        return $token instanceof PersonalAccessToken
            && $token->workspace_id !== null
            && $workspaceId !== null
            && $token->workspace_id === $workspaceId;
    }

    /** The workspace a policy subject belongs to; null when it has none or is not a workspace resource. */
    public static function workspaceIdOf(mixed $subject): ?string
    {
        return match (true) {
            $subject instanceof Workspace => $subject->id,
            $subject instanceof Project,
            $subject instanceof ManagedDatabase,
            $subject instanceof ManagedBucket,
            $subject instanceof ManagedValkey => $subject->workspace_id,
            default => null,
        };
    }
}
