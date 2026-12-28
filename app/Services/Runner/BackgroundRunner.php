<?php

namespace App\Services\Runner;

use App\Enums\ImportStatus;
use App\Events\WikimediaBlockPersisting;
use App\Exceptions\WikimediaBlockedException;
use App\Models\CarSearch;
use App\Models\CsvImport;
use App\Models\ImportEvent;
use App\Models\RunnerState;
use App\Services\Imports\ImportActivity;
use App\Services\Imports\ImportLifecycle;
use App\Services\Search\RunSearchQueryAction;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;
use Throwable;

/**
 * Runs waiting CSV queries one at a time, oldest import first.
 *
 * Someone can pause or cancel an import, and the host can kill this process,
 * at any moment. So nothing is carried between queries: each step reads the
 * database again, and each status change applies only if the row still has the
 * status it was read with.
 *
 * This class is the only writer of the block fields on RunnerState.
 */
class BackgroundRunner
{
    private const LOCK_NAME = 'cars-runner';

    public function __construct(
        protected RunSearchQueryAction $runSearch,
        protected EarlierResultReuser $reuser,
        protected ImportLifecycle $lifecycle,
        protected ImportActivity $activity,
        protected RunnerHealth $health,
    ) {}

    /**
     * @param  int  $budgetSeconds  no new query starts after this long
     */
    public function run(int $budgetSeconds): RunnerReport
    {
        // The lock expires by itself, so a killed run cannot hold it for long.
        $lock = Cache::lock(
            self::LOCK_NAME,
            $budgetSeconds + (int) config('cars-images.runner_lock_extra_seconds'),
        );

        if (! $lock->get()) {
            return new RunnerReport(lockBusy: true);
        }

        try {
            RunnerState::current()->update(['last_ran_at' => now()]);
            $this->recoverStaleClaims();

            if ($this->health->isBlocked()) {
                $this->alertIfBlockPersists();

                return new RunnerReport(blocked: true);
            }

            return $this->work($budgetSeconds);
        } finally {
            $lock->release();
        }
    }

    private function work(int $budgetSeconds): RunnerReport
    {
        $startedAt = now();
        $ran = $reused = $failed = 0;
        $blocked = false;
        $finishedIds = [];
        // Imports with nothing left to claim, skipped for the rest of this run.
        $exhaustedIds = [];

        while (($import = $this->nextImport($exhaustedIds)) !== null) {
            if ($import->status === ImportStatus::Queued && ! $this->markRunning($import)) {
                continue;
            }

            $search = $this->claimNextSearch($import);

            if ($search === null) {
                if ($this->lifecycle->finishIfDone($import)) {
                    $finishedIds[] = $import->id;
                }
                $exhaustedIds[] = $import->id;

                continue;
            }

            $askedWikimedia = true;

            try {
                if ($this->reuseEarlierResult($search)) {
                    $reused++;
                    $askedWikimedia = false;
                } else {
                    $this->runSearch->execute($search);
                    $ran++;
                    $this->endBlockEpisode($import);
                }
            } catch (WikimediaBlockedException $e) {
                $this->recordBlock($import, $e);
                $blocked = true;

                break;
            } catch (Throwable) {
                // RunSearchQueryAction has marked the query failed and logged why.
                $failed++;
            }

            if ($startedAt->diffInSeconds(now()) >= $budgetSeconds) {
                break;
            }

            // The wait is for Wikimedia's sake, so a reused result needs none.
            if ($askedWikimedia) {
                $this->pauseBetweenQueries();
            }
        }

        return new RunnerReport(
            ran: $ran,
            reused: $reused,
            failed: $failed,
            blocked: $blocked,
            finishedImportIds: $finishedIds,
        );
    }

    /**
     * Return the queries of a killed runner to the line.
     */
    private function recoverStaleClaims(): void
    {
        CarSearch::query()
            ->whereNotNull('csv_import_id')
            ->where('status', 'running')
            ->where('claimed_at', '<', now()->subMinutes((int) config('cars-images.runner_stale_claim_minutes')))
            ->update(['status' => 'pending', 'claimed_at' => null]);
    }

    /**
     * @param  list<int>  $exceptIds
     */
    private function nextImport(array $exceptIds): ?CsvImport
    {
        return CsvImport::query()
            ->whereIn('status', [ImportStatus::Queued, ImportStatus::Running])
            ->whereNotIn('id', $exceptIds)
            ->orderBy('id')
            ->first();
    }

    /**
     * @return bool false when the import is no longer queued, for example
     *              because someone paused it a moment ago
     */
    private function markRunning(CsvImport $import): bool
    {
        return DB::transaction(function () use ($import): bool {
            $changed = CsvImport::whereKey($import->id)
                ->where('status', ImportStatus::Queued)
                ->update(['status' => ImportStatus::Running, 'started_at' => $import->started_at ?? now()]);

            if ($changed === 0) {
                return false;
            }

            if ($import->started_at === null) {
                $this->activity->record($import, ImportEvent::TYPE_STARTED, 'Search started');
            }

            return true;
        });
    }

    private function claimNextSearch(CsvImport $import): ?CarSearch
    {
        while (($id = $import->searches()->where('status', 'pending')->min('id')) !== null) {
            $claimed = CarSearch::whereKey($id)
                ->where('status', 'pending')
                ->update(['status' => 'running', 'claimed_at' => now()]) === 1;

            if ($claimed) {
                // Loaded after the claim: a model that still said pending
                // would see no change to save when a block puts it back.
                return CarSearch::find($id);
            }
        }

        return null;
    }

    /**
     * Reuse only saves a request, so when it breaks the query runs normally.
     */
    private function reuseEarlierResult(CarSearch $search): bool
    {
        try {
            return $this->reuser->reuse($search);
        } catch (Throwable $e) {
            report($e);
            $search->refresh();

            return false;
        }
    }

    private function recordBlock(CsvImport $import, WikimediaBlockedException $e): void
    {
        $retryAt = now()->toImmutable()->addSeconds(
            $e->retryAfterSeconds ?? (int) config('cars-images.block_default_minutes') * 60,
        );

        $state = RunnerState::current();
        $state->update([
            'blocked_until' => $retryAt,
            // Kept through repeated blocks, or the alert would never come due.
            'blocked_since' => $state->blocked_since ?? now(),
        ]);

        $retryTime = $retryAt->setTimezone(config('cars-images.display_timezone'))->format('H:i');
        $this->activity->record(
            $import,
            ImportEvent::TYPE_BLOCKED,
            "Paused: Wikimedia asked us to slow down (retrying {$retryTime})",
            ['retry_at' => $retryAt->utc()->toIso8601String(), 'http_status' => $e->statusCode],
        );

        $this->alertIfBlockPersists();
    }

    private function alertIfBlockPersists(): void
    {
        $state = RunnerState::current();
        $alertFrom = now()->subHours((int) config('cars-images.block_alert_hours'));

        if ($state->blocked_since === null
            || $state->blocked_since->isAfter($alertFrom)
            || $state->block_alert_sent_at !== null) {
            return;
        }

        WikimediaBlockPersisting::dispatch(
            $state->blocked_since,
            CsvImport::where('status', ImportStatus::Running)->orderBy('id')->first(),
        );

        $state->update(['block_alert_sent_at' => now()]);
    }

    /**
     * Only a query Wikimedia answered ends the episode. A reused result says
     * nothing about whether the block is over.
     */
    private function endBlockEpisode(CsvImport $import): void
    {
        $state = RunnerState::current();

        if ($state->blocked_since === null) {
            return;
        }

        $this->activity->record($import, ImportEvent::TYPE_UNBLOCKED, 'Search resumed');
        $state->update(['blocked_since' => null, 'blocked_until' => null, 'block_alert_sent_at' => null]);
    }

    private function pauseBetweenQueries(): void
    {
        $seconds = (int) config('cars-images.bulk_run_sleep_seconds_between_queries');

        if ($seconds > 0) {
            Sleep::for($seconds)->seconds();
        }
    }
}
