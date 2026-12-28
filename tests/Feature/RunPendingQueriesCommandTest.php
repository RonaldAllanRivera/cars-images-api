<?php

namespace Tests\Feature;

use App\Models\RunnerState;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\BuildsImports;
use Tests\TestCase;

class RunPendingQueriesCommandTest extends TestCase
{
    use BuildsImports;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('cars-images.bulk_run_sleep_seconds_between_queries', 0);
        Http::fake(['*' => Http::response(['query' => ['pages' => []]], 200)]);
    }

    public function test_it_runs_with_the_configured_budget(): void
    {
        config()->set('cars-images.runner_max_seconds', 0);
        $this->makeImport(['pending', 'pending']);

        $this->assertCommandPrints('Ran 1, reused 0, failed 0.');
    }

    public function test_the_seconds_option_overrides_the_configured_budget(): void
    {
        config()->set('cars-images.runner_max_seconds', 60);
        $this->makeImport(['pending', 'pending']);

        $this->assertCommandPrints('Ran 1, reused 0, failed 0.', ['--seconds' => 0]);
    }

    public function test_it_names_the_imports_it_finished(): void
    {
        $first = $this->makeImport([]);
        $second = $this->makeImport(['failed']);

        $this->assertCommandPrints("Ran 0, reused 0, failed 0. Finished imports: {$first->id}, {$second->id}.");
    }

    public function test_it_reports_a_block(): void
    {
        RunnerState::current()->update(['blocked_until' => now()->addMinutes(5)]);

        $this->assertCommandPrints('Ran 0, reused 0, failed 0. Wikimedia block in force.');
    }

    public function test_it_reports_a_busy_lock(): void
    {
        Cache::lock('cars-runner', 60)->get();

        $this->assertCommandPrints('Another runner is active.');
    }

    public function test_it_is_scheduled_every_minute(): void
    {
        Artisan::call('schedule:list');

        $this->assertMatchesRegularExpression('/^\s*\*\s+\*\s+\*\s+\*\s+\*\s.*cars:run-pending/m', Artisan::output());
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private function assertCommandPrints(string $line, array $options = []): void
    {
        $this->assertSame(0, Artisan::call('cars:run-pending', $options));
        $this->assertSame($line, trim(Artisan::output()));
    }
}
