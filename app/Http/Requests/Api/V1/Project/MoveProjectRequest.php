<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1\Project;

use App\Enums\WorkspaceRole;
use App\Models\Project;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Moving a project out of a class seat (ADR-026, slice A5): only the seat's
 * `owner`, the participant. Not ProjectPolicy, whose admin bypass would let
 * an admin move someone's project into the admin's own workspace. No body.
 */
final class MoveProjectRequest extends FormRequest
{
    public function authorize(): bool
    {
        $project = $this->route('project');
        $user = $this->user();
        $workspace = $project instanceof Project ? $project->workspace : null;

        return $user !== null
            && $workspace !== null
            && $workspace->isClassSeat()
            && $workspace->authorizedRoleOf($user) === WorkspaceRole::Owner;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [];
    }
}
