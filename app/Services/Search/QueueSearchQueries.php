<?php

namespace App\Services\Search;

use App\Exceptions\ImportCancelledException;
use App\Models\CarSearch;
use App\Models\CsvImport;
use App\Models\User;
use App\Services\Imports\ImportLifecycle;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Puts chosen CSV queries, and their imports, in line for the background runner.
 *
 * The line is made of imports, not queries: a paused import that rejoins it
 * brings all of its waiting queries, not only the chosen ones.
 */
class QueueSearchQueries
{
    public function __construct(protected ImportLifecycle $lifecycle) {}

    /**
     * @param  array<int, int>  $searchIds
     * @return array{queued: int, skipped_cancelled: int}
     */
    public function queue(array $searchIds, User $user): array
    {
        $queued = $skippedCancelled = 0;

        $countsByImport = $this->runnable($searchIds)
            ->whereNotNull('csv_import_id')
            ->groupBy('csv_import_id')
            ->orderBy('csv_import_id')
            ->selectRaw('csv_import_id, count(*) as aggregate')
            ->pluck('aggregate', 'csv_import_id');

        foreach (CsvImport::findMany($countsByImport->keys()) as $import) {
            try {
                DB::transaction(function () use ($searchIds, $import, $user): void {
                    // Before enqueue(), which only revives a finished import
                    // that has pending queries. If the import turns out to be
                    // cancelled, the rollback restores these rows.
                    $this->runnable($searchIds)
                        ->where('csv_import_id', $import->id)
                        ->update(['status' => 'pending']);

                    $this->lifecycle->enqueue($import, $user);
                });

                $queued += (int) $countsByImport[$import->id];
            } catch (ImportCancelledException) {
                $skippedCancelled += (int) $countsByImport[$import->id];
            }
        }

        return ['queued' => $queued, 'skipped_cancelled' => $skippedCancelled];
    }

    /**
     * @param  array<int, int>  $searchIds
     * @return Builder<CarSearch>
     */
    private function runnable(array $searchIds): Builder
    {
        return CarSearch::query()
            // Raw integers: "Run all pending" can exceed the driver's limit
            // on bound parameters.
            ->whereIntegerInRaw('id', $searchIds)
            ->whereIn('status', ['pending', 'failed']);
    }
}
