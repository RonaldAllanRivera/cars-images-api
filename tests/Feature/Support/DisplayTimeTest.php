<?php

namespace Tests\Feature\Support;

use App\Support\DisplayTime;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DisplayTimeTest extends TestCase
{
    public function test_moment_uses_the_display_timezone(): void
    {
        config(['cars-images.display_timezone' => 'Asia/Manila']);

        $this->assertSame('Dec 23 13:02', DisplayTime::moment(CarbonImmutable::parse('2026-12-23 05:02:00', 'UTC')));
    }

    public function test_moment_defaults_to_utc(): void
    {
        $this->assertSame('Dec 3 09:05', DisplayTime::moment(CarbonImmutable::parse('2026-12-03 09:05:40', 'UTC')));
    }

    public function test_moment_does_not_change_the_time_it_was_given(): void
    {
        config(['cars-images.display_timezone' => 'Asia/Manila']);
        $at = Carbon::parse('2026-12-23 05:02:00', 'UTC');

        DisplayTime::moment($at);

        $this->assertSame('UTC', $at->tzName);
    }

    public function test_moment_of_nothing_is_a_dash(): void
    {
        $this->assertSame('–', DisplayTime::moment(null));
    }

    #[DataProvider('durations')]
    public function test_duration(int $seconds, string $expected): void
    {
        $this->assertSame($expected, DisplayTime::duration($seconds));
    }

    /**
     * @return list<array{int, string}>
     */
    public static function durations(): array
    {
        return [
            [0, '0 s'],
            [40, '40 s'],
            [60, '1 min'],
            [119, '1 min'],
            [3599, '59 min'],
            [3600, '1 h'],
            [70680, '19 h 38 min'],
            [86400, '1 d'],
            [97200, '1 d 3 h'],
            [-5, '0 s'],
        ];
    }

    public function test_ago(): void
    {
        $this->freezeTime();

        $this->assertSame('40 s ago', DisplayTime::ago(now()->subSeconds(40)));
        $this->assertSame('12 min ago', DisplayTime::ago(now()->subMinutes(12)));
        $this->assertSame('0 s ago', DisplayTime::ago(now()->addMinute()));
        $this->assertSame('never', DisplayTime::ago(null));
    }

    #[DataProvider('ordinals')]
    public function test_ordinal(int $n, string $expected): void
    {
        $this->assertSame($expected, DisplayTime::ordinal($n));
    }

    /**
     * @return list<array{int, string}>
     */
    public static function ordinals(): array
    {
        return [
            [1, '1st'],
            [2, '2nd'],
            [3, '3rd'],
            [4, '4th'],
            [11, '11th'],
            [12, '12th'],
            [13, '13th'],
            [21, '21st'],
            [22, '22nd'],
            [101, '101st'],
            [111, '111th'],
        ];
    }
}
