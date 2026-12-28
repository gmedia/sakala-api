<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1\Abuse;

use App\Data\Admin\ProjectControlData;
use App\Http\Requests\Concerns\HandlesIdempotencyKeyHeader;
use App\Rules\PlainText;
use App\Services\Abuse\AbuseReportRules;
use Illuminate\Foundation\Http\FormRequest;

final class DecideSuspensionAppealRequest extends FormRequest
{
    use HandlesIdempotencyKeyHeader;

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            /** The answer to the project's people, who read it as it is. Never name a reporter. */
            'message' => ['required', 'string', 'max:'.AbuseReportRules::MAX_REASON_LENGTH, new PlainText],
        ];
    }

    public function decisionMessage(): string
    {
        return $this->string('message')->toString();
    }

    /** The message is the reason of the unsuspension too. */
    public function toData(): ProjectControlData
    {
        return new ProjectControlData($this->decisionMessage(), $this->getIdempotencyKey());
    }
}
