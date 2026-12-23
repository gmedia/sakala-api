<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\Workspace\CheckWorkspaceQuotasAction;
use App\Services\Workspace\QuotaNoticePolicy;
use Illuminate\Console\Command;

final class CheckWorkspaceQuotasCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'quotas:check';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Tell the people of a workspace once when a quota is nearly or fully used';

    public function handle(CheckWorkspaceQuotasAction $action): int
    {
        if (! QuotaNoticePolicy::enabled()) {
            $action->forget();
            $this->info('Quota notices are off (SAKALA_QUOTA_NOTICES_ENABLED).');

            return self::SUCCESS;
        }

        $result = $action->handle();
        $this->info("Checked {$result['checked']} workspace(s): told {$result['notified']} in the app and {$result['emailed']} by email, {$result['failed']} failed.");

        return $result['failed'] === 0 ? self::SUCCESS : self::FAILURE;
    }
}
