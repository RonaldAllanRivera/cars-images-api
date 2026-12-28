<?php

namespace Tests\Concerns;

use App\Models\CarSearch;
use App\Models\CsvImport;
use App\Models\User;

trait BuildsImports
{
    /**
     * An import with one search per given status, each for a different year.
     *
     * @param  list<string>  $searchStatuses
     * @param  array<string, mixed>  $importAttributes
     */
    protected function makeImport(
        array $searchStatuses = ['pending'],
        array $importAttributes = [],
        ?User $importer = null,
    ): CsvImport {
        $importer ??= User::factory()->create();

        $import = CsvImport::create([
            'original_filename' => 'cars.csv',
            'total_rows' => count($searchStatuses),
            'unique_combos' => count($searchStatuses),
            'duplicates_skipped' => 0,
            'imported_by' => $importer->id,
            ...$importAttributes,
        ]);

        foreach (array_values($searchStatuses) as $i => $status) {
            CarSearch::create([
                'make' => 'Toyota',
                'model' => 'RAV4',
                'from_year' => 1997 + $i,
                'to_year' => 1997 + $i,
                'images_per_year' => 5,
                'transparent_background' => false,
                'status' => $status,
                'requested_by' => $importer->id,
                'csv_import_id' => $import->id,
            ]);
        }

        return $import;
    }
}
