<?php

namespace Tests\Feature;

use App\Models\GatewayConnection;
use App\Services\Attendance\AttendanceCalculationService;
use App\Services\Attendance\GoAttendanceIntervals;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

class GoAttendanceIntervalsTest extends TestCase
{
    use RefreshDatabase;

    public function test_recalculation_uses_the_gateway_and_falls_back_when_it_is_busy(): void
    {
        [$merge, $intervals] = $this->fixture();
        config(['attendance.gateway_connection_id' => null, 'attendance.interval_binary' => null]);
        $expected = $merge($intervals);
        $origin = 'https://gateway.example.test';
        $token = str_repeat('a', 32);
        $connection = GatewayConnection::create([
            'name' => 'Attendance',
            'management_url' => $origin,
            'management_token' => $token,
            'events_token' => str_repeat('b', 32),
            'enabled' => true,
        ]);
        config(['attendance.gateway_connection_id' => $connection->id, 'device_gateway.allowed_origins' => [$origin]]);
        Http::fake([
            $origin.'/v1/attendance/intervals/merge' => Http::sequence()
                ->push(['intervals' => [[302, 1], [2, 2]]])
                ->pushStatus(429),
        ]);

        $this->assertEquals($expected, app(GoAttendanceIntervals::class)->merge($intervals));
        $this->assertEquals($expected, $merge($intervals));
        Http::assertSentCount(2);
        Http::assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'Bearer '.$token)
            && array_keys($request->data()) === ['intervals']
            && count($request['intervals']) === 303);
    }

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
