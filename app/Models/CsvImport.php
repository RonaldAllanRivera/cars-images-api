<?php

namespace App\Models;

use App\Enums\ImportStatus;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CsvImport extends Model
{
    use HasFactory;

    protected $fillable = [
        'original_filename',
        'total_rows',
        'unique_combos',
        'duplicates_skipped',
        'imported_by',
        'status',
        'started_at',
        'paused_at',
        'cancelled_at',
        'finished_at',
    ];

    /**
     * Matches the column default, so a just-created model has a status
     * without a refresh.
     */
    protected $attributes = [
        'status' => 'queued',
    ];

    protected function casts(): array
    {
        return [
            'total_rows' => 'integer',
            'unique_combos' => 'integer',
            'duplicates_skipped' => 'integer',
            'status' => ImportStatus::class,
            'started_at' => 'immutable_datetime',
            'paused_at' => 'immutable_datetime',
            'cancelled_at' => 'immutable_datetime',
            'finished_at' => 'immutable_datetime',
        ];
    }

    public function searches(): HasMany
    {
        return $this->hasMany(CarSearch::class, 'csv_import_id');
    }

    public function importer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'imported_by');
    }

    public function blockEvents(): HasMany
    {
        return $this->hasMany(WikimediaBlockEvent::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(ImportEvent::class)->orderBy('occurred_at')->orderBy('id');
    }
}
