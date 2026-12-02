<?php

use App\Models\Attendance;
use App\Models\AttendancePenalty;
use App\Models\AttendancePenaltyRule;
use App\Models\Employee;
use App\Models\PayrollPeriod;
use App\Models\Tenant;
use App\Models\User;
use App\Support\AttendanceFines;
use Database\Seeders\AvanaDemoSeeder;

/**
 * An automatic late fine is frozen once the payroll that paid it is locked —
 * the payroll of the employee's own cycle, not any locked period that happens
 * to cover the date.
 */
beforeEach(function (): void {
    $this->seed(AvanaDemoSeeder::class);

    $admin = User::where('email', 'rina.a@nusantara.co.id')->firstOrFail();
    $this->tenant = Tenant::findOrFail($admin->tenant_id);
    $this->office = Employee::forTenant($this->tenant->id)->orderBy('id')->firstOrFail();
    $this->crew = Employee::forTenant($this->tenant->id)->whereKeyNot($this->office->id)->orderBy('id')->firstOrFail();
    $this->office->update(['payday_id' => null]);
    putOnWeeklyPayday($this->crew);

    $this->rule = AttendancePenaltyRule::create([
        'tenant_id' => $this->tenant->id, 'violation_type' => 'late',
        'min_minutes' => 10, 'max_minutes' => 30, 'penalty_type' => 'deduction', 'amount' => 20_000, 'is_active' => true,
    ]);

    foreach ([$this->office, $this->crew] as $employee) {
        Attendance::where('employee_id', $employee->id)->whereDate('date', '2026-03-03')->delete();
        Attendance::create([
            'tenant_id' => $this->tenant->id, 'employee_id' => $employee->id,
            'date' => '2026-03-03', 'status' => 'late', 'late_minutes' => 20,
        ]);
    }
});

function fineOf(object $ctx, Employee $employee): float
{
    return (float) AttendancePenalty::where('tenant_id', $ctx->tenant->id)
        ->where('employee_id', $employee->id)
        ->whereDate('date', '2026-03-03')
        ->value('amount');
}

it('re-prices a monthly employee\'s fine under a locked weekly payroll, but not the crew\'s', function (): void {
    AttendanceFines::generate($this->tenant->id, '2026-03-01', '2026-03-31');

    PayrollPeriod::create([
        'tenant_id' => $this->tenant->id, 'code' => 'WK-LOCK', 'name' => 'Minggu terkunci', 'cycle' => 'weekly',
        'start_date' => '2026-03-01', 'end_date' => '2026-03-07', 'status' => 'locked',
    ]);
    $this->rule->update(['amount' => 30_000]);

    AttendanceFines::generate($this->tenant->id, '2026-03-01', '2026-03-31');

    expect(fineOf($this, $this->office))->toBe(30_000.0)
        ->and(fineOf($this, $this->crew))->toBe(20_000.0);
});
