<?php

namespace App\Console\Commands;

use App\Services\Runner\BackgroundRunner;
use App\Services\Runner\RunnerReport;
use Illuminate\Console\Command;

/**
 * The background runner's entry point, called every minute by the scheduler.
 */
class RunPendingQueries extends Command
{
    protected $signature = 'cars:run-pending {--seconds= : Time budget, instead of the configured one}';

    protected $description = 'Run waiting CSV queries in the background';

    public function handle(BackgroundRunner $runner): int
    {
        $report = $runner->run((int) ($this->option('seconds') ?? config('cars-images.runner_max_seconds')));

        $this->line($this->describe($report));

        // Always a success: no one reads a cron job's exit code, and failed
        // queries are in the error log.
        return self::SUCCESS;
    }

    private function describe(RunnerReport $report): string
    {
        if ($report->lockBusy) {
            return 'Another runner is active.';
        }

        $line = "Ran {$report->ran}, reused {$report->reused}, failed {$report->failed}.";

        if ($report->blocked) {
            $line .= ' Wikimedia block in force.';
        }

        if ($report->finishedImportIds !== []) {
            $line .= ' Finished imports: '.implode(', ', $report->finishedImportIds).'.';
        }

        return $line;
    }
}
