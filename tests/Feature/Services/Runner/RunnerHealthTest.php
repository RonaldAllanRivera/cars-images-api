<?php

namespace Tests\Feature\Services\Runner;

use App\Enums\ImportStatus;
use App\Models\RunnerState;
use App\Services\Runner\RunnerHealth;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsImports;
use Tests\TestCase;

class RunnerHealthTest extends TestCase
{
    use BuildsImports;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Stored times have no fractions of a second, so neither may "now".
        $this->freezeSecond();
    }

    public function test_current_creates_the_single_row_once(): void
    {
        RunnerState::current();
        $state = RunnerState::current();

        $this->assertSame(1, RunnerState::count());
        $this->assertSame(1, $state->id);
    }

    public function test_waiting_counts_pending_queries_of_active_imports_only(): void
    {
        $this->makeImport(['pending', 'completed'], ['status' => ImportStatus::Queued]);
        $this->makeImport(['pending', 'pending'], ['status' => ImportStatus::Running]);
        $this->makeImport(['pending'], ['status' => ImportStatus::Paused]);
        $this->makeImport(['pending'], ['status' => ImportStatus::Cancelled]);

        $this->assertSame(3, $this->health()->waitingCount());
    }

    public function test_not_stalled_when_nothing_waits(): void
    {
        $this->assertNull($this->health()->lastRanAt());
        $this->assertFalse($this->health()->isStalled());
    }

    public function test_stalled_when_work_waits_and_the_runner_never_ran(): void
    {
        $this->makeImport(['pending']);

        $this->assertTrue($this->health()->isStalled());
    }

    public function test_stalled_only_after_the_stale_window(): void
    {
        config(['cars-images.runner_stale_minutes' => 10]);
        $this->makeImport(['pending']);

        RunnerState::current()->update(['last_ran_at' => now()->subMinutes(10)]);
        $this->assertFalse($this->health()->isStalled());

        RunnerState::current()->update(['last_ran_at' => now()->subMinutes(11)]);
        $this->assertTrue($this->health()->isStalled());
    }

    public function test_blocked_while_blocked_until_is_in_the_future(): void
    {
        $this->assertFalse($this->health()->isBlocked());

        RunnerState::current()->update(['blocked_until' => now()->addMinutes(5)]);
        $this->assertTrue($this->health()->isBlocked());
        $this->assertTrue($this->health()->blockedUntil()->equalTo(now()->addMinutes(5)));

        RunnerState::current()->update(['blocked_until' => now()->subMinute()]);
        $this->assertFalse($this->health()->isBlocked());
    }

    private function health(): RunnerHealth
    {
        return app(RunnerHealth::class);
    }
}
