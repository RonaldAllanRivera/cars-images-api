<?php

namespace Tests\Feature\Api;

use App\Auth\TokenAbilities;
use App\Enums\ImportStatus;
use App\Models\CsvImport;
use App\Models\ImportEvent;
use App\Models\RunnerState;
use App\Models\User;
use App\Models\WikimediaBlockEvent;
use App\Policies\CsvImportPolicy;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;

class RunChunkTest extends ApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
    }

    public function test_it_queues_the_import_and_runs_nothing(): void
    {
        $user = $this->actingAsApiUser();
        $import = $this->csvImport($user, ['status' => 'finished']);
        foreach (['pending', 'pending', 'completed'] as $status) {
            $this->search($user, ['csv_import_id' => $import->id, 'status' => $status]);
        }

        $this->postJson('/api/v1/searches/run-chunk', ['csv_import_id' => $import->id])
            ->assertOk()
            ->assertExactJson([
                'outcomes' => [],
                'ran_seconds' => 0,
                'remaining' => 2,
                'blocked' => null,
                'import_status' => 'queued',
            ]);

        $this->assertSame(ImportStatus::Queued, $import->refresh()->status);
        Http::assertNothingSent();
    }

    public function test_it_resumes_a_paused_import(): void
    {
        $user = $this->actingAsApiUser();
        $import = $this->csvImport($user, ['status' => 'paused']);
        $this->search($user, ['csv_import_id' => $import->id, 'status' => 'pending']);

        $this->postJson('/api/v1/searches/run-chunk', ['csv_import_id' => $import->id])
            ->assertOk()
            ->assertJsonPath('import_status', 'queued');

        $event = $import->events()->sole();
        $this->assertSame(ImportEvent::TYPE_RESUMED, $event->type);
        $this->assertSame("Resumed by {$user->name}", $event->message);
    }

    public function test_a_cancelled_import_answers_409(): void
    {
        $user = $this->actingAsApiUser();
        $import = $this->csvImport($user, ['status' => 'cancelled']);
        $pending = $this->search($user, ['csv_import_id' => $import->id, 'status' => 'pending']);
        $failed = $this->search($user, ['csv_import_id' => $import->id, 'status' => 'failed']);

        $this->postJson('/api/v1/searches/run-chunk', ['csv_import_id' => $import->id])
            ->assertConflict()
            ->assertExactJson(['message' => 'This import was cancelled, so it can no longer run.']);

        $this->assertSame(ImportStatus::Cancelled, $import->refresh()->status);
        $this->assertSame('pending', $pending->refresh()->status);
        $this->assertSame('failed', $failed->refresh()->status);
    }

    public function test_it_reports_the_runners_current_block(): void
    {
        $this->freezeSecond();
        $user = $this->actingAsApiUser();
        $import = $this->csvImport($user);
        RunnerState::current()->update(['blocked_until' => now()->addSeconds(600)]);
        WikimediaBlockEvent::create(['status_code' => 503, 'response_excerpt' => '', 'occurred_at' => now()->subHour()]);
        WikimediaBlockEvent::create(['status_code' => 429, 'response_excerpt' => '', 'occurred_at' => now()]);
        WikimediaBlockEvent::create(['status_code' => 403, 'response_excerpt' => '', 'occurred_at' => now()->subDay()]);

        $this->postJson('/api/v1/searches/run-chunk', ['csv_import_id' => $import->id])
            ->assertOk()
            ->assertJsonPath('blocked.status', 429)
            ->assertJsonPath('blocked.retry_after_seconds', 600);
    }

    public function test_a_block_without_an_event_is_reported_as_429(): void
    {
        $user = $this->actingAsApiUser();
        $import = $this->csvImport($user);
        RunnerState::current()->update(['blocked_until' => now()->addMinute()]);

        $this->postJson('/api/v1/searches/run-chunk', ['csv_import_id' => $import->id])
            ->assertOk()
            ->assertJsonPath('blocked.status', 429);
    }

    public function test_a_finished_import_returns_an_empty_success(): void
    {
        $user = $this->actingAsApiUser();
        $import = $this->csvImport($user, ['status' => 'finished']);

        $this->postJson('/api/v1/searches/run-chunk', ['csv_import_id' => $import->id])
            ->assertOk()
            ->assertJsonPath('remaining', 0)
            ->assertJsonPath('import_status', 'finished')
            ->assertJsonCount(0, 'outcomes');
    }

    public function test_running_requires_the_search_run_ability(): void
    {
        $user = $this->actingAsApiUser([TokenAbilities::SEARCH_READ]);
        $import = $this->csvImport($user);
        $search = $this->search($user, ['csv_import_id' => $import->id, 'status' => 'pending']);

        $this->postJson('/api/v1/searches/run-chunk', ['csv_import_id' => $import->id])
            ->assertForbidden();

        $this->assertSame('pending', $search->refresh()->status);
    }

    public function test_it_rejects_an_unknown_import(): void
    {
        $this->actingAsApiUser();

        $this->postJson('/api/v1/searches/run-chunk', ['csv_import_id' => 9999])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['csv_import_id']);
    }

    public function test_it_requires_an_import(): void
    {
        $this->actingAsApiUser();

        $this->postJson('/api/v1/searches/run-chunk', [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['csv_import_id']);
    }

    public function test_running_requires_authentication(): void
    {
        $this->postJson('/api/v1/searches/run-chunk', ['csv_import_id' => 1])
            ->assertUnauthorized();
    }

    public function test_any_authenticated_user_may_run_any_import(): void
    {
        /*
         * Asserted, not assumed. A client naming someone else's import is the
         * shape of an IDOR, and an automated review flagged it as one - so the
         * current answer is written down rather than left to inference.
         *
         * There is no ownership model in this app. `imported_by` records who
         * uploaded, not who owns; every policy is permissive by an explicit
         * decision carried from the original spec ("match Filament: all
         * authenticated users see everything"); and GET /imports,
         * GET /imports/{id} and GET /searches?csv_import_id= already return
         * every import to every authenticated user.
         *
         * If ownership ever arrives, this test fails, which is the point. It
         * has to be changed deliberately rather than quietly still passing
         * while three read endpoints leak what this one started guarding.
         */
        $uploader = User::factory()->create();
        $import = $this->csvImport($uploader, ['status' => 'paused']);
        $search = $this->search($uploader, ['csv_import_id' => $import->id, 'status' => 'pending']);

        // A different user entirely, with a full-ability token.
        $this->actingAsApiUser();

        $this->postJson('/api/v1/searches/run-chunk', ['csv_import_id' => $import->id])
            ->assertOk();

        $this->assertSame('pending', $search->refresh()->status);
        $this->assertSame(ImportStatus::Queued, $import->refresh()->status);
    }

    public function test_the_policy_receives_the_import_being_run(): void
    {
        // The authorization seam takes the object the client named, so an
        // ownership rule has somewhere to live. A class-level gate could not
        // express "not that one" however it was written inside.
        $user = $this->actingAsApiUser();
        $import = $this->csvImport($user);

        $seen = null;
        Gate::policy(CsvImport::class, CsvImportPolicy::class);
        Gate::before(function ($actor, $ability, $arguments) use (&$seen) {
            if ($ability === 'run') {
                $seen = $arguments[0] ?? null;
            }

            return null;
        });

        $this->postJson('/api/v1/searches/run-chunk', ['csv_import_id' => $import->id])
            ->assertOk();

        $this->assertInstanceOf(CsvImport::class, $seen);
        $this->assertSame($import->id, $seen->id);
    }
}
