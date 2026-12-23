<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1\Abuse;

use App\Models\Project;
use App\Rules\PlainText;
use App\Services\Abuse\AbuseReportRules;
use Illuminate\Foundation\Http\FormRequest;

final class SubmitSuspensionAppealRequest extends FormRequest
{
    public function authorize(): bool
    {
        $project = $this->route('project');

        return $project instanceof Project && $this->user()?->can('update', $project) === true;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            /** Why the suspension should be lifted. Admins and the project's owners and members read it. */
            'message' => ['required', 'string', 'max:'.AbuseReportRules::MAX_APPEAL_LENGTH, new PlainText],
        ];
    }

    public function message(): string
    {
        return $this->string('message')->toString();
    }
}
