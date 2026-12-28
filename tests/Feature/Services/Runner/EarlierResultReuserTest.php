<?php

namespace Tests\Feature\Services\Runner;

use App\Enums\ImportStatus;
use App\Models\CarImage;
use App\Models\CarSearch;
use App\Models\User;
use App\Services\Runner\EarlierResultReuser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsImports;
use Tests\TestCase;

class EarlierResultReuserTest extends TestCase
{
    use BuildsImports;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeSecond();
    }

    public function test_it_copies_images_and_completes_the_search(): void
    {
        $source = $this->completedSearch();
        $source->update(['commons_category' => 'Toyota RAV4']);
        $reviewer = User::factory()->create();
        $rejected = $this->addImage($source, [
            'make_confirmed' => true,
            'year_confirmed' => true,
            'review_status' => CarImage::REVIEW_REJECTED,
            'reviewed_by' => $reviewer->id,
            'reviewed_at' => now()->subDay(),
            'download_status' => 'downloaded',
            'download_path' => 'cars/1.jpg',
        ]);
        $this->addImage($source);
        $search = $this->waitingSearch();

        $this->assertTrue($this->reuse($search));

        $search->refresh();
        $this->assertSame('completed', $search->status);
        $this->assertSame('Toyota RAV4', $search->commons_category);
        $this->assertCount(2, $search->images);
        $this->assertCount(2, $source->fresh()->images, 'The earlier import keeps its own images');

        $copy = $search->images->firstWhere('provider_image_id', $rejected->provider_image_id);
        $this->assertTrue($copy->make_confirmed);
        $this->assertTrue($copy->year_confirmed);
        $this->assertSame(CarImage::REVIEW_REJECTED, $copy->review_status);
        $this->assertSame($reviewer->id, $copy->reviewed_by);
        $this->assertTrue($copy->reviewed_at->equalTo(now()->subDay()));
        $this->assertSame('not_downloaded', $copy->download_status);
        $this->assertNull($copy->download_path);
    }

    public function test_it_reuses_a_completed_search_that_found_nothing(): void
    {
        $this->completedSearch();
        $search = $this->waitingSearch();

        $this->assertTrue($this->reuse($search));
        $this->assertSame('completed', $search->fresh()->status);
        $this->assertSame(0, $search->images()->count());
    }

    public function test_it_ignores_results_older_than_the_window(): void
    {
        $this->travel(-31)->days();
        $this->completedSearch();
        $this->travelBack();
        $this->freezeSecond();
        $search = $this->waitingSearch();

        $this->assertNotReused($search);
    }

    public function test_it_requires_the_same_images_per_year(): void
    {
        $this->completedSearch()->update(['images_per_year' => 10]);

        $this->assertNotReused($this->waitingSearch());
    }

    public function test_it_ignores_ad_hoc_searches_and_its_own_import(): void
    {
        $this->completedSearch()->update(['csv_import_id' => null]);
        $search = $this->waitingSearch();
        $this->completedSearch()->update(['csv_import_id' => $search->csv_import_id]);

        $this->assertNotReused($search);
    }

    public function test_it_ignores_transmission(): void
    {
        $this->completedSearch()->update(['transmission' => 'Manual']);
        $search = $this->waitingSearch();
        $search->update(['transmission' => 'Automatic']);

        $this->assertTrue($this->reuse($search));
    }

    public function test_it_reuses_a_result_from_an_import_that_is_still_running(): void
    {
        $source = $this->completedSearch();
        $source->csvImport->update(['status' => ImportStatus::Running]);

        $this->assertTrue($this->reuse($this->waitingSearch()));
    }

    public function test_it_copies_the_latest_of_several_results(): void
    {
        $older = $this->completedSearch();
        $this->addImage($older);
        $this->travel(1)->minutes();
        $latest = $this->completedSearch();
        $image = $this->addImage($latest);
        $search = $this->waitingSearch();

        $this->assertTrue($this->reuse($search));
        $this->assertSame([$image->provider_image_id], $search->images()->pluck('provider_image_id')->all());
    }

    /**
     * Commons category names are case-sensitive. MySQL's default comparison
     * is not, so only the MySQL run of this test guards the exact match.
     */
    public function test_a_model_that_differs_only_in_case_is_a_different_car(): void
    {
        $this->completedSearch()->update(['model' => 'rav4']);

        $this->assertNotReused($this->waitingSearch());
    }

    public function test_images_the_search_already_has_are_kept_not_copied_twice(): void
    {
        $source = $this->completedSearch();
        $shared = $this->addImage($source);
        $this->addImage($source);
        $search = $this->waitingSearch();
        $own = $this->addImage($search, [
            'provider_image_id' => $shared->provider_image_id,
            'review_status' => CarImage::REVIEW_APPROVED,
        ]);

        $this->assertTrue($this->reuse($search));
        $this->assertSame(2, $search->images()->count());
        $this->assertSame(CarImage::REVIEW_APPROVED, $own->fresh()->review_status);
    }

    private function completedSearch(): CarSearch
    {
        return $this->makeImport(['completed'])->searches()->sole();
    }

    private function waitingSearch(): CarSearch
    {
        return $this->makeImport(['pending'])->searches()->sole();
    }

    private function reuse(CarSearch $search): bool
    {
        return app(EarlierResultReuser::class)->reuse($search);
    }

    private function assertNotReused(CarSearch $search): void
    {
        $this->assertFalse($this->reuse($search));
        $this->assertSame('pending', $search->fresh()->status);
    }
}
