<?php

namespace App\Services\Imports;

use App\Enums\ImportStatus;
use App\Events\ImportFinished;
use App\Exceptions\ImportCancelledException;
use App\Models\CsvImport;
use App\Models\ImportEvent;
use App\Models\User;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * Every change of an import's status, together with its activity event.
 *
 * Asking for a change that does not fit the current status does nothing,
 * because a page can show a button that is seconds out of date. Only putting
 * a cancelled import back to work throws: cancelled is final.
 */
class ImportLifecycle
{
    public function __construct(
        protected ImportActivity $activity,
        protected ImportCoverage $coverage,
    ) {}

    /**
     * Put the import in line for the background runner.
     *
     * @throws ImportCancelledException
     */
    public function enqueue(CsvImport $import, ?User $user = null): void
    {
        $this->withLockedImport($import, function () use ($import, $user): void {
            $this->refuseIfCancelled($import);

            if ($import->status === ImportStatus::Paused) {
                $this->requeuePaused($import, $user);
            } elseif ($import->status === ImportStatus::Finished && $this->countSearches($import, 'pending') > 0) {
                $import->update(['status' => ImportStatus::Queued, 'finished_at' => null]);
            }
        });
    }

    public function pause(CsvImport $import, User $user): void
    {
        $this->withLockedImport($import, function () use ($import, $user): void {
            if (! $import->status->isActive()) {
                return;
            }

            $import->update(['status' => ImportStatus::Paused, 'paused_at' => now()]);
            $this->activity->record($import, ImportEvent::TYPE_PAUSED, "Paused by {$user->name}", user: $user);
        });
    }

    public function resume(CsvImport $import, User $user): void
    {
        $this->withLockedImport($import, function () use ($import, $user): void {
            if ($import->status === ImportStatus::Paused) {
                $this->requeuePaused($import, $user);
            }
        });
    }

    /**
     * The remaining queries stay pending; the runner never takes them.
     */
    public function cancel(CsvImport $import, User $user): void
    {
        $this->withLockedImport($import, function () use ($import, $user): void {
            if (! $import->status->isActive() && $import->status !== ImportStatus::Paused) {
                return;
            }

            $notRun = $this->countSearches($import, 'pending');

            $import->update(['status' => ImportStatus::Cancelled, 'cancelled_at' => now()]);
            $this->activity->record(
                $import,
                ImportEvent::TYPE_CANCELLED,
                "Cancelled by {$user->name}, {$notRun} queries not run",
                user: $user,
            );
        });
    }

    /**
     * @return int how many failed queries went back to pending
     *
     * @throws ImportCancelledException
     */
    public function retryFailed(CsvImport $import, User $user): int
    {
        return $this->withLockedImport($import, function () use ($import, $user): int {
            $this->refuseIfCancelled($import);

            $retried = $import->searches()->where('status', 'failed')->update(['status' => 'pending']);

            if ($retried > 0) {
                $import->update(['status' => ImportStatus::Queued, 'paused_at' => null, 'finished_at' => null]);
                $this->activity->record(
                    $import,
                    ImportEvent::TYPE_RETRIED,
                    "{$retried} failed queries retried by {$user->name}",
                    user: $user,
                );
            }

            return $retried;
        });
    }

    /**
     * The import's place in line, counting from 1. Null when it is not in line.
     */
    public function queuePosition(CsvImport $import): ?int
    {
        if (! $import->status->isActive()) {
            return null;
        }

        return CsvImport::query()
            ->whereIn('status', [ImportStatus::Queued, ImportStatus::Running])
            ->where('id', '<=', $import->id)
            ->count();
    }

    /**
     * Finish the import once no query is waiting or in flight.
     *
     * Failed queries count as finished work, so one that always fails cannot
     * hold the line up forever.
     */
    public function finishIfDone(CsvImport $import): bool
    {
        $finished = $this->withLockedImport($import, function () use ($import): bool {
            if (! $import->status->isActive() || $this->countSearches($import, 'pending', 'running') > 0) {
                return false;
            }

            $import->update(['status' => ImportStatus::Finished, 'finished_at' => now()]);

            // Null when the import has no queries at all.
            $coverage = $this->coverage->for($import->id) ?? ['with_images' => 0, 'no_images' => 0, 'failed' => 0];
            $this->activity->record(
                $import,
                ImportEvent::TYPE_FINISHED,
                "Finished: {$coverage['with_images']} with images, {$coverage['no_images']} with no images, {$coverage['failed']} failed",
            );

            return true;
        });

        // After the commit, so a failing listener cannot undo the finish.
        if ($finished) {
            ImportFinished::dispatch($import);
        }

        return $finished;
    }

    /**
     * Run a change against the row as it is now, not as the caller last saw it.
     *
     * The runner holds an import for a whole run, and someone may pause or
     * cancel it meanwhile. The caller's model is brought up to date too.
     *
     * @template T
     *
     * @param  Closure(): T  $change
     * @return T
     */
    private function withLockedImport(CsvImport $import, Closure $change): mixed
    {
        return DB::transaction(function () use ($import, $change): mixed {
            $current = CsvImport::query()->lockForUpdate()->findOrFail($import->id);
            $import->setRawAttributes($current->getAttributes(), sync: true);

            return $change();
        });
    }

    private function requeuePaused(CsvImport $import, ?User $user): void
    {
        $import->update(['status' => ImportStatus::Queued, 'paused_at' => null]);
        $this->activity->record(
            $import,
            ImportEvent::TYPE_RESUMED,
            $user === null ? 'Resumed' : "Resumed by {$user->name}",
            user: $user,
        );
    }

    private function refuseIfCancelled(CsvImport $import): void
    {
        if ($import->status === ImportStatus::Cancelled) {
            throw new ImportCancelledException;
        }
    }

    private function countSearches(CsvImport $import, string ...$statuses): int
    {
        return $import->searches()->whereIn('status', $statuses)->count();
    }
}
