<?php

namespace App\Services\Runner;

/**
 * What one run of the background runner did.
 */
readonly class RunnerReport
{
    /**
     * @param  int  $ran  queries answered by Wikimedia
     * @param  int  $reused  queries answered from an earlier import
     * @param  bool  $lockBusy  another runner was active, so nothing was done
     * @param  bool  $blocked  a Wikimedia block stopped or prevented the run
     * @param  list<int>  $finishedImportIds
     */
    public function __construct(
        public int $ran = 0,
        public int $reused = 0,
        public int $failed = 0,
        public bool $lockBusy = false,
        public bool $blocked = false,
        public array $finishedImportIds = [],
    ) {}
}
