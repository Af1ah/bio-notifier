<?php

namespace Tests\Feature;

use App\Services\Attendance\AttendanceCalculationService;
use App\Services\Attendance\GoAttendanceIntervals;
use Carbon\Carbon;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

class GoAttendanceIntervalsTest extends TestCase
{
    public function test_dense_mixed_intervals_match_php_when_helper_is_enabled(): void
    {
        $binary = config('attendance.interval_binary');
        if (! is_string($binary) || ! is_executable($binary)) {
            $this->markTestSkipped('Set ATTENDANCE_INTERVAL_BINARY to the built helper.');
        }

        [$merge, $intervals] = $this->fixture();
        config(['attendance.interval_binary' => null]);
        $expected = $merge($intervals);
        config(['attendance.interval_binary' => $binary]);

        $this->assertNotNull(app(GoAttendanceIntervals::class)->merge($intervals));
        $this->assertEquals($expected, $merge($intervals));
    }

    public function test_recalculation_continues_when_the_helper_fails_or_returns_invalid_indexes(): void
    {
        [$merge, $intervals] = $this->fixture();
        config(['attendance.interval_binary' => null]);
        $expected = $merge($intervals);
        config(['attendance.interval_binary' => PHP_BINARY]);
        Process::fake([
            '*' => Process::sequence()
                ->push(Process::result(exitCode: 1))
                ->push(Process::result(output: '[[0,99999]]')),
        ]);

        $this->assertEquals($expected, $merge($intervals));
        $this->assertEquals($expected, $merge($intervals));
        Process::assertRanTimes(fn ($process) => $process->command === [realpath(PHP_BINARY)], 2);
    }

    private function fixture(): array
    {
        $merge = new \ReflectionMethod(AttendanceCalculationService::class, 'mergeIntervals');
        $calculator = app(AttendanceCalculationService::class);
        $base = Carbon::parse('2026-11-01 00:30:00', 'America/New_York');
        $intervals = [
            [$base->copy()->addRealMinutes(30), $base->copy()->addRealMinutes(160)],
            [$base->copy()->addRealMinutes(130), $base->copy()->addRealMinutes(310)],
            [$base->copy()->addRealMinutes(400), $base->copy()->addRealMinutes(450)],
        ];
        foreach (range(299, 0) as $minute) {
            $intervals[] = [$base->copy()->addRealMinutes($minute), $base->copy()->addRealMinutes($minute + 1)];
        }

        return [fn (array $ranges) => $merge->invoke($calculator, $ranges), $intervals];
    }
}
