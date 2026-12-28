<?php

namespace Tests\Feature\Services\Imports;

use App\Enums\ImportStatus;
use App\Events\ImportFinished;
use App\Exceptions\ImportCancelledException;
use App\Models\CsvImport;
use App\Models\ImportEvent;
use App\Models\User;
use App\Services\Imports\ImportLifecycle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\Concerns\BuildsImports;
use Tests\TestCase;

class ImportLifecycleTest extends TestCase
{
    use BuildsImports;
    use RefreshDatabase;

    private User $rob;

    private ImportLifecycle $lifecycle;

    protected function setUp(): void
    {
        parent::setUp();

        $this->rob = User::factory()->create(['name' => 'Rob']);
        $this->lifecycle = app(ImportLifecycle::class);
    }

    public function test_pause_and_resume_record_who_did_it(): void
    {
        $import = $this->makeImport();

        $this->lifecycle->pause($import, $this->rob);

        $this->assertSame(ImportStatus::Paused, $import->status);
        $this->assertSame(ImportStatus::Paused, $import->fresh()->status);
        $this->assertNotNull($import->fresh()->paused_at);
        $this->assertLastEvent($import, ImportEvent::TYPE_PAUSED, 'Paused by Rob');

        $this->lifecycle->resume($import, $this->rob);

        $this->assertSame(ImportStatus::Queued, $import->fresh()->status);
        $this->assertNull($import->fresh()->paused_at);
        $this->assertLastEvent($import, ImportEvent::TYPE_RESUMED, 'Resumed by Rob');
    }

    public function test_enqueue_resumes_a_paused_import_and_leaves_an_active_one_alone(): void
    {
        $paused = $this->makeImport(importAttributes: ['status' => ImportStatus::Paused, 'paused_at' => now()]);
        $running = $this->makeImport(importAttributes: ['status' => ImportStatus::Running]);

        $this->lifecycle->enqueue($paused, $this->rob);
        $this->lifecycle->enqueue($running, $this->rob);

        $this->assertSame(ImportStatus::Queued, $paused->fresh()->status);
        $this->assertNull($paused->fresh()->paused_at);
        $this->assertLastEvent($paused, ImportEvent::TYPE_RESUMED, 'Resumed by Rob');
        $this->assertSame(ImportStatus::Running, $running->fresh()->status);
        $this->assertSame(0, $running->events()->count());
    }

    public function test_enqueue_without_a_user_records_no_name(): void
    {
        $import = $this->makeImport(importAttributes: ['status' => ImportStatus::Paused]);

        $this->lifecycle->enqueue($import);

        $event = $import->events()->sole();
        $this->assertSame('Resumed', $event->message);
        $this->assertNull($event->user_id);
    }

    public function test_enqueue_requeues_a_finished_import_that_has_pending_rows(): void
    {
        $finished = ['status' => ImportStatus::Finished, 'finished_at' => now()];
        $withWork = $this->makeImport(['completed', 'pending'], $finished);
        $withoutWork = $this->makeImport(['completed'], $finished);

        $this->lifecycle->enqueue($withWork, $this->rob);
        $this->lifecycle->enqueue($withoutWork, $this->rob);

        $this->assertSame(ImportStatus::Queued, $withWork->fresh()->status);
        $this->assertNull($withWork->fresh()->finished_at);
        $this->assertSame(ImportStatus::Finished, $withoutWork->fresh()->status);
        $this->assertNotNull($withoutWork->fresh()->finished_at);
        $this->assertSame(0, ImportEvent::count());
    }

    public function test_enqueue_refuses_a_cancelled_import(): void
    {
        $import = $this->makeImport(importAttributes: ['status' => ImportStatus::Cancelled]);

        $this->expectException(ImportCancelledException::class);

        $this->lifecycle->enqueue($import, $this->rob);
    }

    public function test_cancel_keeps_rows_pending_and_says_how_many_did_not_run(): void
    {
        $import = $this->makeImport(['completed', 'pending', 'pending']);

        $this->lifecycle->cancel($import, $this->rob);

        $this->assertSame(ImportStatus::Cancelled, $import->fresh()->status);
        $this->assertNotNull($import->fresh()->cancelled_at);
        $this->assertSame(2, $import->searches()->where('status', 'pending')->count());
        $this->assertLastEvent($import, ImportEvent::TYPE_CANCELLED, 'Cancelled by Rob, 2 queries not run');
    }

    public function test_buttons_pressed_in_the_wrong_state_change_nothing(): void
    {
        $finished = $this->makeImport(['completed'], ['status' => ImportStatus::Finished]);
        $cancelled = $this->makeImport(['pending'], ['status' => ImportStatus::Cancelled]);

        foreach ([$finished, $cancelled] as $import) {
            $before = $import->status;

            $this->lifecycle->pause($import, $this->rob);
            $this->lifecycle->resume($import, $this->rob);
            $this->lifecycle->cancel($import, $this->rob);

            $this->assertSame($before, $import->fresh()->status);
        }

        $this->assertSame(0, ImportEvent::count());
    }

    public function test_retry_failed_requeues_failed_rows(): void
    {
        $import = $this->makeImport(
            ['failed', 'failed', 'completed'],
            ['status' => ImportStatus::Finished, 'finished_at' => now()],
        );

        $this->assertSame(2, $this->lifecycle->retryFailed($import, $this->rob));

        $this->assertSame(2, $import->searches()->where('status', 'pending')->count());
        $this->assertSame(ImportStatus::Queued, $import->fresh()->status);
        $this->assertNull($import->fresh()->finished_at);
        $this->assertLastEvent($import, ImportEvent::TYPE_RETRIED, '2 failed queries retried by Rob');
    }

    public function test_retry_failed_with_nothing_failed_changes_nothing(): void
    {
        $import = $this->makeImport(['completed'], ['status' => ImportStatus::Finished, 'finished_at' => now()]);

        $this->assertSame(0, $this->lifecycle->retryFailed($import, $this->rob));

        $this->assertSame(ImportStatus::Finished, $import->fresh()->status);
        $this->assertSame(0, ImportEvent::count());
    }

    public function test_retry_failed_refuses_a_cancelled_import(): void
    {
        $import = $this->makeImport(['failed'], ['status' => ImportStatus::Cancelled]);

        try {
            $this->lifecycle->retryFailed($import, $this->rob);
            $this->fail('A cancelled import must not be retried.');
        } catch (ImportCancelledException) {
            $this->assertSame('failed', $import->searches()->sole()->status);
        }
    }

    public function test_queue_position_ranks_active_imports_by_id(): void
    {
        $a = $this->makeImport();
        $b = $this->makeImport(importAttributes: ['status' => ImportStatus::Paused]);
        $c = $this->makeImport(importAttributes: ['status' => ImportStatus::Running]);

        $this->assertSame(1, $this->lifecycle->queuePosition($a));
        $this->assertNull($this->lifecycle->queuePosition($b));
        $this->assertSame(2, $this->lifecycle->queuePosition($c));
    }

    public function test_finish_if_done_finishes_once_and_dispatches_once(): void
    {
        Event::fake([ImportFinished::class]);
        $import = $this->makeImport(['completed', 'failed']);

        $this->assertTrue($this->lifecycle->finishIfDone($import));
        $this->assertFalse($this->lifecycle->finishIfDone($import));

        $this->assertSame(ImportStatus::Finished, $import->fresh()->status);
        $this->assertNotNull($import->fresh()->finished_at);
        $event = $import->events()->sole();
        $this->assertSame(ImportEvent::TYPE_FINISHED, $event->type);
        $this->assertSame('Finished: 0 with images, 1 with no images, 1 failed', $event->message);
        Event::assertDispatchedTimes(ImportFinished::class, 1);
        Event::assertDispatched(ImportFinished::class, fn (ImportFinished $e) => $e->import->is($import));
    }

    public function test_finish_if_done_finishes_an_import_with_no_queries(): void
    {
        Event::fake([ImportFinished::class]);
        $import = $this->makeImport([]);

        $this->assertTrue($this->lifecycle->finishIfDone($import));

        $this->assertLastEvent($import, ImportEvent::TYPE_FINISHED, 'Finished: 0 with images, 0 with no images, 0 failed', null);
    }

    public function test_finish_if_done_waits_for_in_flight_queries(): void
    {
        Event::fake([ImportFinished::class]);

        $this->assertFalse($this->lifecycle->finishIfDone($this->makeImport(['completed', 'running'])));
        $this->assertFalse($this->lifecycle->finishIfDone($this->makeImport(['completed', 'pending'])));

        Event::assertNotDispatched(ImportFinished::class);
    }

    public function test_a_pause_made_elsewhere_wins_over_an_out_of_date_copy(): void
    {
        Event::fake([ImportFinished::class]);
        $runnersCopy = $this->makeImport(['completed']);
        $this->lifecycle->pause(CsvImport::findOrFail($runnersCopy->id), $this->rob);

        $this->assertFalse($this->lifecycle->finishIfDone($runnersCopy));

        $this->assertSame(ImportStatus::Paused, $runnersCopy->fresh()->status);
        $this->assertSame(ImportStatus::Paused, $runnersCopy->status);
    }

    private function assertLastEvent(CsvImport $import, string $type, string $message, ?string $by = 'Rob'): void
    {
        $event = $import->events()->get()->last();

        $this->assertSame($type, $event->type);
        $this->assertSame($message, $event->message);
        $this->assertSame($by, $event->user?->name);
    }
}
