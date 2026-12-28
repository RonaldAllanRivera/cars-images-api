<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One milestone in a CSV import's life, as shown in its activity log.
 *
 * Like ErrorEvent, it has a single time - the moment it happened - so there
 * is no created/updated pair to keep.
 */
class ImportEvent extends Model
{
    public const TYPE_UPLOADED = 'uploaded';

    public const TYPE_STARTED = 'started';

    public const TYPE_BLOCKED = 'blocked';

    public const TYPE_UNBLOCKED = 'unblocked';

    public const TYPE_PAUSED = 'paused';

    public const TYPE_RESUMED = 'resumed';

    public const TYPE_CANCELLED = 'cancelled';

    public const TYPE_FINISHED = 'finished';

    public const TYPE_RETRIED = 'retried';

    public const TYPE_NOTIFIED = 'notified';

    public const TYPE_DOWNLOAD_STARTED = 'download_started';

    public const TYPE_DOWNLOAD_RESUMED = 'download_resumed';

    public const TYPE_DOWNLOAD_FINISHED = 'download_finished';

    public $timestamps = false;

    protected $fillable = [
        'csv_import_id',
        'type',
        'message',
        'details',
        'user_id',
        'occurred_at',
    ];

    protected function casts(): array
    {
        return [
            'details' => 'array',
            'occurred_at' => 'immutable_datetime',
        ];
    }

    public function csvImport(): BelongsTo
    {
        return $this->belongsTo(CsvImport::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
