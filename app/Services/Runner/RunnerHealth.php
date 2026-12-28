<?php

namespace App\Services\Runner;

use App\Enums\ImportStatus;
use App\Models\CarSearch;
use App\Models\RunnerState;
use Carbon\CarbonImmutable;

/**
 * Whether the background runner is alive, blocked or behind.
 */
class RunnerHealth
{
    public function lastRanAt(): ?CarbonImmutable
    {
        return RunnerState::current()->last_ran_at;
    }

    /**
     * What the runner will do next: pending queries of imports in line.
     * Paused and cancelled imports keep pending rows that do not count.
     */
    public function waitingCount(): int
    {
        return CarSearch::query()
            ->join('csv_imports', 'csv_imports.id', '=', 'car_searches.csv_import_id')
            ->where('car_searches.status', 'pending')
            ->whereIn('csv_imports.status', [ImportStatus::Queued, ImportStatus::Running])
            ->count();
    }

    /**
     * An old heartbeat alone is not a stall: with nothing waiting, nothing
     * is late.
     */
    public function isStalled(): bool
    {
        if ($this->waitingCount() === 0) {
            return false;
        }

        $lastRanAt = $this->lastRanAt();

        return $lastRanAt === null
            || $lastRanAt->isBefore(now()->subMinutes((int) config('cars-images.runner_stale_minutes')));
    }

    public function isBlocked(): bool
    {
        return $this->blockedUntil()?->isFuture() ?? false;
    }

    public function blockedUntil(): ?CarbonImmutable
    {
        return RunnerState::current()->blocked_until;
    }
}
