<?php

use App\Http\Controllers\Avana\PayrollController;
use App\Models\Attendance;
use App\Models\Employee;
use App\Models\EmployeeSalaryComponent;
use App\Models\PayrollComponent;
use App\Models\PayrollPeriod;
use App\Models\PayrollRun;
use App\Models\PayrollRunItem;
use App\Models\Shift;
use App\Models\ShiftSchedule;
use App\Models\Tenant;
use App\Models\User;
use Database\Seeders\AvanaDemoSeeder;
use Illuminate\Support\Facades\Route;

use function Pest\Laravel\actingAs;

/**
 * "Per Hari Tepat Waktu (berjenjang)": a meal allowance set up in Master
 * Komponen, paid per on-time day at the rate of the band the employee's
 * count of such days falls in, and handed out through Master Gaji.
 */
beforeEach(function (): void {
    $this->withoutVite();
    $this->seed(AvanaDemoSeeder::class);

    $this->admin = User::where('email', 'rina.a@nusantara.co.id')->firstOrFail();
    $this->tenant = Tenant::findOrFail($this->admin->tenant_id);
    $this->period = PayrollPeriod::forTenant($this->tenant->id)->where('status', 'draft')->orderByDesc('start_date')->firstOrFail();
    $this->employee = Employee::forTenant($this->tenant->id)->whereNotNull('position_id')->orderBy('id')->firstOrFail();
    $this->employee->update(['payday_id' => null]);

    Route::middleware('web')->prefix('spec-ontime')->group(function (): void {
        Route::post('payroll/run', [PayrollController::class, 'run']);
    });
});

/** The client's meal-allowance table. */
function mealTiers(): array
{
    return [
        ['min_days' => 1, 'max_days' => 10, 'amount' => 30000],
        ['min_days' => 11, 'max_days' => 15, 'amount' => 35000],
        ['min_days' => 16, 'max_days' => 20, 'amount' => 40000],
        ['min_days' => 21, 'max_days' => 23, 'amount' => 45000],
        ['min_days' => 24, 'max_days' => null, 'amount' => 50000],
    ];
}

/** Create the component through Master Komponen and put it on the employee's Master Gaji. */
function mealComponent(object $ctx, array $options = []): PayrollComponent
{
    actingAs($ctx->admin)
        ->post(route('avana.payroll.komponen.component.store'), [
            'code' => 'UM-TIM',
            'name' => 'Uang Makan Tim',
            'group' => 'penerimaan',
            'calc_basis' => PayrollComponent::BASIS_PER_ON_TIME_DAY,
            'basis_type' => 'fixed',
            'is_taxable' => true,
            'show_on_slip' => true,
            'tiers' => mealTiers(),
            ...$options,
        ])
        ->assertSessionHasNoErrors()
        ->assertSessionHas('success');

    $component = PayrollComponent::forTenant($ctx->tenant->id)->where('code', 'UM-TIM')->firstOrFail();
    giveMasterComponent($ctx->employee, $component, 0);
    EmployeeSalaryComponent::where('employee_id', $ctx->employee->id)->where('payroll_component_id', $component->id)->delete();

    return $component;
}

/**
 * Attendance from the period's first day: each entry a status and whether a
 * shift was rostered that day.
 *
 * @param  list<array{0: string, 1: bool}>  $days
 */
function rosteredAttendance(object $ctx, array $days): void
{
    $shift = Shift::firstOrCreate(
        ['tenant_id' => $ctx->tenant->id, 'code' => 'PAGI-UM'],
        ['name' => 'Pagi 07–17', 'start_time' => '07:00:00', 'end_time' => '17:00:00', 'late_tolerance_minutes' => 5, 'status' => 'active'],
    );

    Attendance::where('employee_id', $ctx->employee->id)->delete();

    foreach ($days as $index => [$status, $rostered]) {
        $date = $ctx->period->start_date->copy()->addDays($index)->toDateString();

        if ($rostered) {
            ShiftSchedule::create(['tenant_id' => $ctx->tenant->id, 'employee_id' => $ctx->employee->id, 'shift_id' => $shift->id, 'date' => $date]);
        }

        Attendance::create([
            'tenant_id' => $ctx->tenant->id, 'employee_id' => $ctx->employee->id, 'branch_id' => $ctx->employee->branch_id,
            'date' => $date, 'status' => $status, 'shift_id' => $rostered ? $shift->id : null,
        ]);
    }
}

function onTimeRun(object $ctx): PayrollRunItem
{
    actingAs($ctx->admin)->post('spec-ontime/payroll/run', ['payroll_period_id' => $ctx->period->id])->assertSessionHas('success');

    $run = PayrollRun::forTenant($ctx->tenant->id)->where('payroll_period_id', $ctx->period->id)->latest('id')->firstOrFail();

    return PayrollRunItem::where('payroll_run_id', $run->id)->where('employee_id', $ctx->employee->id)->firstOrFail();
}

function earningLine(PayrollRunItem $item, string $name): ?float
{
    $row = collect($item->calculation_snapshot['earnings'])->firstWhere('name', $name);

    return $row === null ? null : (float) $row['amount'];
}

it('saves the tier table with the component in Master Komponen', function (): void {
    $component = mealComponent($this);

    expect($component->calc_basis)->toBe(PayrollComponent::BASIS_PER_ON_TIME_DAY)
        ->and($component->is_fixed)->toBeFalse()
        ->and($component->tiers->map(fn ($tier): array => [$tier->min_days, $tier->max_days, (float) $tier->amount])->all())
        ->toBe([[1, 10, 30000.0], [11, 15, 35000.0], [16, 20, 40000.0], [21, 23, 45000.0], [24, null, 50000.0]]);
});

it('pays the band rate for each on-time rostered day, leaving out late and unrostered days', function (): void {
    mealComponent($this);
    rosteredAttendance($this, [
        ...array_fill(0, 22, ['present', true]),
        ...array_fill(0, 2, ['late', true]),
        ...array_fill(0, 3, ['present', false]),
    ]);

    $item = onTimeRun($this);

    // 22 on-time days land in the 21–23 band: 22 × Rp45.000.
    expect(earningLine($item, 'Uang Makan Tim'))->toBe(990_000.0)
        ->and($item->calculation_snapshot['on_time_days'])->toBe(22)
        ->and($item->calculation_snapshot['on_time_allowances'][0])->toMatchArray([
            'days' => 22, 'rate' => 45000.0, 'min_days' => 21, 'max_days' => 23, 'amount' => 990000.0,
        ]);
});

it('moves to the next band as on-time days grow', function (): void {
    mealComponent($this);
    rosteredAttendance($this, array_fill(0, 12, ['present', true]));

    expect(earningLine(onTimeRun($this), 'Uang Makan Tim'))->toBe(420_000.0);
});

it('pays nothing below the first band', function (): void {
    actingAs($this->admin)->post(route('avana.payroll.komponen.component.store'), [
        'code' => 'UM-LEADER', 'name' => 'Uang Makan Leader', 'group' => 'penerimaan',
        'calc_basis' => PayrollComponent::BASIS_PER_ON_TIME_DAY, 'basis_type' => 'fixed', 'show_on_slip' => true,
        'tiers' => [['min_days' => 16, 'max_days' => 20, 'amount' => 60000]],
    ])->assertSessionHasNoErrors();
    $leader = PayrollComponent::forTenant($this->tenant->id)->where('code', 'UM-LEADER')->firstOrFail();
    giveMasterComponent($this->employee, $leader, 0);
    rosteredAttendance($this, array_fill(0, 10, ['present', true]));

    $item = onTimeRun($this);

    expect((float) (earningLine($item, 'Uang Makan Leader') ?? 0))->toBe(0.0)
        ->and($item->calculation_snapshot['on_time_allowances'][0]['min_days'])->toBeNull();
});

it('refuses overlapping bands, a missing table and a deduction', function (): void {
    $base = ['name' => 'Uang Makan', 'basis_type' => 'fixed', 'calc_basis' => PayrollComponent::BASIS_PER_ON_TIME_DAY];

    actingAs($this->admin)->post(route('avana.payroll.komponen.component.store'), [
        ...$base, 'code' => 'UM-A', 'group' => 'penerimaan',
        'tiers' => [['min_days' => 1, 'max_days' => 12, 'amount' => 30000], ['min_days' => 11, 'max_days' => 15, 'amount' => 35000]],
    ])->assertSessionHasErrors('tiers');

    actingAs($this->admin)->post(route('avana.payroll.komponen.component.store'), [
        ...$base, 'code' => 'UM-B', 'group' => 'penerimaan', 'tiers' => [],
    ])->assertSessionHasErrors('tiers');

    actingAs($this->admin)->post(route('avana.payroll.komponen.component.store'), [
        ...$base, 'code' => 'UM-C', 'group' => 'potongan', 'tiers' => mealTiers(),
    ])->assertSessionHasErrors('calc_basis');

    expect(PayrollComponent::forTenant($this->tenant->id)->whereIn('code', ['UM-A', 'UM-B', 'UM-C'])->pluck('code')->all())->toBe([]);
});

it('drops the tier table when the component changes to another basis', function (): void {
    $component = mealComponent($this);

    actingAs($this->admin)->put(route('avana.payroll.komponen.component.update', $component), [
        'code' => 'UM-TIM', 'name' => 'Uang Makan Tim', 'group' => 'penerimaan',
        'calc_basis' => PayrollComponent::BASIS_PER_PRESENT_DAY, 'basis_type' => 'fixed',
    ])->assertSessionHasNoErrors();

    expect($component->tiers()->count())->toBe(0);
});

/** The client's month: 22 on time, 2 late, and 3 present days nobody rostered. */
function clientMonth(object $ctx): void
{
    rosteredAttendance($ctx, [
        ...array_fill(0, 22, ['present', true]),
        ...array_fill(0, 2, ['late', true]),
        ...array_fill(0, 3, ['present', false]),
    ]);
}

it('keeps the company\'s counting rules on the component, defaulting to the strict ones', function (): void {
    $strict = mealComponent($this);

    expect($strict->tier_rate_mode)->toBe(PayrollComponent::TIER_RATE_PER_DAY)
        ->and($strict->tier_counts_late)->toBeFalse()
        ->and($strict->tier_requires_shift)->toBeTrue();
});

it('pays the band as one sum for the month when the company says so', function (): void {
    mealComponent($this, ['tier_rate_mode' => PayrollComponent::TIER_RATE_PER_MONTH]);
    clientMonth($this);

    $item = onTimeRun($this);

    // 22 days land in the 21–23 band: its figure once, not per day.
    expect(earningLine($item, 'Uang Makan Tim'))->toBe(45_000.0)
        ->and($item->calculation_snapshot['on_time_allowances'][0]['mode'])->toBe(PayrollComponent::TIER_RATE_PER_MONTH);
});

it('counts late days when the company says they count', function (): void {
    mealComponent($this, ['tier_counts_late' => true]);
    clientMonth($this);

    // 22 on time + 2 late = 24 days, the 24+ band: 24 × Rp50.000.
    expect(earningLine(onTimeRun($this), 'Uang Makan Tim'))->toBe(1_200_000.0);
});

it('counts days without a rostered shift when the company does not roster', function (): void {
    mealComponent($this, ['tier_requires_shift' => false]);
    clientMonth($this);

    // 22 rostered + 3 unrostered on-time days = 25: 25 × Rp50.000.
    expect(earningLine(onTimeRun($this), 'Uang Makan Tim'))->toBe(1_250_000.0);
});

it('puts the counting rules back to their defaults when the component stops being tiered', function (): void {
    $component = mealComponent($this, ['tier_rate_mode' => PayrollComponent::TIER_RATE_PER_MONTH, 'tier_counts_late' => true, 'tier_requires_shift' => false]);

    actingAs($this->admin)->put(route('avana.payroll.komponen.component.update', $component), [
        'code' => 'UM-TIM', 'name' => 'Uang Makan Tim', 'group' => 'penerimaan',
        'calc_basis' => PayrollComponent::BASIS_PER_PRESENT_DAY, 'basis_type' => 'fixed',
    ])->assertSessionHasNoErrors();

    $component->refresh();

    expect($component->tier_rate_mode)->toBe(PayrollComponent::TIER_RATE_PER_DAY)
        ->and($component->tier_counts_late)->toBeFalse()
        ->and($component->tier_requires_shift)->toBeTrue();
});

it('shows the tier table and its counting rules on the Master Gaji setting screen', function (): void {
    $component = mealComponent($this, ['tier_counts_late' => true]);
    $masterId = $this->employee->fresh()->salary_master_id;

    $row = collect(
        actingAs($this->admin)
            ->get(route('avana.payroll.master-gaji.setting', $masterId))
            ->assertOk()
            ->viewData('page')['props']['components'],
    )->firstWhere('id', $component->id);

    expect($row['tiered'])->toBeTrue()
        ->and($row['tier_detail'])->toMatchArray([
            'mode' => PayrollComponent::TIER_RATE_PER_DAY,
            'counts_late' => true,
            'requires_shift' => true,
        ])
        ->and($row['tier_detail']['tiers'])->toBe([
            ['min_days' => 1, 'max_days' => 10, 'amount' => 30000.0],
            ['min_days' => 11, 'max_days' => 15, 'amount' => 35000.0],
            ['min_days' => 16, 'max_days' => 20, 'amount' => 40000.0],
            ['min_days' => 21, 'max_days' => 23, 'amount' => 45000.0],
            ['min_days' => 24, 'max_days' => null, 'amount' => 50000.0],
        ]);
});

it('sends no tier table for a component paid a plain nominal', function (): void {
    $basic = PayrollComponent::forTenant($this->tenant->id)->where('code', 'BASIC')->firstOrFail();
    giveMasterComponent($this->employee, $basic, 6_000_000);

    $row = collect(
        actingAs($this->admin)
            ->get(route('avana.payroll.master-gaji.setting', $this->employee->fresh()->salary_master_id))
            ->viewData('page')['props']['components'],
    )->firstWhere('id', $basic->id);

    expect($row['tiered'])->toBeFalse()
        ->and($row['tier_detail'])->toBeNull();
});
