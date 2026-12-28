<?php

namespace Tests\Feature\Services\Imports;

use App\Enums\ImportStatus;
use App\Models\CarSearch;
use App\Models\CsvImport;
use App\Models\User;
use App\Services\Imports\ImportStatusBackfill;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\Concerns\BuildsImports;
use Tests\TestCase;

class ImportStatusBackfillTest extends TestCase
{
    use BuildsImports;
    use RefreshDatabase;

    public function test_an_import_with_waiting_queries_becomes_paused(): void
    {
        $import = $this->makeImport(['completed', 'pending']);

        app(ImportStatusBackfill::class)->run();

        $import->refresh();
        $this->assertSame(ImportStatus::Paused, $import->status);
        $this->assertNotNull($import->paused_at);
        $this->assertNull($import->finished_at);
    }

    public function test_failed_and_stuck_running_count_as_waiting(): void
    {
        $failed = $this->makeImport(['completed', 'failed']);
        $stuck = $this->makeImport(['running']);

        app(ImportStatusBackfill::class)->run();

        $this->assertSame(ImportStatus::Paused, $failed->refresh()->status);
        $this->assertSame(ImportStatus::Paused, $stuck->refresh()->status);
    }

    public function test_an_import_with_nothing_waiting_becomes_finished(): void
    {
        $import = $this->makeImport(['completed', 'completed']);
        $import->searches()->oldest('id')->first()
            ->forceFill(['updated_at' => '2026-09-01 10:00:00'])->saveQuietly();
        $import->searches()->latest('id')->first()
            ->forceFill(['updated_at' => '2026-09-02 11:30:00'])->saveQuietly();

        app(ImportStatusBackfill::class)->run();

        $import->refresh();
        $this->assertSame(ImportStatus::Finished, $import->status);
        $this->assertSame('2026-09-02 11:30:00', $import->finished_at->format('Y-m-d H:i:s'));
        $this->assertNull($import->paused_at);
    }

    public function test_an_import_with_no_queries_becomes_finished_now(): void
    {
        $this->freezeSecond();
        $import = $this->makeImport([]);

        app(ImportStatusBackfill::class)->run();

        $import->refresh();
        $this->assertSame(ImportStatus::Finished, $import->status);
        $this->assertTrue($import->finished_at->equalTo(now()));
    }

    public function test_stuck_running_queries_go_back_to_pending(): void
    {
        $import = $this->makeImport(['running']);
        $adHoc = CarSearch::create([
            'make' => 'Honda',
            'model' => 'Civic',
            'from_year' => 2010,
            'to_year' => 2010,
            'images_per_year' => 5,
            'transparent_background' => false,
            'status' => 'running',
            'requested_by' => $import->imported_by,
        ]);

        app(ImportStatusBackfill::class)->run();

        $this->assertSame('pending', $import->searches()->sole()->status);
        $this->assertSame('running', $adHoc->refresh()->status);
    }

    public function test_backfill_dispatches_no_events(): void
    {
        $this->makeImport(['completed']);
        $this->makeImport(['running']);
        Event::fake();

        app(ImportStatusBackfill::class)->run();

        Event::assertNothingDispatched();
    }

    public function test_a_new_import_starts_queued(): void
    {
        $import = CsvImport::create([
            'original_filename' => 'cars.csv',
            'total_rows' => 1,
            'unique_combos' => 1,
            'duplicates_skipped' => 0,
            'imported_by' => User::factory()->create()->id,
        ]);

        $this->assertSame(ImportStatus::Queued, $import->status);
        $this->assertSame(ImportStatus::Queued, $import->fresh()->status);
    }
}
