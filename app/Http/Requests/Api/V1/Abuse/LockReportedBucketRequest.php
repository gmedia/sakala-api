<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1\Abuse;

use App\Rules\PlainText;
use App\Services\Abuse\AbuseReportRules;
use Illuminate\Foundation\Http\FormRequest;

final class LockReportedBucketRequest extends FormRequest
{
    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            /** A bucket in the reported project's workspace. */
            'bucket_id' => ['required', 'uuid'],
            /** Why, for the audit trail. */
            'reason' => ['required', 'string', 'max:'.AbuseReportRules::MAX_REASON_LENGTH, new PlainText],
        ];
    }

    public function bucketId(): string
    {
        return $this->string('bucket_id')->toString();
    }

    public function reason(): string
    {
        return $this->string('reason')->toString();
    }
}
