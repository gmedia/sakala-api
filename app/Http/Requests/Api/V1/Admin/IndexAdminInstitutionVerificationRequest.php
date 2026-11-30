<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1\Admin;

use App\Data\Admin\AdminInstitutionVerificationFilterData;
use App\Enums\InstitutionVerificationStatus;
use App\Http\Requests\Concerns\PaginatesAdminList;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class IndexAdminInstitutionVerificationRequest extends FormRequest
{
    use PaginatesAdminList;

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            ...$this->paginationRules(),
            /** Matches the address or the institution domain, case-insensitively. */
            'search' => ['sometimes', 'string', 'max:255'],
            'status' => ['sometimes', 'string', Rule::enum(InstitutionVerificationStatus::class)],
            /** Institution domain, exactly: `kampus.ac.id`. */
            'domain' => ['sometimes', 'string', 'max:253'],
            'user_id' => ['sometimes', 'integer', 'min:1'],
            /**
             * `true` for claims that ended (`expired` or `revoked`) more than 90 days ago, whose databases may still
             * be locked and waiting for an admin's decision. Nothing is deleted on its own.
             */
            'stale' => ['sometimes', 'boolean'],
        ];
    }

    public function toData(): AdminInstitutionVerificationFilterData
    {
        return new AdminInstitutionVerificationFilterData(
            page: $this->page(),
            perPage: $this->perPage(),
            search: $this->search(),
            status: $this->filled('status') ? InstitutionVerificationStatus::from($this->string('status')->toString()) : null,
            domain: $this->filled('domain') ? strtolower(trim($this->string('domain')->toString())) : null,
            userId: $this->filled('user_id') ? $this->integer('user_id') : null,
            stale: $this->has('stale') ? $this->boolean('stale') : null,
        );
    }
}
