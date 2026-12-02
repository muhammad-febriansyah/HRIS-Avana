<?php

use App\Http\Controllers\Avana\PayrollController;
use App\Models\AttendancePenalty;
use App\Models\Employee;
use App\Models\EmployeeBpjsProfile;
use App\Models\Loan;
use App\Models\PayrollComponent;
use App\Models\PayrollPeriod;
use App\Models\PayrollRun;
use App\Models\PayrollRunItem;
use App\Models\Tenant;
use App\Models\User;
use Database\Seeders\AvanaDemoSeeder;
use Illuminate\Support\Facades\Route;

use function Pest\Laravel\actingAs;

/**
 * A payslip never asks the employee to pay the company: deductions that the
 * month's pay cannot cover are carried, not turned into a negative transfer.
 */
beforeEach(function (): void {
    $this->withoutVite();
    $this->seed(AvanaDemoSeeder::class);

    $this->admin = User::where('email', 'rina.a@nusantara.co.id')->firstOrFail();
    $this->tenant = Tenant::findOrFail($this->admin->tenant_id);
    $this->employee = Employee::forTenant($this->tenant->id)->orderBy('id')->firstOrFail();

    Route::middleware('web')->prefix('spec-net')->group(function (): void {
        Route::post('payroll/run', [PayrollController::class, 'run']);
    });

    PayrollPeriod::forTenant($this->tenant->id)->update(['status' => 'locked']);
    $this->period = PayrollPeriod::create([
        'tenant_id' => $this->tenant->id, 'code' => 'MN-2026-05', 'name' => 'Mei 2026',
        'cycle' => 'monthly', 'start_date' => '2026-05-01', 'end_date' => '2026-05-31',
        'status' => 'draft',
    ]);

    // Only a small basic wage, no BPJS: the month's pay is all there is.
    $this->employee->update(['salary_master_id' => null]);
    $this->employee->refresh();
    EmployeeBpjsProfile::where('employee_id', $this->employee->id)->delete();

    $this->payWith = function (float $basicWage): PayrollRunItem {
        $basic = PayrollComponent::forTenant($this->tenant->id)->where('code', 'BASIC')->firstOrFail();
        $basic->update(['calc_basis' => 'fixed']);
        giveMasterComponent($this->employee, $basic, $basicWage);

        actingAs($this->admin)->post('spec-net/payroll/run')->assertSessionHas('success');

        return PayrollRunItem::where(
            'payroll_run_id',
            PayrollRun::where('payroll_period_id', $this->period->id)->latest('id')->value('id'),
        )->where('employee_id', $this->employee->id)->firstOrFail();
    };
});

it('stops a fine larger than the pay at a take-home of zero', function (): void {
    AttendancePenalty::create([
        'tenant_id' => $this->tenant->id,
        'employee_id' => $this->employee->id,
        'date' => '2026-05-06',
        'violation_type' => 'late',
        'penalty_type' => 'deduction',
        'amount' => 150_000,
        'status' => 'active',
    ]);

    $item = ($this->payWith)(100_000);
    $fine = collect($item->calculation_snapshot['deductions'])->firstWhere('name', 'Denda Absensi');

    expect((float) $item->net_salary)->toBe(0.0)
        ->and((float) $fine['amount'])->toBe(100000.0)
        ->and((float) $fine['uncollected'])->toBe(50000.0)
        ->and($item->calculation_snapshot['uncollected_deductions'])->toEqual([['name' => 'Denda Absensi', 'amount' => 50000.0]]);
});

it('carries a loan instalment the pay cannot cover to next month whole', function (): void {
    $loan = Loan::create([
        'tenant_id' => $this->tenant->id,
        'employee_id' => $this->employee->id,
        'amount' => 3_000_000,
        'tenor_months' => 6,
        'interest_rate' => 0,
        'monthly_installment' => 500_000,
        'paid_installments' => 0,
        'purpose' => 'Uji gaji kurang',
        'status' => 'approved',
    ]);

    $item = ($this->payWith)(300_000);
    $lines = collect($item->calculation_snapshot['deductions']);

    // Not half an instalment: none this month, and the loan is not advanced.
    expect((float) $item->net_salary)->toBe(300000.0)
        ->and($lines->firstWhere('name', 'Cicilan Pinjaman'))->toBeNull()
        ->and($item->calculation_snapshot['loan_ids'])->not->toContain($loan->id)
        ->and($item->calculation_snapshot['uncollected_deductions'])->toEqual([['name' => 'Cicilan Pinjaman', 'amount' => 500000.0]]);
});

it('leaves a payslip the pay covers exactly as it was', function (): void {
    AttendancePenalty::create([
        'tenant_id' => $this->tenant->id,
        'employee_id' => $this->employee->id,
        'date' => '2026-05-06',
        'violation_type' => 'late',
        'penalty_type' => 'deduction',
        'amount' => 50_000,
        'status' => 'active',
    ]);

    $item = ($this->payWith)(1_000_000);
    $fine = collect($item->calculation_snapshot['deductions'])->firstWhere('name', 'Denda Absensi');

    expect((float) $item->net_salary)->toBe(950000.0)
        ->and($fine)->not->toHaveKey('uncollected')
        ->and($item->calculation_snapshot['uncollected_deductions'])->toBe([]);
});
