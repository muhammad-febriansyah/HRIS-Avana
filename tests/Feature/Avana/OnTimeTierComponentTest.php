<?php

use App\Http\Controllers\Avana\PayrollController;
use App\Models\Attendance;
use App\Models\Employee;
use App\Models\EmployeeSalaryComponent;
use App\Models\PayrollComponent;
use App\Models\PayrollPeriod;
use App\Models\PayrollRun;
use App\Models\PayrollRunItem;
use App\Models\SalaryMaster;
use App\Models\SalaryMasterComponent;
use App\Models\Shift;
use App\Models\ShiftSchedule;
use App\Models\Tenant;
use App\Models\User;
use Database\Seeders\AvanaDemoSeeder;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;

use function Pest\Laravel\actingAs;

/**
 * "Per Hari Tepat Waktu (berjenjang)": a meal allowance whose counting rules
 * live in Master Komponen while its tier rate table is priced per Master Gaji.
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

/** Save a tiered component's band table onto a Master Gaji through its setting endpoint. */
function saveMasterTiers(object $ctx, SalaryMaster $master, PayrollComponent $component, array $tiers, bool $included = true): TestResponse
{
    return actingAs($ctx->admin)->put(route('avana.payroll.master-gaji.update', $master), [
        'code' => $master->code,
        'category' => $master->category,
        'is_active' => true,
        'components' => [
            [
                'payroll_component_id' => $component->id,
                'included' => $included,
                'is_bpjs_exempt' => false,
                'is_prorate' => false,
                'is_kompensasi' => false,
                'amount' => 0,
                'tiers' => $tiers,
            ],
        ],
    ]);
}

/** Create the component in Master Komponen and price its tier table on the employee's Master Gaji. */
function mealComponent(object $ctx, array $options = [], ?array $tiers = null): PayrollComponent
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
            ...$options,
        ])
        ->assertSessionHasNoErrors()
        ->assertSessionHas('success');

    $component = PayrollComponent::forTenant($ctx->tenant->id)->where('code', 'UM-TIM')->firstOrFail();
    $master = giveMasterComponent($ctx->employee, $component, 0);
    EmployeeSalaryComponent::where('employee_id', $ctx->employee->id)->where('payroll_component_id', $component->id)->delete();

    saveMasterTiers($ctx, $master, $component, $tiers ?? mealTiers())
        ->assertSessionHasNoErrors()
        ->assertSessionHas('success');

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

it('saves the tier table on Master Gaji rather than Master Komponen', function (): void {
    $component = mealComponent($this);
    $masterRow = SalaryMasterComponent::query()
        ->where('salary_master_id', $this->employee->fresh()->salary_master_id)
        ->where('payroll_component_id', $component->id)
        ->with('tiers')
        ->firstOrFail();

    expect($component->calc_basis)->toBe(PayrollComponent::BASIS_PER_ON_TIME_DAY)
        ->and($component->is_fixed)->toBeFalse()
        ->and($masterRow->tiers->map(fn ($tier): array => [$tier->min_days, $tier->max_days, (float) $tier->amount])->all())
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
    ])->assertSessionHasNoErrors();

    $leader = PayrollComponent::forTenant($this->tenant->id)->where('code', 'UM-LEADER')->firstOrFail();
    $master = giveMasterComponent($this->employee, $leader, 0);
    saveMasterTiers($this, $master, $leader, [['min_days' => 16, 'max_days' => 20, 'amount' => 60000]])
        ->assertSessionHasNoErrors();

    rosteredAttendance($this, array_fill(0, 10, ['present', true]));

    $item = onTimeRun($this);

    expect((float) (earningLine($item, 'Uang Makan Leader') ?? 0))->toBe(0.0)
        ->and($item->calculation_snapshot['on_time_allowances'][0]['min_days'])->toBeNull();
});

it('refuses tiers in Master Komponen, overlapping bands in Master Gaji, and a deduction', function (): void {
    $base = ['name' => 'Uang Makan', 'basis_type' => 'fixed', 'calc_basis' => PayrollComponent::BASIS_PER_ON_TIME_DAY];

    actingAs($this->admin)->post(route('avana.payroll.komponen.component.store'), [
        ...$base, 'code' => 'UM-A', 'group' => 'penerimaan',
        'tiers' => mealTiers(),
    ])->assertSessionHasErrors('tiers');

    actingAs($this->admin)->post(route('avana.payroll.komponen.component.store'), [
        ...$base, 'code' => 'UM-C', 'group' => 'potongan',
    ])->assertSessionHasErrors('calc_basis');

    expect(PayrollComponent::forTenant($this->tenant->id)->whereIn('code', ['UM-A', 'UM-C'])->pluck('code')->all())->toBe([]);

    $component = mealComponent($this);
    $master = SalaryMaster::findOrFail($this->employee->fresh()->salary_master_id);

    saveMasterTiers($this, $master, $component, [
        ['min_days' => 1, 'max_days' => 12, 'amount' => 30000],
        ['min_days' => 11, 'max_days' => 15, 'amount' => 35000],
    ])->assertSessionHasErrors('components.0.tiers');
});

it('drops the tier table on Master Gaji when the component is unchecked', function (): void {
    $component = mealComponent($this);
    $master = SalaryMaster::findOrFail($this->employee->fresh()->salary_master_id);

    saveMasterTiers($this, $master, $component, [], included: false)->assertSessionHasNoErrors();

    expect(
        SalaryMasterComponent::query()
            ->where('salary_master_id', $master->id)
            ->where('payroll_component_id', $component->id)
            ->exists(),
    )->toBeFalse();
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
            ->assertOk()
            ->viewData('page')['props']['components'],
    )->firstWhere('id', $basic->id);

    expect($row['tiered'])->toBeFalse()
        ->and($row['tier_detail'])->toBeNull();
});

it('lets two Master Gaji templates price the same tiered component differently', function (): void {
    $component = mealComponent($this);
    $otherMaster = SalaryMaster::create([
        'tenant_id' => $this->tenant->id,
        'code' => 'MG-LEADER',
        'category' => 'Leader',
        'is_active' => true,
    ]);

    saveMasterTiers($this, $otherMaster, $component, [
        ['min_days' => 1, 'max_days' => null, 'amount' => 75000],
    ])->assertSessionHasNoErrors();

    $this->employee->update(['salary_master_id' => $otherMaster->id]);
    rosteredAttendance($this, array_fill(0, 12, ['present', true]));

    expect(earningLine(onTimeRun($this), 'Uang Makan Tim'))->toBe(900_000.0);
});
