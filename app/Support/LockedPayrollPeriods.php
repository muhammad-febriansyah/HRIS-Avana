<?php

namespace App\Support;

use App\Models\Employee;
use App\Models\Payday;
use App\Models\PayrollPeriod;
use Illuminate\Support\Collection;

/**
 * The tenant's locked payroll periods, asked about one employee's day at a
 * time.
 *
 * A locked period is paid history for the employees it paid — those on its
 * cycle. Once a company runs weekly and monthly payrolls side by side, a
 * locked monthly period says nothing about a weekly crew's days (and the
 * reverse): their Alpa, fines and corrections still belong to a payroll
 * that is open.
 */
final class LockedPayrollPeriods
{
    /**
     * @param  Collection<int, PayrollPeriod>  $periods
     */
    private function __construct(private readonly Collection $periods) {}

    /**
     * The tenant's locked periods, optionally only those ending on or after a
     * date — enough for a caller looking at recent days.
     */
    public static function forTenant(int $tenantId, ?string $endingOnOrAfter = null): self
    {
        return new self(PayrollPeriod::forTenant($tenantId)
            ->where('status', 'locked')
            ->whereNotNull('start_date')
            ->whereNotNull('end_date')
            ->when($endingOnOrAfter !== null, fn ($query) => $query->whereDate('end_date', '>=', $endingOnOrAfter))
            ->get(['id', 'code', 'cycle', 'start_date', 'end_date']));
    }

    /** The locked period of this cycle covering the date, if any. */
    public function covering(string $date, string $cycle): ?PayrollPeriod
    {
        return $this->periods->first(fn (PayrollPeriod $period): bool => ($period->cycle ?? Payday::CYCLE_MONTHLY) === $cycle
            && $period->start_date->toDateString() <= $date
            && $period->end_date->toDateString() >= $date);
    }

    /** Whether a locked period of this cycle covers the date. */
    public function covers(string $date, string $cycle): bool
    {
        return $this->covering($date, $cycle) !== null;
    }

    /**
     * The payroll cycle of each employee, keyed by id. An employee in no
     * payday group, or in one that never chose a cycle, is monthly.
     *
     * @param  iterable<int, int|string>  $employeeIds
     * @return array<int, string>
     */
    public static function cyclesOf(int $tenantId, iterable $employeeIds): array
    {
        $ids = collect($employeeIds)->map(fn ($id): int => (int) $id)->unique()->values();

        if ($ids->isEmpty()) {
            return [];
        }

        return Employee::forTenant($tenantId)
            ->whereIn('id', $ids)
            ->with('payday:id,cycle')
            ->get(['id', 'payday_id'])
            ->mapWithKeys(fn (Employee $employee): array => [(int) $employee->id => $employee->payrollCycle()])
            ->all();
    }
}
