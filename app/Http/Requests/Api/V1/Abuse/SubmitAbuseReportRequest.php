<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1\Abuse;

use App\Data\Abuse\PublicAbuseReportData;
use App\Enums\AbuseReportCategory;
use App\Enums\AbuseReportFormError;
use App\Rules\PlainText;
use App\Rules\ReportedWebAddress;
use App\Services\Abuse\AbuseReportRules;
use App\Support\Abuse\AbuseReportFormRedirect;
use App\Support\Abuse\ReportedUrl;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\Rule;
use LogicException;

/** The abuse report form of the public site. A refusal goes back to the form as a redirect, never as JSON. */
final class SubmitAbuseReportRequest extends FormRequest
{
    /** The name Cloudflare's widget gives its hidden field. */
    private const TURNSTILE_FIELD = 'cf-turnstile-response';

    /** A field people do not see and bots fill in. */
    private const TRAP_FIELD = 'website';

    private const MAX_TOKEN_LENGTH = 2048;

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            /** The address being reported, http or https; `https://` is added when it has no scheme. */
            'target_url' => ['required', 'string', 'max:'.AbuseReportRules::MAX_URL_LENGTH, new PlainText, new ReportedWebAddress],
            'category' => ['required', 'string', Rule::enum(AbuseReportCategory::class)],
            'description' => ['required', 'string', 'max:'.AbuseReportRules::MAX_DESCRIPTION_LENGTH, new PlainText],
            /** Optional; gets an acknowledgement. Never shown to the project's people. */
            'reporter_email' => ['nullable', 'string', 'max:'.AbuseReportRules::MAX_REPORTER_EMAIL_LENGTH, new PlainText, 'email:strict'],
            /** Optional. Never shown to the project's people. */
            'reporter_name' => ['nullable', 'string', 'max:'.AbuseReportRules::MAX_REPORTER_NAME_LENGTH, new PlainText],
            /** The token of the Cloudflare Turnstile widget, which adds this field by itself. */
            self::TURNSTILE_FIELD => ['required', 'string', 'max:'.self::MAX_TOKEN_LENGTH],
            /** Which page to go back to: `id` (default) or `en`. */
            AbuseReportFormRedirect::LANGUAGE_FIELD => ['nullable', 'string'],
            /** Leave empty and hide it from people: a filled one marks a bot, whose report is dropped with the same answer. */
            self::TRAP_FIELD => ['nullable'],
        ];
    }

    public function isTrapped(): bool
    {
        return $this->filled(self::TRAP_FIELD);
    }

    public function toData(): PublicAbuseReportData
    {
        return new PublicAbuseReportData(
            target: ReportedUrl::parse($this->string('target_url')->toString()) ?? throw new LogicException('ReportedWebAddress accepted an address ReportedUrl cannot read.'),
            category: AbuseReportCategory::from($this->string('category')->toString()),
            description: $this->string('description')->toString(),
            reporterEmail: $this->filled('reporter_email') ? $this->string('reporter_email')->toString() : null,
            reporterName: $this->filled('reporter_name') ? $this->string('reporter_name')->toString() : null,
            turnstileToken: $this->string(self::TURNSTILE_FIELD)->toString(),
        );
    }

    protected function failedValidation(Validator $validator): never
    {
        $fields = $validator->errors()->keys();

        throw new HttpResponseException($fields === [self::TURNSTILE_FIELD]
            ? AbuseReportFormRedirect::refused($this, AbuseReportFormError::Captcha)
            : AbuseReportFormRedirect::refused($this, AbuseReportFormError::Invalid, array_values(array_diff($fields, [self::TURNSTILE_FIELD]))));
    }
}
