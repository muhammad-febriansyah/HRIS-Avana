<?php

use App\Http\Controllers\Avana\PayrollController;
use App\Models\Employee;
use App\Models\EmployeeBpjsProfile;
use App\Models\EmployeeSalaryComponent;
use App\Models\Loan;
use App\Models\Payday;
use App\Models\PayrollComponent;
use App\Models\PayrollPeriod;
use App\Models\PayrollRunItem;
use App\Models\Tenant;
use App\Models\User;
use Database\Seeders\AvanaDemoSeeder;
use Illuminate\Support\Facades\Route;

use function Pest\Laravel\actingAs;

/**
 * A company paying its field crew weekly and its office monthly: each period
 * pays only its own cycle's employees, a week pays its share of the month's
 * fixed money, and BPJS and loan instalments are charged once a month.
 */
beforeEach(function (): void {
    $this->withoutVite();
    $this->seed(AvanaDemoSeeder::class);

    $this->admin = User::where('email', 'rina.a@nusantara.co.id')->firstOrFail();
    $this->tenant = Tenant::findOrFail($this->admin->tenant_id);
    $this->crew = Employee::forTenant($this->tenant->id)->whereNotNull('position_id')->orderBy('id')->firstOrFail();
    $this->office = Employee::forTenant($this->tenant->id)->whereNotNull('position_id')->where('id', '!=', $this->crew->id)->orderBy('id')->firstOrFail();
    $this->office->update(['payday_id' => null]);

    putOnWeeklyPayday($this->crew);

    $basic = PayrollComponent::forTenant($this->tenant->id)->where('code', 'BASIC')->firstOrFail();
    $basic->update(['calc_basis' => 'fixed']);
    giveMasterComponent($this->crew, $basic, 3_100_000);
    EmployeeSalaryComponent::where('employee_id', $this->crew->id)->delete();

    Route::middleware('web')->prefix('spec-weekly')->group(function (): void {
        Route::post('payroll/run', [PayrollController::class, 'run']);
        Route::post('payroll/periods', [PayrollController::class, 'storePeriod']);
    });
});

/**
 * Run each period and return the crew member's payslip per period code.
 *
 * @param  list<array{0: string, 1: string, 2: string, 3?: string}>  $periods
 * @return array<string, PayrollRunItem|null>
 */
function runCyclePeriods(object $ctx, array $periods, ?Employee $employee = null): array
{
    $employee ??= $ctx->crew;
    $items = [];

    foreach ($periods as $row) {
        [$code, $start, $end] = $row;
        $period = PayrollPeriod::create([
            'tenant_id' => $ctx->tenant->id,
            'code' => $code,
            'name' => $code,
            'cycle' => $row[3] ?? 'weekly',
            'start_date' => $start,
            'end_date' => $end,
            'status' => 'draft',
        ]);

        actingAs($ctx->admin)
            ->post('spec-weekly/payroll/run', ['payroll_period_id' => $period->id])
            ->assertSessionHas('success');

        $items[$code] = PayrollRunItem::where('payroll_period_id', $period->id)
            ->where('employee_id', $employee->id)
            ->latest('id')
            ->first();
    }

    return $items;
}

function basicPaid(PayrollRunItem $item): float
{
    return (float) (collect($item->calculation_snapshot['earnings'])->firstWhere('name', 'Gaji Pokok')['amount'] ?? 0);
}

/** March 2026, tiled by four weekly periods (the last one ten days long). */
const MARCH_WEEKS = [
    ['WK-03-1', '2026-03-01', '2026-03-07'],
    ['WK-03-2', '2026-03-08', '2026-03-14'],
    ['WK-03-3', '2026-03-15', '2026-03-21'],
    ['WK-03-4', '2026-03-22', '2026-03-31'],
];

it('pays a weekly crew only in weekly periods and office staff only in monthly ones', function (): void {
    $weekly = runCyclePeriods($this, [MARCH_WEEKS[0]]);
    $officeInWeekly = PayrollRunItem::where('employee_id', $this->office->id)
        ->whereHas('period', fn ($query) => $query->where('code', 'WK-03-1'))
        ->exists();

    $monthly = runCyclePeriods($this, [['MN-04', '2026-04-01', '2026-04-30', 'monthly']]);
    $officeMonthly = runCyclePeriods($this, [['MN-05', '2026-05-01', '2026-05-31', 'monthly']], $this->office);

    expect($weekly['WK-03-1'])->not->toBeNull()
        ->and($officeInWeekly)->toBeFalse()
        ->and($monthly['MN-04'])->toBeNull()
        ->and($officeMonthly['MN-05'])->not->toBeNull();
});

it('adds the weeks of a month up to exactly the monthly basic', function (): void {
    $items = runCyclePeriods($this, MARCH_WEEKS);

    // 7/31, 7/31, 7/31 and 10/31 of 3.100.000.
    expect(array_map(fn (PayrollRunItem $item): float => basicPaid($item), array_values($items)))
        ->toBe([700_000.0, 700_000.0, 700_000.0, 1_000_000.0])
        ->and(array_sum(array_map(fn (PayrollRunItem $item): float => basicPaid($item), $items)))->toBe(3_100_000.0)
        ->and((float) $items['WK-03-1']->calculation_snapshot['cycle_share'])->toBe(round(7 / 31, 6));
});

it('splits a week that crosses into the next month by the days in each', function (): void {
    $item = runCyclePeriods($this, [['WK-X', '2026-03-29', '2026-04-04']])['WK-X'];

    // 3 of March's 31 days, 4 of April's 30.
    expect((float) $item->calculation_snapshot['cycle_share'])->toBe(round(3 / 31 + 4 / 30, 6))
        ->and(basicPaid($item))->toBe(round(3_100_000 * (3 / 31 + 4 / 30)));
});

it('charges BPJS and the loan instalment once a month, in the week holding the 1st', function (): void {
    EmployeeBpjsProfile::create([
        'tenant_id' => $this->tenant->id,
        'employee_id' => $this->crew->id,
        'registered_wage' => 3_100_000,
        'jht_enabled' => true, 'jkk_enabled' => true, 'jkm_enabled' => true,
        'jp_enabled' => true, 'kesehatan_enabled' => true,
        'effective_start_date' => '2026-01-01',
    ]);
    Loan::create([
        'tenant_id' => $this->tenant->id,
        'employee_id' => $this->crew->id,
        'amount' => 3_000_000,
        'tenor_months' => 6,
        'interest_rate' => 0,
        'monthly_installment' => 500_000,
        'paid_installments' => 0,
        'purpose' => 'Uji mingguan',
        'status' => 'approved',
    ]);

    $items = runCyclePeriods($this, MARCH_WEEKS);
    $loanLine = fn (PayrollRunItem $item) => collect($item->calculation_snapshot['deductions'])->firstWhere('name', 'Cicilan Pinjaman');

    expect((float) $items['WK-03-1']->bpjs_employee_total)->toBe(124_000.0)
        ->and((float) $loanLine($items['WK-03-1'])['amount'])->toBe(500_000.0);

    foreach (['WK-03-2', 'WK-03-3', 'WK-03-4'] as $code) {
        expect((float) $items[$code]->bpjs_employee_total)->toBe(0.0)
            ->and($loanLine($items[$code]))->toBeNull();
    }
});

it('pays a weekly group on its period pay date, not a day of the month', function (): void {
    $period = PayrollPeriod::create([
        'tenant_id' => $this->tenant->id,
        'code' => 'WK-PAY',
        'name' => 'WK-PAY',
        'cycle' => 'weekly',
        'start_date' => '2026-03-01',
        'end_date' => '2026-03-07',
        'pay_date' => '2026-03-09',
        'status' => 'draft',
    ]);
    Payday::whereKey($this->crew->payday_id)->update(['pay_mode' => 'date', 'pay_day' => 25]);

    actingAs($this->admin)->post('spec-weekly/payroll/run', ['payroll_period_id' => $period->id])->assertSessionHas('success');

    $item = PayrollRunItem::where('payroll_period_id', $period->id)->where('employee_id', $this->crew->id)->firstOrFail();

    expect($item->calculation_snapshot['payday']['pay_date'])->toBeNull()
        ->and($item->released_at?->toDateString())->toBe('2026-03-08');
});

it('lets a weekly period share days with a monthly one, but not with another weekly one', function (): void {
    PayrollPeriod::create([
        'tenant_id' => $this->tenant->id, 'code' => 'MN-06', 'name' => 'Juni', 'cycle' => 'monthly',
        'start_date' => '2026-06-01', 'end_date' => '2026-06-30', 'status' => 'draft',
    ]);

    actingAs($this->admin)
        ->post('spec-weekly/payroll/periods', ['name' => 'Minggu 1 Juni', 'cycle' => 'weekly', 'start_date' => '2026-06-01', 'end_date' => '2026-06-07'])
        ->assertSessionHasNoErrors()
        ->assertSessionHas('success');

    actingAs($this->admin)
        ->post('spec-weekly/payroll/periods', ['name' => 'Tumpang tindih', 'cycle' => 'weekly', 'start_date' => '2026-06-05', 'end_date' => '2026-06-11'])
        ->assertSessionHasErrors('start_date');
});

it('refuses a weekly run nobody is paid weekly in, saying where to set it', function (): void {
    $this->crew->update(['payday_id' => null]);

    $period = PayrollPeriod::create([
        'tenant_id' => $this->tenant->id, 'code' => 'WK-EMPTY', 'name' => 'WK-EMPTY', 'cycle' => 'weekly',
        'start_date' => '2026-03-01', 'end_date' => '2026-03-07', 'status' => 'draft',
    ]);
    Payday::forTenant($this->tenant->id)->update(['cycle' => 'monthly']);

    actingAs($this->admin)
        ->post('spec-weekly/payroll/run', ['payroll_period_id' => $period->id])
        ->assertSessionHasErrors('payroll');
});

it('saves a weekly payday group without a pay day or a monthly cut-off', function (): void {
    actingAs($this->admin)
        ->post(route('avana.payroll.payday.store'), [
            'code' => 'PD-LAPANGAN',
            'name' => 'Kru Lapangan',
            'cycle' => 'weekly',
            'pay_mode' => 'date',
            'pay_day' => '',
            'cut_off_start_day' => 26,
            'cut_off_end_day' => 25,
            'is_active' => true,
        ])
        ->assertSessionHasNoErrors();

    $payday = Payday::forTenant($this->tenant->id)->where('code', 'PD-LAPANGAN')->firstOrFail();

    expect($payday->cycle)->toBe('weekly')
        ->and($payday->pay_day)->toBeNull()
        ->and($payday->cut_off_start_day)->toBeNull()
        ->and($payday->payLabel())->toBe('Tanggal bayar periode');
});
