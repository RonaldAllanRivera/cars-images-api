<?php

namespace App\Services\Imports;

use Illuminate\Support\Facades\DB;

/**
 * Gives the imports that existed before statuses did their first status.
 *
 * Imports with work left become paused, not queued: otherwise switching the
 * background runner on would send every old import to Wikimedia at once.
 *
 * Runs inside a migration, so it uses the query builder only. Model changes
 * made later cannot break it, and no model events fire.
 */
class ImportStatusBackfill
{
    public function run(): void
    {
        // Left behind by browser requests that died mid-search.
        DB::table('car_searches')
            ->whereNotNull('csv_import_id')
            ->where('status', 'running')
            ->update(['status' => 'pending']);

        $now = now();

        DB::table('csv_imports')
            ->whereIn('id', DB::table('car_searches')
                ->select('csv_import_id')
                ->whereNotNull('csv_import_id')
                ->whereIn('status', ['pending', 'failed']))
            ->update(['status' => 'paused', 'paused_at' => $now]);

        // paused_at is only set above, so this picks up every other import.
        $finishedIds = DB::table('csv_imports')->whereNull('paused_at')->pluck('id');

        foreach ($finishedIds as $id) {
            $lastTouched = DB::table('car_searches')->where('csv_import_id', $id)->max('updated_at');

            DB::table('csv_imports')
                ->where('id', $id)
                ->update(['status' => 'finished', 'finished_at' => $lastTouched ?? $now]);
        }
    }
}
