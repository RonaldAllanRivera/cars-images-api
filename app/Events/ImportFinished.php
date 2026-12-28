<?php

namespace App\Events;

use App\Models\CsvImport;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Fired each time an import runs out of work, so again after a retry.
 */
class ImportFinished
{
    use Dispatchable;

    public function __construct(public CsvImport $import) {}
}
