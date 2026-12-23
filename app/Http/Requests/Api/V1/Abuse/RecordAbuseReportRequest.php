<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1\Abuse;

use App\Data\Abuse\RecordedAbuseReportData;
use App\Enums\AbuseReportCategory;
use App\Enums\AbuseReportSeverity;
use App\Enums\AbuseReportSource;
use App\Http\Requests\Concerns\HandlesIdempotencyKeyHeader;
use App\Rules\PlainText;
use App\Rules\ReportedWebAddress;
use App\Services\Abuse\AbuseReportRules;
use App\Support\Abuse\ReportedUrl;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class RecordAbuseReportRequest extends FormRequest
{
    use HandlesIdempotencyKeyHeader;

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            /** `email` for a message to the abuse mailbox, `admin` for something an admin found. */
            'source' => ['required', 'string', Rule::enum(AbuseReportSource::class)->only(AbuseReportSource::recordable())],
            'category' => ['required', 'string', Rule::enum(AbuseReportCategory::class)],
            'severity' => ['nullable', 'string', Rule::enum(AbuseReportSeverity::class)],
            /** The reported address; it finds the project by itself when it is a project's address. */
            'target_url' => ['nullable', 'required_without:project_id', 'string', 'max:'.AbuseReportRules::MAX_URL_LENGTH, new PlainText, new ReportedWebAddress],
            /** The project, when the address does not say which, for example a bucket's. */
            'project_id' => ['nullable', 'uuid', Rule::exists('projects', 'id')->withoutTrashed()],
            'description' => ['nullable', 'string', 'max:'.AbuseReportRules::MAX_DESCRIPTION_LENGTH, new PlainText],
            /** Never shown to the project's people. No automatic email goes there. */
            'reporter_email' => ['nullable', 'string', 'max:'.AbuseReportRules::MAX_REPORTER_EMAIL_LENGTH, new PlainText, 'email:strict'],
            'reporter_name' => ['nullable', 'string', 'max:'.AbuseReportRules::MAX_REPORTER_NAME_LENGTH, new PlainText],
        ];
    }

    public function toData(): RecordedAbuseReportData
    {
        return new RecordedAbuseReportData(
            source: AbuseReportSource::from($this->string('source')->toString()),
            category: AbuseReportCategory::from($this->string('category')->toString()),
            severity: $this->enum('severity', AbuseReportSeverity::class),
            target: $this->filled('target_url') ? ReportedUrl::parse($this->string('target_url')->toString()) : null,
            projectId: $this->text('project_id'),
            description: $this->text('description'),
            reporterEmail: $this->text('reporter_email'),
            reporterName: $this->text('reporter_name'),
            idempotencyKey: $this->getIdempotencyKey(),
        );
    }

    private function text(string $field): ?string
    {
        return $this->filled($field) ? $this->string($field)->toString() : null;
    }
}
