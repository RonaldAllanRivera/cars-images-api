<?php

use Illuminate\Support\Facades\Schedule;

// No withoutOverlapping(): its lock lasts 24 hours if a run is killed. The
// runner takes its own, much shorter lock.
Schedule::command('cars:run-pending')->everyMinute();
