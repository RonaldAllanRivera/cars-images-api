<?php

namespace Tests\Feature\Services\Runner;

use App\Enums\ImportStatus;
use App\Events\ImportFinished;
use App\Events\WikimediaBlockPersisting;
use App\Models\CarSearch;
use App\Models\CsvImport;
use App\Models\ImportEvent;
use App\Models\RunnerState;
use App\Models\User;
use App\Services\Imports\ImportLifecycle;
use App\Services\Runner\BackgroundRunner;
use App\Services\Runner\EarlierResultReuser;
use App\Services\Runner\RunnerReport;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use RuntimeException;
use Tests\Concerns\BuildsImports;
use Tests\TestCase;

class BackgroundRunnerTest extends TestCase
{
    use BuildsImports;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('cars-images.bulk_run_sleep_seconds_between_queries', 0);

        // Stored times have no fractions of a second, so neither may "now".
        $this->freezeSecond();
    }

    public function test_it_runs_pending_queries_and_finishes_the_import(): void
    {
        Event::fake([ImportFinished::class]);
        $this->fakeEmptyCommons();
        $import = $this->makeImport(['pending', 'pending']);

        $report = $this->runFor(60);

        $this->assertSame(['completed', 'completed'], $this->statuses($import));
        $this->assertSame(ImportStatus::Finished, $import->fresh()->status);
        $this->assertTrue($import->fresh()->started_at->equalTo(now()));
        $this->assertSame(2, $report->ran);
        $this->assertSame([$import->id], $report->finishedImportIds);
        Event::assertDispatchedTimes(ImportFinished::class, 1);
        $this->assertSame(
            [ImportEvent::TYPE_STARTED, ImportEvent::TYPE_FINISHED],
            $import->events()->pluck('type')->all(),
        );
        $this->assertSame('Search started', $import->events()->first()->message);
    }

    public function test_it_works_oldest_import_first_and_moves_on_within_the_budget(): void
    {
        $this->fakeEmptyCommons();
        $first = $this->makeImport(['pending']);
        $second = $this->makeImport(['pending']);

        $this->runFor(60);

        $this->assertSame(ImportStatus::Finished, $first->fresh()->status);
        $this->assertSame(ImportStatus::Finished, $second->fresh()->status);

        $first = $this->makeImport(['pending']);
        $second = $this->makeImport(['pending']);

        $report = $this->runFor(0);

        $this->assertSame(1, $report->ran + $report->reused);
        $this->assertSame(['completed'], $this->statuses($first));
        $this->assertSame(['pending'], $this->statuses($second));
    }

    public function test_it_skips_paused_and_cancelled_imports(): void
    {
        $paused = $this->makeImport(['pending'], ['status' => ImportStatus::Paused]);
        $cancelled = $this->makeImport(['pending'], ['status' => ImportStatus::Cancelled]);

        $this->assertSame(0, $this->runFor(60)->ran);
        $this->assertSame(['pending'], $this->statuses($paused));
        $this->assertSame(['pending'], $this->statuses($cancelled));
        $this->assertSame(ImportStatus::Paused, $paused->fresh()->status);
        $this->assertSame(ImportStatus::Cancelled, $cancelled->fresh()->status);
    }

    public function test_it_does_not_retry_failed_queries(): void
    {
        $import = $this->makeImport(['failed']);

        $this->assertSame(0, $this->runFor(60)->ran);
        $this->assertSame(['failed'], $this->statuses($import));
        $this->assertSame(ImportStatus::Finished, $import->fresh()->status);
    }

    public function test_one_failing_query_does_not_stop_the_rest(): void
    {
        Http::fake(['*' => Http::sequence()
            ->push('Not found', 404)->push('Not found', 404)->push('Not found', 404)
            ->whenEmpty(Http::response(['query' => ['pages' => []]], 200))]);
        $import = $this->makeImport(['pending', 'pending']);

        $report = $this->runFor(60);

        $this->assertSame(1, $report->failed);
        $this->assertSame(1, $report->ran);
        $this->assertSame(['failed', 'completed'], $this->statuses($import));
        $this->assertSame(ImportStatus::Finished, $import->fresh()->status);
    }

    public function test_a_pause_during_a_query_stops_the_import_after_it(): void
    {
        $import = $this->makeImport(['pending', 'pending']);
        $user = User::factory()->create();
        Http::fake(function () use ($import, $user) {
            app(ImportLifecycle::class)->pause(CsvImport::find($import->id), $user);

            return Http::response(['query' => ['pages' => []]], 200);
        });

        $report = $this->runFor(60);

        $this->assertSame(1, $report->ran);
        $this->assertSame(['completed', 'pending'], $this->statuses($import));
        $this->assertSame(ImportStatus::Paused, $import->fresh()->status);
    }

    public function test_a_pause_just_before_the_start_is_not_overwritten(): void
    {
        $import = $this->makeImport(['pending']);
        // Pause after the runner has read the import as queued, but before it
        // marks it running.
        $paused = false;
        CsvImport::retrieved(function (CsvImport $read) use (&$paused): void {
            if (! $paused) {
                $paused = true;
                DB::table('csv_imports')->where('id', $read->id)->update(['status' => 'paused']);
            }
        });

        $this->assertSame(0, $this->runFor(60)->ran);
        $this->assertTrue($paused);
        $this->assertSame(ImportStatus::Paused, $import->fresh()->status);
        $this->assertNull($import->fresh()->started_at);
        $this->assertSame(['pending'], $this->statuses($import));
        $this->assertSame(0, $import->events()->count());
    }

    public function test_a_query_claimed_by_someone_else_is_left_to_them(): void
    {
        $this->fakeEmptyCommons();
        $import = $this->makeImport(['pending', 'pending']);
        $firstId = $import->searches()->min('id');
        // Claim the first query between the runner's look and its own claim.
        $stolen = false;
        DB::listen(function (QueryExecuted $query) use (&$stolen, $firstId): void {
            if (! $stolen && preg_match('/^select min\(.*car_searches/', $query->sql) === 1) {
                $stolen = true;
                DB::table('car_searches')->where('id', $firstId)->update(['status' => 'running', 'claimed_at' => now()]);
            }
        });

        $report = $this->runFor(60);

        $this->assertTrue($stolen);
        $this->assertSame(1, $report->ran);
        $this->assertSame(['running', 'completed'], $this->statuses($import));
        $this->assertSame(ImportStatus::Running, $import->fresh()->status);
    }

    public function test_it_waits_between_queries_and_counts_the_wait_in_the_budget(): void
    {
        Sleep::fake(syncWithCarbon: true);
        config()->set('cars-images.bulk_run_sleep_seconds_between_queries', 1);
        $this->fakeEmptyCommons();
        $import = $this->makeImport(['pending', 'pending', 'pending', 'pending']);

        $this->assertSame(3, $this->runFor(2)->ran);
        $this->assertSame(['completed', 'completed', 'completed', 'pending'], $this->statuses($import));
        Sleep::assertSequence([Sleep::for(1)->second(), Sleep::for(1)->second()]);
    }

    public function test_it_does_not_wait_after_a_reused_result(): void
    {
        Sleep::fake(syncWithCarbon: true);
        config()->set('cars-images.bulk_run_sleep_seconds_between_queries', 1);
        $this->fakeEmptyCommons();
        $this->makeImport(['completed', 'completed'], ['status' => ImportStatus::Finished]);
        $this->makeImport(['pending', 'pending', 'pending']);

        $report = $this->runFor(60);

        $this->assertSame(2, $report->reused);
        $this->assertSame(1, $report->ran);
        // Only the query that went to Wikimedia is followed by a wait.
        Sleep::assertSleptTimes(1);
    }

    public function test_reused_results_still_respect_the_budget(): void
    {
        $this->makeImport(['completed', 'completed'], ['status' => ImportStatus::Finished]);
        $this->makeImport(['pending', 'pending']);

        $this->assertSame(1, $this->runFor(0)->reused);
    }

    public function test_a_busy_lock_means_nothing_runs(): void
    {
        Http::fake();
        $import = $this->makeImport(['pending']);
        Cache::lock('cars-runner', 60)->get();

        $this->assertTrue($this->runFor(60)->lockBusy);
        Http::assertNothingSent();
        $this->assertSame(['pending'], $this->statuses($import));
        $this->assertNull(RunnerState::current()->last_ran_at);
    }

    public function test_the_lock_is_released_after_a_run(): void
    {
        $this->assertFalse($this->runFor(60)->lockBusy);
        $this->assertFalse($this->runFor(60)->lockBusy);
    }

    public function test_a_dead_runners_lock_expires(): void
    {
        Cache::lock('cars-runner', 50 + 300)->get();

        $this->travel(351)->seconds();

        $this->assertFalse($this->runFor(60)->lockBusy);
    }

    public function test_the_lock_lasts_for_the_budget_plus_the_extra_seconds(): void
    {
        $freeAfter = [];
        Http::fake(function () use (&$freeAfter) {
            if ($freeAfter === []) {
                $this->travel(349)->seconds();
                $freeAfter[349] = Cache::lock('cars-runner', 1)->get();
                $this->travel(2)->seconds();
                $freeAfter[351] = Cache::lock('cars-runner', 1)->get();
            }

            return Http::response(['query' => ['pages' => []]], 200);
        });
        $this->makeImport(['pending']);

        $this->runFor(50);

        $this->assertSame([349 => false, 351 => true], $freeAfter);
    }

    public function test_it_writes_a_heartbeat(): void
    {
        $this->runFor(60);

        $this->assertTrue(RunnerState::current()->last_ran_at->equalTo(now()));
    }

    public function test_stale_claims_return_to_pending(): void
    {
        $this->fakeEmptyCommons();
        $stale = $this->makeImport(['running']);
        $stale->searches()->update(['claimed_at' => now()->subMinutes(6)]);
        $recent = $this->makeImport(['running']);
        $recent->searches()->update(['claimed_at' => now()->subMinutes(2)]);

        $this->runFor(0);

        $this->assertSame(['completed'], $this->statuses($stale));
        $this->assertSame(['running'], $this->statuses($recent));
    }

    public function test_an_import_with_only_in_flight_queries_is_skipped_not_spun(): void
    {
        $import = $this->makeImport(['running']);
        $import->searches()->update(['claimed_at' => now()->subMinute()]);

        $this->assertSame(0, $this->runFor(60)->ran);
        $this->assertSame(ImportStatus::Running, $import->fresh()->status);
    }

    public function test_an_import_with_nothing_pending_finishes_and_frees_the_line(): void
    {
        $this->fakeEmptyCommons();
        $empty = $this->makeImport([]);
        $next = $this->makeImport(['pending']);

        $report = $this->runFor(60);

        $this->assertSame(ImportStatus::Finished, $empty->fresh()->status);
        $this->assertSame(['completed'], $this->statuses($next));
        $this->assertSame([$empty->id, $next->id], $report->finishedImportIds);
    }

    public function test_a_block_pauses_the_runner_and_keeps_the_query(): void
    {
        $this->fakeBlock();
        $import = $this->makeImport(['pending', 'pending']);

        $report = $this->runFor(60);

        $this->assertTrue($report->blocked);
        $this->assertSame(0, $report->failed);
        $this->assertSame(['pending', 'pending'], $this->statuses($import));
        $this->assertNull($import->searches()->first()->claimed_at);
        Http::assertSentCount(1);

        $state = RunnerState::current();
        $this->assertTrue($state->blocked_until->equalTo(now()->addSeconds(600)));
        $this->assertTrue($state->blocked_since->equalTo(now()));

        $event = $import->events()->where('type', ImportEvent::TYPE_BLOCKED)->sole();
        $this->assertSame(
            'Paused: Wikimedia asked us to slow down (retrying '.now()->addSeconds(600)->format('H:i').')',
            $event->message,
        );
        $this->assertSame($state->blocked_until->toIso8601String(), $event->details['retry_at']);
        $this->assertSame(429, $event->details['http_status']);
    }

    public function test_a_busy_wikimedia_does_not_complete_a_query_as_empty(): void
    {
        Http::fake(['*' => Http::response(['error' => ['code' => 'maxlag', 'info' => 'Lagged.']], 200, ['Retry-After' => '5'])]);
        $import = $this->makeImport(['pending']);

        $report = $this->runFor(60);

        $this->assertTrue($report->blocked);
        $this->assertSame(['pending'], $this->statuses($import));
    }

    public function test_a_failed_reuse_is_reported_and_asks_wikimedia_instead(): void
    {
        $this->fakeEmptyCommons();
        Exceptions::fake();
        $this->mock(EarlierResultReuser::class)
            ->shouldReceive('reuse')->once()->andThrow(new RuntimeException('Copy failed.'));
        $import = $this->makeImport(['pending']);

        $report = $this->runFor(60);

        $this->assertSame(1, $report->ran);
        $this->assertSame(['completed'], $this->statuses($import));
        Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'Copy failed.');
    }

    public function test_without_retry_after_the_default_pause_applies(): void
    {
        Http::fake(['*' => Http::response('Too Many Requests', 429)]);
        $this->makeImport(['pending']);

        $this->runFor(60);

        $this->assertTrue(RunnerState::current()->blocked_until->equalTo(now()->addMinutes(15)));
    }

    public function test_while_blocked_nothing_runs(): void
    {
        Http::fake();
        $import = $this->makeImport(['pending']);
        RunnerState::current()->update(['blocked_until' => now()->addMinute()]);

        $this->assertTrue($this->runFor(60)->blocked);
        Http::assertNothingSent();
        $this->assertSame(['pending'], $this->statuses($import));
    }

    public function test_the_retry_time_in_the_message_uses_the_display_timezone(): void
    {
        config()->set('cars-images.display_timezone', 'Asia/Manila');
        $this->travelTo('2026-12-23 05:00:00');
        $this->fakeBlock();
        $import = $this->makeImport(['pending']);

        $this->runFor(60);

        $event = $import->events()->where('type', ImportEvent::TYPE_BLOCKED)->sole();
        $this->assertStringEndsWith('(retrying 13:10)', $event->message);
        $this->assertSame('2026-12-23T05:10:00+00:00', $event->details['retry_at']);
    }

    public function test_a_second_block_keeps_the_episode_start(): void
    {
        $this->fakeBlock();
        $this->makeImport(['pending']);
        $this->startEpisode(now()->subHour());

        $this->runFor(60);

        $state = RunnerState::current();
        $this->assertTrue($state->blocked_since->equalTo(now()->subHour()));
        $this->assertTrue($state->blocked_until->equalTo(now()->addSeconds(600)));
        $this->assertNull($state->block_alert_sent_at);
    }

    public function test_the_first_success_after_a_block_ends_the_episode(): void
    {
        $this->fakeEmptyCommons();
        $import = $this->makeImport(['pending', 'pending']);
        $this->startEpisode(now()->subHours(4), ['block_alert_sent_at' => now()->subHour()]);

        $this->runFor(60);

        $state = RunnerState::current();
        $this->assertNull($state->blocked_since);
        $this->assertNull($state->blocked_until);
        $this->assertNull($state->block_alert_sent_at);
        $this->assertSame(
            ['Search resumed'],
            $import->events()->where('type', ImportEvent::TYPE_UNBLOCKED)->pluck('message')->all(),
        );
    }

    public function test_a_reused_result_does_not_end_the_block_episode(): void
    {
        $this->makeImport(['completed'], ['status' => ImportStatus::Finished]);
        $import = $this->makeImport(['pending']);
        $this->startEpisode(now()->subHour());

        $this->assertSame(1, $this->runFor(60)->reused);
        $this->assertTrue(RunnerState::current()->blocked_since->equalTo(now()->subHour()));
        $this->assertSame(0, $import->events()->where('type', ImportEvent::TYPE_UNBLOCKED)->count());
    }

    public function test_no_alert_before_the_alert_window(): void
    {
        Event::fake([WikimediaBlockPersisting::class]);
        $this->startEpisode(now()->subHours(3)->addMinute(), ['blocked_until' => now()->addMinutes(5)]);

        $this->runFor(60);

        Event::assertNotDispatched(WikimediaBlockPersisting::class);
        $this->assertNull(RunnerState::current()->block_alert_sent_at);
    }

    public function test_a_persisting_block_alerts_once(): void
    {
        Event::fake([WikimediaBlockPersisting::class]);
        $this->makeImport(['pending'], ['status' => ImportStatus::Paused]);
        $running = $this->makeImport(['pending'], ['status' => ImportStatus::Running]);
        $since = now()->subHours(3)->subMinute();
        $this->startEpisode($since, ['blocked_until' => now()->addMinutes(5)]);
        $alertedAt = now();

        $this->runFor(60);

        Event::assertDispatched(
            WikimediaBlockPersisting::class,
            fn (WikimediaBlockPersisting $event) => $event->blockedSince->equalTo($since)
                && $event->runningImport?->id === $running->id,
        );
        $this->assertTrue(RunnerState::current()->block_alert_sent_at->equalTo($alertedAt));

        $this->travel(1)->minutes();
        $this->runFor(60);

        Event::assertDispatchedTimes(WikimediaBlockPersisting::class, 1);
        $this->assertTrue(RunnerState::current()->block_alert_sent_at->equalTo($alertedAt));
    }

    public function test_reused_results_count_as_reused_not_ran(): void
    {
        Http::fake();
        $this->makeImport(['completed'], ['status' => ImportStatus::Finished]);
        $import = $this->makeImport(['pending']);

        $report = $this->runFor(60);

        $this->assertSame(1, $report->reused);
        $this->assertSame(0, $report->ran);
        $this->assertSame(['completed'], $this->statuses($import));
        Http::assertNothingSent();
    }

    private function runFor(int $seconds): RunnerReport
    {
        return app(BackgroundRunner::class)->run($seconds);
    }

    private function fakeEmptyCommons(): void
    {
        Http::fake(['*' => Http::response(['query' => ['pages' => []]], 200)]);
    }

    private function fakeBlock(): void
    {
        Http::fake(['*' => Http::response('Too Many Requests', 429, ['Retry-After' => '600'])]);
    }

    /**
     * A block that began at $since, and whose wait is over unless overridden.
     *
     * @param  array<string, mixed>  $overrides
     */
    private function startEpisode(mixed $since, array $overrides = []): void
    {
        RunnerState::current()->update([
            'blocked_since' => $since,
            'blocked_until' => now()->subMinute(),
            ...$overrides,
        ]);
    }

    /**
     * @return list<string>
     */
    private function statuses(CsvImport $import): array
    {
        return CarSearch::where('csv_import_id', $import->id)->orderBy('id')->pluck('status')->all();
    }
}
