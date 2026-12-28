<?php

namespace App\Events;

use App\Models\CsvImport;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Fired once per block episode, when Wikimedia has kept the runner waiting
 * for block_alert_hours.
 */
class WikimediaBlockPersisting
{
    use Dispatchable;

    public function __construct(
        public CarbonImmutable $blockedSince,
        public ?CsvImport $runningImport,
    ) {}
}
