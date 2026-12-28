<?php

namespace App\Enums;

enum ImportStatus: string
{
    case Queued = 'queued';
    case Running = 'running';
    case Paused = 'paused';
    case Cancelled = 'cancelled';
    case Finished = 'finished';

    public function label(): string
    {
        return $this->name;
    }

    /**
     * Active imports are the ones in line for the background runner.
     */
    public function isActive(): bool
    {
        return $this === self::Queued || $this === self::Running;
    }
}
