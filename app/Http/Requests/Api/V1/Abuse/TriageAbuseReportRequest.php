<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1\Abuse;

use App\Data\Abuse\TriageAbuseReportData;
use App\Enums\AbuseReportCategory;
use App\Enums\AbuseReportSeverity;
use App\Rules\PlainText;
use App\Services\Abuse\AbuseReportRules;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Every field is optional: an empty body only takes the report. */
final class TriageAbuseReportRequest extends FormRequest
{
    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'category' => ['nullable', 'string', Rule::enum(AbuseReportCategory::class)],
            'severity' => ['nullable', 'string', Rule::enum(AbuseReportSeverity::class)],
            /** Match the report to this project, for example when the address is a bucket's. */
            'project_id' => ['nullable', 'uuid'],
            /** For admins only. */
            'note' => ['nullable', 'string', 'max:'.AbuseReportRules::MAX_NOTE_LENGTH, new PlainText],
        ];
    }

    public function toData(): TriageAbuseReportData
    {
        return new TriageAbuseReportData(
            category: $this->enum('category', AbuseReportCategory::class),
            severity: $this->enum('severity', AbuseReportSeverity::class),
            projectId: $this->filled('project_id') ? $this->string('project_id')->toString() : null,
            note: $this->filled('note') ? $this->string('note')->toString() : null,
        );
    }
}
