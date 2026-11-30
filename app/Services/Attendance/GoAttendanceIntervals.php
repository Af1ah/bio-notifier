<?php

namespace App\Services\Attendance;

use DateTimeInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Process;

final class GoAttendanceIntervals
{
    public function merge(array $intervals): ?array
    {
        $binary = config('attendance.interval_binary');
        if (! is_string($binary) || $binary === '' || count($intervals) < 256 || count($intervals) > 8192) {
            return null;
        }

        $binary = realpath($binary);
        if ($binary === false || ! is_file($binary) || ! is_executable($binary)) {
            return null;
        }

        $intervals = array_values($intervals);
        $input = [];
        $zone = null;
        foreach ($intervals as [$start, $end]) {
            if (! $start instanceof DateTimeInterface || ! $end instanceof DateTimeInterface
                || $start->format('u') !== '000000' || $end->format('u') !== '000000') {
                return null;
            }
            $zone ??= $start->getTimezone()->getName();
            if ($start->getTimezone()->getName() !== $zone || $end->getTimezone()->getName() !== $zone) {
                return null;
            }
            $input[] = [$start->getTimestamp(), $end->getTimestamp()];
        }

        try {
            $process = Process::input(json_encode($input, JSON_THROW_ON_ERROR))
                ->env(['GOMAXPROCS' => '1'])
                ->timeout(1)
                ->run([$binary]);
            if ($process->failed() || strlen($process->output()) > 131072) {
                return null;
            }
            $indexes = json_decode($process->output(), true, 8, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            return null;
        }
        if (! is_array($indexes) || ! array_is_list($indexes) || count($indexes) > count($input)) {
            return null;
        }

        $merged = [];
        $previousEnd = null;
        foreach ($indexes as $pair) {
            if (! is_array($pair) || ! array_is_list($pair) || count($pair) !== 2
                || ! is_int($pair[0]) || ! is_int($pair[1]) || ! isset($input[$pair[0]], $input[$pair[1]])) {
                return null;
            }
            [$first, $last] = $pair;
            $start = $input[$first][0];
            $end = $input[$last][1];
            if ($end <= $start || ($previousEnd !== null && $start <= $previousEnd)) {
                return null;
            }
            $merged[] = [Carbon::instance($intervals[$first][0]), Carbon::instance($intervals[$last][1])];
            $previousEnd = $end;
        }

        return $merged ?: null;
    }
}
