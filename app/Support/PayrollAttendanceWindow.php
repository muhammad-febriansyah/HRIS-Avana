<?php

namespace App\Support;

use App\Models\Employee;
use App\Models\Payday;
use App\Models\PayrollPeriod;
use App\Models\SalaryMaster;
use App\Services\SalaryMasterAssignment;
use Carbon\Carbon;

/**
 * The dates a payroll period reads an employee's attendance and overtime
 * over.
 *
 * Mapping Payday, when the employee is in a group, states the cut-off — it is
 * the narrower, more specific answer, so it wins over the Master Gaji window.
 * Without either, the period's own dates stand.
 *
 * Shared by the payroll run and by anything paid alongside it (an incentive
 * counted from attendance), so a payslip line never counts days from a
 * different window than the rest of the payslip.
 */
final class PayrollAttendanceWindow
{
    /**
     * The windows for an employee, looking up their Master Gaji and Payday.
     *
     * @return array{attendance: array{0: string, 1: string}, overtime: array{0: string, 1: string}}|null
     */
    public static function forEmployee(Employee $employee, PayrollPeriod $period): ?array
    {
        $masterId = SalaryMasterAssignment::effectiveMasterId($employee, $period->end_date ?? $period->pay_date);
        $master = $masterId !== null ? SalaryMaster::forTenant($employee->tenant_id)->find($masterId) : null;
        $payday = $employee->payday_id !== null ? Payday::forTenant($employee->tenant_id)->find($employee->payday_id) : null;

        return self::resolve($period, $master, $payday);
    }

    /**
     * The windows from an already-resolved Master Gaji and Payday. Null when
     * the period has no dates to anchor them to.
     *
     * @return array{attendance: array{0: string, 1: string}, overtime: array{0: string, 1: string}}|null
     */
    public static function resolve(PayrollPeriod $period, ?SalaryMaster $master, ?Payday $payday): ?array
    {
        if ($period->start_date === null || $period->end_date === null) {
            return null;
        }

        // A day-of-month cut-off ("26 s.d. 25") describes a month. Laid over a
        // weekly or biweekly period it reopened the whole month on every run,
        // so one late morning was fined — and one worked day paid — once per
        // week. Those periods read their own dates.
        $usesMonthlyCutOff = self::usesMonthlyCutOff($period);

        $paydayRange = $usesMonthlyCutOff && $payday?->cut_off_start_day !== null && $payday?->cut_off_end_day !== null
            ? self::dayRange($period, $payday->cut_off_start_day, $payday->cut_off_end_day, null)
            : null;

        $attendance = $paydayRange
            ?? ($usesMonthlyCutOff && $master?->attendance_start_day !== null && $master?->attendance_end_day !== null
                ? self::dayRange($period, $master->attendance_start_day, $master->attendance_end_day, $master->attendance_period)
                : [$period->start_date->toDateString(), $period->end_date->toDateString()]);

        $overtime = $paydayRange
            ?? ($usesMonthlyCutOff && $master?->overtime_start_day !== null && $master?->overtime_end_day !== null
                ? self::dayRange($period, $master->overtime_start_day, $master->overtime_end_day, $master->overtime_period)
                : $attendance);

        return ['attendance' => $attendance, 'overtime' => $overtime];
    }

    /**
     * Whether the period is a month, so a Payday or Master Gaji day-of-month
     * cut-off can stand in for its dates. A weekly or biweekly period is
     * counted over its own dates instead.
     */
    public static function usesMonthlyCutOff(PayrollPeriod $period): bool
    {
        return ($period->cycle ?? 'monthly') === 'monthly';
    }

    /**
     * Resolve a day-of-month range (e.g. "25 s.d 24") into concrete dates for
     * the payroll month. The end day sits in the payroll month; a start day
     * greater than the end day opens the window in the previous month. "Bulan
     * Lalu" shifts the whole window back one month.
     *
     * @return array{0: string, 1: string}
     */
    public static function dayRange(PayrollPeriod $period, int $startDay, int $endDay, ?string $mode): array
    {
        $anchor = ($period->end_date ?? $period->start_date ?? Carbon::now())->copy();

        $end = $anchor->copy()->day(min($endDay, $anchor->daysInMonth));

        if ($startDay > $endDay) {
            $prev = $anchor->copy()->subMonthNoOverflow();
            $start = $prev->day(min($startDay, $prev->daysInMonth));
        } else {
            $start = $anchor->copy()->day(min($startDay, $anchor->daysInMonth));
        }

        if ($mode === 'bulan_lalu') {
            // Reassign — the app's date casts are immutable, so bare mutators no-op.
            $start = $start->subMonthNoOverflow();
            $end = $end->subMonthNoOverflow();
        }

        return [$start->toDateString(), $end->toDateString()];
    }
}
