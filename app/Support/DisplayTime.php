<?php

namespace App\Support;

use Carbon\CarbonInterface;

/**
 * Every time a person reads is formatted here, in one zone and one style.
 *
 * The app itself runs in UTC. Only the text shown to people is converted.
 */
class DisplayTime
{
    public static function moment(?CarbonInterface $at): string
    {
        if ($at === null) {
            return '–';
        }

        // copy(): setTimezone() would change a mutable Carbon in place.
        return $at->copy()
            ->setTimezone(config('cars-images.display_timezone'))
            ->format('M j H:i');
    }

    public static function ago(?CarbonInterface $at): string
    {
        if ($at === null) {
            return 'never';
        }

        return self::duration(now()->getTimestamp() - $at->getTimestamp()).' ago';
    }

    /**
     * Every unit rounds down; a negative duration counts as zero.
     */
    public static function duration(int $seconds): string
    {
        $seconds = max(0, $seconds);

        if ($seconds < 60) {
            return "{$seconds} s";
        }

        $minutes = intdiv($seconds, 60);
        if ($minutes < 60) {
            return "{$minutes} min";
        }

        $hours = intdiv($minutes, 60);
        if ($hours < 24) {
            return self::pair("{$hours} h", $minutes % 60, 'min');
        }

        return self::pair(intdiv($hours, 24).' d', $hours % 24, 'h');
    }

    public static function ordinal(int $n): string
    {
        if (in_array($n % 100, [11, 12, 13], true)) {
            return "{$n}th";
        }

        return $n.match ($n % 10) {
            1 => 'st',
            2 => 'nd',
            3 => 'rd',
            default => 'th',
        };
    }

    private static function pair(string $larger, int $smaller, string $unit): string
    {
        return $smaller === 0 ? $larger : "{$larger} {$smaller} {$unit}";
    }
}
