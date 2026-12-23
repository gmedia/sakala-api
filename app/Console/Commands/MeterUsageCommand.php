<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\Usage\MeterUsageAction;
use App\Actions\Usage\MeterUsageDayAction;
use App\Models\UsageReconciliation;
use App\Services\Usage\UsagePolicy;
use App\Support\Usage\UsageDay;
use Illuminate\Console\Command;
use InvalidArgumentException;

final class MeterUsageCommand extends Command
{
    protected $signature = 'usage:meter
                            {--day= : Meter this WIB day again (YYYY-MM-DD, today included) and print its reconciliation; a closed day is only printed}';

    protected $description = 'Meter project and workspace usage of every finished WIB day that still needs it, and reconcile it with the nodes';

    public function handle(MeterUsageAction $meter, MeterUsageDayAction $meterDay): int
    {
        if (! UsagePolicy::enabled()) {
            $this->info('Usage metering is off (SAKALA_USAGE_METERING_ENABLED).');

            return self::SUCCESS;
        }

        $date = $this->option('day');

        if ($date !== null) {
            return $this->meterOne((string) $date, $meterDay);
        }

        $result = $meter->handle();
        $this->info("Metered {$result['metered']} day(s), {$result['failed']} failed.");

        return $result['failed'] === 0 ? self::SUCCESS : self::FAILURE;
    }

    private function meterOne(string $date, MeterUsageDayAction $meterDay): int
    {
        try {
            $day = UsageDay::fromDate($date);
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        if ($day->start->isFuture()) {
            $this->error("{$date} has not begun.");

            return self::FAILURE;
        }

        $journal = $meterDay->handle($day, force: true);
        $this->info("{$date}: {$journal->status->value}, {$journal->storage_hours}/".UsageDay::HOURS.' storage snapshots.');
        $this->table(
            ['Node', 'Metric', 'Metered', 'Observed', 'Margin', 'Variance', 'Coverage', 'Status'],
            UsageReconciliation::query()
                ->where('day', $date)
                ->orderBy('agent_node_id')
                ->orderBy('metric')
                ->get()
                ->map(static fn (UsageReconciliation $row): array => [
                    $row->agent_node_id,
                    $row->metric->value,
                    $row->metered ?? '-',
                    $row->observed ?? '-',
                    $row->observed_margin ?? '-',
                    $row->variance_ratio ?? '-',
                    $row->coverage_ratio,
                    $row->status->value,
                ])
                ->all(),
        );

        return self::SUCCESS;
    }
}
