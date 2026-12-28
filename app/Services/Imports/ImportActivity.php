<?php

namespace App\Services\Imports;

use App\Models\CsvImport;
use App\Models\ImportEvent;
use App\Models\User;

class ImportActivity
{
    /**
     * Any event whose message names a time must also store that time in
     * $details, so pages never have to parse the message.
     *
     * @param  array<string, mixed>  $details
     */
    public function record(
        CsvImport $import,
        string $type,
        string $message,
        array $details = [],
        ?User $user = null,
    ): ImportEvent {
        return $import->events()->create([
            'type' => $type,
            'message' => $message,
            'details' => $details,
            'user_id' => $user?->id,
            'occurred_at' => now(),
        ]);
    }
}
