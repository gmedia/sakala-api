<?php

declare(strict_types=1);

namespace App\Actions\Abuse;

use App\Actions\CustomDomain\AdminDisableCustomDomainAction;
use App\Enums\AbuseReportEventType;
use App\Enums\CustomDomainStatus;
use App\Exceptions\Abuse\AbuseReasonNamesReporterException;
use App\Exceptions\Abuse\AbuseReportClosedException;
use App\Exceptions\Abuse\AbuseReportMatchChangedException;
use App\Exceptions\Abuse\AbuseReportNotMatchedException;
use App\Exceptions\Abuse\AbuseTargetStateException;
use App\Models\AbuseReport;
use App\Models\ProjectDomain;
use App\Models\User;
use App\Services\Abuse\AbuseReportJournal;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Disables a custom domain of the reported project, as the admin domain list does; its people are told the reason. */
final class DisableReportedDomainAction
{
    public function __construct(
        private readonly AdminDisableCustomDomainAction $disable,
        private readonly AbuseReportJournal $journal,
    ) {}

    /**
     * @throws AbuseReportClosedException
     * @throws AbuseReportNotMatchedException
     * @throws AbuseReportMatchChangedException
     * @throws AbuseReasonNamesReporterException
     * @throws AbuseTargetStateException
     * @throws ValidationException when the domain is not one of the project's
     */
    public function handle(User $admin, AbuseReport $report, string $domainId, string $reason): AbuseReport
    {
        $projectId = $report->project_id ?? throw new AbuseReportNotMatchedException;

        return DB::transaction(function () use ($admin, $report, $projectId, $domainId, $reason): AbuseReport {
            $domain = ProjectDomain::query()->whereKey($domainId)->where('project_id', $projectId)->lockForUpdate()->first();

            if ($domain === null) {
                throw ValidationException::withMessages(['domain_id' => ['Domain ini bukan milik proyek yang dilaporkan.']]);
            }

            // Disabling it twice would tell the project's people twice; a released claim serves nothing.
            if ($domain->admin_disabled_at !== null || $domain->status === CustomDomainStatus::Released) {
                throw new AbuseTargetStateException($domain->status->value);
            }

            $this->disable->handle($admin, $domain, $reason);

            $locked = $this->journal->lockOpenAbout($report, $projectId);
            $this->journal->assertDoesNotNameReporter($locked, $reason);
            $this->journal->startTriage($locked, $admin);
            $locked->save();

            $this->journal->record($locked, $admin, AbuseReportEventType::DomainDisabled, $reason, [
                'project_domain_id' => $domain->id,
                'hostname' => $domain->hostname,
            ]);

            return $locked;
        });
    }
}
