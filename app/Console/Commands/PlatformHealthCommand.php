<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\System\GetPlatformHealthAction;
use Illuminate\Console\Command;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Reports the health of the control plane, read by a host timer script. The
 * JSON and the exit codes are a contract: read docs/PLATFORM_HEALTH.md before
 * changing either.
 *
 * Exit 0 means every check ran, not that all is well: a problem is in the
 * report. Exit 1 means at least one check could not run.
 */
final class PlatformHealthCommand extends Command
{
    protected $signature = 'platform:health
        {--json : Print one JSON line for scripts instead of text (docs/PLATFORM_HEALTH.md)}';

    protected $description = 'Report runtime nodes, Edges, the queue, the scheduler, metering, Reverb, urgent abuse reports, and database exports, without changing anything';

    public function handle(GetPlatformHealthAction $action): int
    {
        $health = $action->handle();

        if ($this->option('json')) {
            $this->writeRaw($health->toArray());
        } else {
            foreach ($health->checks as $name => $check) {
                $this->output->write("{$name}: {$check->status->value} ");
                $this->writeRaw((object) $check->details);
            }
        }

        return $health->isComplete() ? self::SUCCESS : self::FAILURE;
    }

    /** @param  array<string, mixed>|object  $payload */
    private function writeRaw(array|object $payload): void
    {
        // Raw: a name must never be read as console markup.
        $this->output->writeln(
            json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            OutputInterface::OUTPUT_RAW,
        );
    }
}
