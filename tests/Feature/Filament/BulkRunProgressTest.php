<?php

namespace Tests\Feature\Filament;

use App\Enums\ImportStatus;
use App\Filament\Resources\SearchQueryResource\Pages\ListSearchQueries;
use App\Models\ImportEvent;
use App\Models\RunnerState;
use App\Models\User;
use Filament\Notifications\Notification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Concerns\BuildsImports;
use Tests\TestCase;

/**
 * The panel puts queries in line; only the background runner runs them.
 */
class BulkRunProgressTest extends TestCase
{
    use BuildsImports;
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create(['name' => 'Allan']);
        Http::fake();
    }

    private function page(): Testable
    {
        return Livewire::actingAs($this->user)->test(ListSearchQueries::class);
    }

    public function test_run_selected_queues_and_runs_nothing(): void
    {
        $import = $this->makeImport(['pending', 'failed', 'completed'], ['status' => 'finished', 'finished_at' => now()]);

        $this->page()
            ->callTableBulkAction('runSelected', $import->searches)
            ->assertNotified(Notification::make()
                ->title('Queued')
                ->body('2 queries queued. The background runner picks them up on its next run.')
                ->success());

        $this->assertSame(
            ['pending', 'pending', 'completed'],
            $import->searches()->orderBy('id')->pluck('status')->all(),
        );
        $this->assertSame(ImportStatus::Queued, $import->fresh()->status);
        Http::assertNothingSent();
    }

    public function test_run_selected_resumes_a_paused_import(): void
    {
        $import = $this->makeImport(['pending'], ['status' => 'paused', 'paused_at' => now()]);

        $this->page()->callTableBulkAction('runSelected', $import->searches);

        $this->assertSame(ImportStatus::Queued, $import->fresh()->status);
        $event = $import->events()->sole();
        $this->assertSame(ImportEvent::TYPE_RESUMED, $event->type);
        $this->assertSame('Resumed by Allan', $event->message);
    }

    public function test_an_import_is_resumed_once_however_many_rows_are_selected(): void
    {
        $first = $this->makeImport(['pending', 'failed', 'pending'], ['status' => 'paused']);
        $second = $this->makeImport(['failed'], ['status' => 'paused']);

        $this->page()->callTableBulkAction(
            'runSelected',
            $first->searches->concat($second->searches),
        );

        $this->assertSame(1, $first->events()->count());
        $this->assertSame(1, $second->events()->count());
    }

    public function test_rows_of_a_cancelled_import_are_not_queued(): void
    {
        $cancelled = $this->makeImport(['failed'], ['status' => 'cancelled']);
        $active = $this->makeImport(['failed']);

        $this->page()
            ->callTableBulkAction('runSelected', $cancelled->searches->concat($active->searches))
            ->assertNotified(Notification::make()
                ->title('Queued')
                ->body('1 queries queued. The background runner picks them up on its next run. 1 belong to cancelled imports and were not queued.')
                ->success());

        $this->assertSame('failed', $cancelled->searches()->sole()->status);
        $this->assertSame(ImportStatus::Cancelled, $cancelled->fresh()->status);
        $this->assertSame('pending', $active->searches()->sole()->status);
    }

    public function test_queueing_nothing_is_not_announced_as_a_success(): void
    {
        $cancelled = $this->makeImport(['failed'], ['status' => 'cancelled']);

        $this->page()
            ->callTableBulkAction('runSelected', $cancelled->searches)
            ->assertNotified(Notification::make()
                ->title('Nothing queued')
                ->body('0 queries queued. 1 belong to cancelled imports and were not queued.')
                ->warning());
    }

    public function test_the_callout_shows_waiting_work_without_driving_it(): void
    {
        $this->freezeSecond();
        $this->makeImport(['pending']);
        RunnerState::current()->update(['last_ran_at' => now()->subMinutes(2)]);

        $this->page()
            ->assertSee('Running in the background')
            ->assertSee('1 queries waiting')
            ->assertSee('runner last ran 2 min ago')
            ->assertDontSee('retrying at')
            ->assertDontSee('runNextChunk', escape: false)
            ->assertDontSee('wire:poll.keep-alive', escape: false);
    }

    public function test_the_callout_says_never_before_the_runners_first_run(): void
    {
        $this->makeImport(['pending']);

        $this->page()->assertSee('runner last ran never');
    }

    public function test_the_callout_reports_a_block(): void
    {
        $this->travelTo('2026-12-28 20:00:00');
        config()->set('cars-images.display_timezone', 'America/Phoenix');
        RunnerState::current()->update(['blocked_until' => now()->addMinutes(10)]);

        $this->page()
            ->assertSee('Wikimedia asked us to slow down')
            ->assertSee('retrying at Dec 28 13:10')
            ->assertDontSee('Running in the background');
    }

    public function test_no_callout_when_nothing_waits(): void
    {
        // A paused import keeps pending rows, but the runner will not take them.
        $this->makeImport(['pending'], ['status' => 'paused']);

        $this->page()
            ->assertDontSee('Running in the background')
            ->assertDontSee('queries waiting');
    }
}
