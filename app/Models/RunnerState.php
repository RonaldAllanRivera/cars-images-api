<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * The background runner's heartbeat and Wikimedia block, in a single row.
 *
 * Kept in the database rather than the cache, so that clearing the cache
 * cannot make a healthy runner look stalled.
 */
class RunnerState extends Model
{
    protected $fillable = [
        'id',
        'last_ran_at',
        'blocked_until',
        'blocked_since',
        'block_alert_sent_at',
        'stall_alert_sent_at',
    ];

    protected function casts(): array
    {
        return [
            'last_ran_at' => 'immutable_datetime',
            'blocked_until' => 'immutable_datetime',
            'blocked_since' => 'immutable_datetime',
            'block_alert_sent_at' => 'immutable_datetime',
            'stall_alert_sent_at' => 'immutable_datetime',
        ];
    }

    public static function current(): self
    {
        return self::query()->firstOrCreate(['id' => 1]);
    }
}
