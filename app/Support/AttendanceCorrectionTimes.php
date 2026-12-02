<?php

namespace App\Support;

use App\Models\Employee;
use App\Models\Shift;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

final class AttendanceCorrectionTimes
{
    public static function rangeIsValid(
        Employee $employee,
        string|CarbonInterface $date,
        ?string $clockIn,
        ?string $clockOut,
    ): bool {
        if ($clockIn === null || $clockOut === null || $clockOut > $clockIn) {
            return true;
        }

        $shift = Roster::shiftFor(
            (int) $employee->tenant_id,
            (int) $employee->getKey(),
            $date,
        );

        return $clockOut < $clockIn
            && $shift !== null
            && Roster::crossesMidnight($shift);
    }

    /**
     * The moment a corrected HH:MM time stands for on a work date.
     *
     * On a shift that crosses midnight (15:00–01:00) a time can belong to the
     * work date itself or to the morning after it. The off-duty gap between
     * the shift's end and its next start is split at its midpoint: a time in
     * the earlier half is the tail of the shift, the next morning (a 01:15
     * clock-out); a time in the later half is the run-up to the shift on the
     * work date itself (a 14:50 clock-in ten minutes early). Splitting on the
     * start time alone sent every early arrival to the next day, which made
     * it a clock-in a whole day late.
     *
     * `$notBefore` is the clock-in a clock-out pairs with: a clock-out that
     * would still land before it is moved to the next day.
     */
    public static function onWorkDate(string|CarbonInterface $date, string $time, ?Shift $shift, ?CarbonInterface $notBefore = null): Carbon
    {
        $timestamp = Carbon::parse($date)->startOfDay()->setTimeFromTimeString($time);

        if ($shift !== null && Roster::crossesMidnight($shift) && self::isMorningAfter($time, $shift)) {
            $timestamp->addDay();
        }

        if ($notBefore !== null && $timestamp->lessThan($notBefore)) {
            $timestamp->addDay();
        }

        return $timestamp;
    }

    /**
     * Whether a time on a midnight-crossing shift falls in the earlier half of
     * the off-duty gap — the morning after the work date.
     */
    private static function isMorningAfter(string $time, Shift $shift): bool
    {
        $minutes = fn (string $clock): int => ((int) substr($clock, 0, 2)) * 60 + (int) substr($clock, 3, 2);

        $at = $minutes($time);
        $end = $minutes((string) $shift->end_time);
        $start = $minutes((string) $shift->start_time);
        $midpoint = $end + intdiv($start - $end, 2);

        return $at < $midpoint;
    }
}
