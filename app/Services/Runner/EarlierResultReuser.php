<?php

namespace App\Services\Runner;

use App\Models\CarImage;
use App\Models\CarSearch;
use Illuminate\Support\Facades\DB;

/**
 * Answers a CSV query from an earlier import instead of asking Wikimedia again.
 *
 * Transmission and colour are not compared, because they do not affect which
 * images are found.
 */
class EarlierResultReuser
{
    /**
     * @return bool whether the search was completed from an earlier result
     */
    public function reuse(CarSearch $search): bool
    {
        $source = $this->latestSource($search);

        if ($source === null) {
            return false;
        }

        DB::transaction(function () use ($search, $source): void {
            // A search that ran before may still have images. They are kept,
            // with their review verdicts.
            $existing = $search->images()->get()->keyBy($this->fileKey(...));

            foreach ($source->images as $image) {
                if ($existing->has($this->fileKey($image))) {
                    continue;
                }

                $copy = $image->replicate();
                $copy->car_search_id = $search->id;
                $copy->download_status = 'not_downloaded';
                $copy->download_path = null;
                $copy->save();
            }

            $search->update([
                'status' => 'completed',
                'commons_category' => $source->commons_category,
            ]);
        });

        return true;
    }

    private function latestSource(CarSearch $search): ?CarSearch
    {
        return CarSearch::query()
            ->where('make', $search->make)
            ->where('model', $search->model)
            ->where('from_year', $search->from_year)
            ->where('images_per_year', $search->images_per_year)
            ->where('status', 'completed')
            ->whereNotNull('csv_import_id')
            ->where('csv_import_id', '!=', $search->csv_import_id)
            ->where('updated_at', '>=', now()->subDays((int) config('cars-images.reuse_days')))
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->get()
            // Compared again here because MySQL ignores case and Commons does
            // not: "370z" finds nothing while "370Z" finds hundreds of files.
            ->first(fn (CarSearch $source) => $source->make === $search->make && $source->model === $search->model);
    }

    /**
     * What makes an image unique within one search.
     */
    private function fileKey(CarImage $image): string
    {
        return "{$image->year}|{$image->provider}|{$image->provider_image_id}";
    }
}
