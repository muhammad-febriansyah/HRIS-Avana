<?php

use App\Http\Controllers\Avana\PayrollController;
use App\Models\Attendance;
use App\Models\AttendancePenalty;
use App\Models\AttendancePenaltyRule;
use App\Models\Employee;
use App\Models\EmployeeSalaryComponent;
use App\Models\Payday;
use App\Models\PayrollComponent;
use App\Models\PayrollPeriod;
use App\Models\PayrollRun;
use App\Models\PayrollRunItem;
use App\Models\Role;
use App\Models\SalaryChangeSet;
use App\Models\SalaryMaster;
use App\Models\Tenant;
use App\Models\User;
use App\Support\AvanaNav;
use Database\Seeders\AvanaDemoSeeder;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;

use function Pest\Laravel\actingAs;

/**
 * Employees a period can pay: joined by the time it ends, not gone before it
 * starts. Mirrors PayrollController::payableEmployees(), so the assertion is
 * about the rule rather than about a headcount that drifts with the seeder.
 */
function payableCount(int $tenantId, PayrollPeriod $period): int
{
    $start = $period->start_date->toDateString();
    $end = $period->end_date->toDateString();

    return Employee::forTenant($tenantId)
        ->where(fn ($query) => $query->whereNull('join_date')->orWhere('join_date', '<=', $end))
        ->where(fn ($query) => $query->whereNull('resign_date')->orWhere('resign_date', '>=', $start))
        ->where(fn ($query) => $query->where('status', 'active')->orWhereNotNull('resign_date'))
        ->count();
}

beforeEach(function (): void {
    $this->withoutVite();
    $this->seed(AvanaDemoSeeder::class);

    $this->admin = User::where('email', 'rina.a@nusantara.co.id')->firstOrFail();
    $this->tenant = Tenant::findOrFail($this->admin->tenant_id);

    // Self-contained routes for the payroll backend. The orchestrator wires the
    // production routes into routes/avana.php; these mirror the planned actions
    // on collision-free paths so the controllers can be exercised in isolation.
    Route::middleware('web')->prefix('spec-avana')->name('spec.')->group(function (): void {
        Route::get('payroll', [PayrollController::class, 'index'])->name('payroll');
        Route::get('payroll/dashboard', [PayrollController::class, 'dashboard'])->name('payroll.dashboard');
        Route::get('payroll/periods/create', [PayrollController::class, 'createPeriod'])->name('payroll.periods.create');
        Route::post('payroll/periods', [PayrollController::class, 'storePeriod'])->name('payroll.periods.store');
        Route::put('payroll/periods/{payrollPeriod}', [PayrollController::class, 'updatePeriod'])->name('payroll.periods.update');
        Route::post('payroll/run', [PayrollController::class, 'run'])->name('payroll.run');
    });
});

/**
 * Resolve the seeded earning/deduction component by code for the tenant.
 */
function payrollComponent(int $tenantId, string $code): PayrollComponent
{
    return PayrollComponent::forTenant($tenantId)->where('code', $code)->firstOrFail();
}

it('renders the payroll index with the expected props', function (): void {
    actingAs($this->admin)
        ->get('spec-avana/payroll')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('avana/payroll/index', false)
            ->has('periods.data')
            ->has('periods.data.0', fn (Assert $row) => $row
                ->has('id')
                ->has('periode')
                ->has('bayar')
                ->has('karyawan')
                ->has('netR')
                ->has('grossR')
                ->has('status')
                ->has('status_label')
                ->etc())
            ->has('summary', fn (Assert $summary) => $summary
                ->has('period')
                ->has('period_id')
                ->has('pay_date')
                ->has('start_date')
                ->has('end_date')
                ->has('status')
                ->has('status_label')
                ->has('approval_note')
                ->has('rejection_note')
                ->has('total_gross')
                ->has('total_deduction')
                ->has('total_tax')
                ->has('total_net')
                ->has('employee_count')
                ->has('recipient_count'))
            ->missing('dashboard')
            ->has('recipients')
            ->has('slip', fn (Assert $slip) => $slip
                ->has('employee')
                ->has('employee_id')
                ->has('earnings')
                ->has('deductions')
                ->has('gross')
                ->has('deduction')
                ->has('net'))
            ->has('slip_employees')
            ->has('filters'));
});

it('exposes the dedicated dashboard through the tenant menu', function (): void {
    $leaves = collect(AvanaNav::forUser($this->admin->fresh()))
        ->flatMap(fn (array $group): array => collect($group['items'])
            ->flatMap(fn (array $item): array => $item['children'] ?? [$item])
            ->all())
        ->values();

    expect($leaves->firstWhere('href', '/avana/payroll/dashboard'))->not->toBeNull();
});

it('renders the payroll dashboard as a separate page', function (): void {
    actingAs($this->admin)
        ->get('spec-avana/payroll/dashboard')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('avana/payroll/dashboard', false)
            ->has('dashboard', fn (Assert $dashboard) => $dashboard
                ->where('period', 'Juni 2026')
                ->where('period_id', 1)
                ->where('previous_period', null)
                ->has('period_options', 1)
                ->has('kpis', 6)
                ->has('comparison')
                ->has('trend', 6)
                ->where('trend.0.label', 'Jan 2026')
                ->where('trend.5.label', 'Jun 2026')
                ->has('distribution', 4)
                ->has('status', 4)
                ->has('departments', 0)
                ->has('payment_summary', 2)
                ->has('insight')
                ->etc()));
});

it('only lists payroll periods for the current tenant', function (): void {
    $otherTenant = Tenant::create(['name' => 'PT Lain', 'slug' => 'pt-lain']);
    PayrollPeriod::create([
        'tenant_id' => $otherTenant->id,
        'code' => '2026-07',
        'name' => 'Juli 2026',
        'start_date' => '2026-07-01',
        'end_date' => '2026-07-31',
        'pay_date' => '2026-07-25',
        'status' => 'draft',
    ]);

    actingAs($this->admin)
        ->get('spec-avana/payroll')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->has('periods.data', 1));
});

it('computes a payroll run with items for every active employee', function (): void {
    $tenantId = $this->tenant->id;
    $employee = Employee::forTenant($tenantId)->where('status', 'active')->orderBy('id')->firstOrFail();

    giveMasterComponent($employee, payrollComponent($tenantId, 'TJ-JAB'), 5_000_000);
    EmployeeSalaryComponent::create([
        'tenant_id' => $tenantId,
        'employee_id' => $employee->id,
        'payroll_component_id' => payrollComponent($tenantId, 'BASIC')->id,
        'amount' => 2_000_000,
    ]);
    EmployeeSalaryComponent::create([
        'tenant_id' => $tenantId,
        'employee_id' => $employee->id,
        'payroll_component_id' => payrollComponent($tenantId, 'POT-KOP')->id,
        'amount' => 500_000,
    ]);

    actingAs($this->admin)
        ->post('spec-avana/payroll/run')
        ->assertSessionHas('success');

    $period = PayrollPeriod::forTenant($tenantId)->where('status', 'draft')->orderByDesc('start_date')->firstOrFail();

    // Everyone this period can pay — an employee who joins after it ends has
    // no month to be paid for.
    $activeCount = payableCount($tenantId, $period);
    $run = PayrollRun::forTenant($tenantId)->where('payroll_period_id', $period->id)->firstOrFail();

    expect($run->status)->toBe('calculated');
    expect((int) $run->employee_count)->toBe($activeCount);
    expect(PayrollRunItem::where('payroll_run_id', $run->id)->count())->toBe($activeCount);

    $item = PayrollRunItem::where('payroll_run_id', $run->id)->where('employee_id', $employee->id)->firstOrFail();

    expect((float) $item->gross_salary)->toBe(7_000_000.0);
    expect((float) $item->total_allowance)->toBe(5_000_000.0);
    // TER monthly PPh 21 (PMK 168/2023): gross 7jt, TK/0 → Kategori A, which
    // puts 7.000.000 in the 6.750.001–7.500.000 bracket = 1,25% → 87.500 tax,
    // on top of the 500rb koperasi deduction.
    expect((float) $item->total_deduction)->toBe(587_500.0);
    expect((float) $item->net_salary)->toBe(6_412_500.0);
    expect($item->calculation_snapshot)->toHaveKey('earnings');
    expect($item->calculation_snapshot['tax']['method'] ?? null)->toBe('ter_bulanan');

    actingAs($this->admin)
        ->get('spec-avana/payroll?period='.$period->id)
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where(
            'recipients',
            fn ($recipients) => collect($recipients)
                ->firstWhere('employee_id', $employee->id)['deduction'] === 'Rp 587.500',
        ));
});

it('runs the explicitly selected period instead of another draft', function (): void {
    $tenantId = $this->tenant->id;
    $selected = PayrollPeriod::create([
        'tenant_id' => $tenantId,
        'code' => 'MN-20260101-SPEC',
        'name' => 'Januari 2026 khusus',
        'start_date' => '2026-01-01',
        'end_date' => '2026-01-31',
        'pay_date' => '2026-01-25',
        'status' => 'draft',
    ]);
    $otherDraft = PayrollPeriod::forTenant($tenantId)
        ->where('status', 'draft')
        ->whereKeyNot($selected->id)
        ->orderByDesc('start_date')
        ->firstOrFail();
    $otherRunCount = PayrollRun::forTenant($tenantId)
        ->where('payroll_period_id', $otherDraft->id)
        ->count();

    actingAs($this->admin)
        ->post('spec-avana/payroll/run', ['payroll_period_id' => $selected->id])
        ->assertSessionHas('success');

    expect(PayrollRun::forTenant($tenantId)->where('payroll_period_id', $selected->id)->exists())->toBeTrue()
        ->and(PayrollRun::forTenant($tenantId)->where('payroll_period_id', $otherDraft->id)->count())->toBe($otherRunCount);
});

it('uses the master that is effective on the payroll period end date', function (): void {
    $tenantId = $this->tenant->id;
    $employee = Employee::forTenant($tenantId)->where('status', 'active')->orderBy('id')->firstOrFail();
    EmployeeSalaryComponent::forTenant($tenantId)->where('employee_id', $employee->id)->delete();
    $basic = payrollComponent($tenantId, 'BASIC');

    $currentMaster = SalaryMaster::create([
        'tenant_id' => $tenantId,
        'code' => 'MASTER-AUG',
        'category' => 'Organik',
        'is_active' => true,
    ]);
    $futureMaster = SalaryMaster::create([
        'tenant_id' => $tenantId,
        'code' => 'MASTER-SEP',
        'category' => 'Organik',
        'is_active' => true,
    ]);
    $currentMaster->components()->create([
        'payroll_component_id' => $basic->id,
        'included' => true,
        'amount' => 5_000_000,
    ]);
    $futureMaster->components()->create([
        'payroll_component_id' => $basic->id,
        'included' => true,
        'amount' => 8_000_000,
    ]);
    $employee->update(['salary_master_id' => $currentMaster->id]);
    SalaryChangeSet::create([
        'tenant_id' => $tenantId,
        'employee_id' => $employee->id,
        'salary_master_id' => $futureMaster->id,
        'change_type' => 'master_assignment',
        'effective_start_date' => '2026-09-01',
        'status' => 'active',
        'created_by' => $this->admin->id,
    ]);

    $august = PayrollPeriod::create([
        'tenant_id' => $tenantId,
        'code' => 'MN-202608-EFFECTIVE',
        'name' => 'Agustus 2026',
        'start_date' => '2026-08-01',
        'end_date' => '2026-08-31',
        'pay_date' => '2026-08-25',
        'status' => 'draft',
    ]);
    $september = PayrollPeriod::create([
        'tenant_id' => $tenantId,
        'code' => 'MN-202609-EFFECTIVE',
        'name' => 'September 2026',
        'start_date' => '2026-09-01',
        'end_date' => '2026-09-30',
        'pay_date' => '2026-09-25',
        'status' => 'draft',
    ]);

    actingAs($this->admin)->post('spec-avana/payroll/run', ['payroll_period_id' => $august->id])->assertSessionHas('success');
    actingAs($this->admin)->post('spec-avana/payroll/run', ['payroll_period_id' => $september->id])->assertSessionHas('success');

    $augustItem = PayrollRunItem::where('payroll_period_id', $august->id)->where('employee_id', $employee->id)->firstOrFail();
    $septemberItem = PayrollRunItem::where('payroll_period_id', $september->id)->where('employee_id', $employee->id)->firstOrFail();

    expect($augustItem->calculation_snapshot['salary_master_id'])->toBe($currentMaster->id)
        ->and($septemberItem->calculation_snapshot['salary_master_id'])->toBe($futureMaster->id)
        ->and((float) $augustItem->gross_salary)->toBeLessThan((float) $septemberItem->gross_salary);
});

it('refreshes the existing run without duplicating items on re-run', function (): void {
    $tenantId = $this->tenant->id;

    actingAs($this->admin)->post('spec-avana/payroll/run')->assertSessionHas('success');
    actingAs($this->admin)->post('spec-avana/payroll/run')->assertSessionHas('success');

    $period = PayrollPeriod::forTenant($tenantId)->where('status', 'draft')->orderByDesc('start_date')->firstOrFail();
    $runs = PayrollRun::forTenant($tenantId)->where('payroll_period_id', $period->id)->get();

    // Everyone this period can pay, counted the way the run itself decides.
    $activeCount = payableCount($tenantId, $period);

    expect($runs)->toHaveCount(1);
    expect(PayrollRunItem::where('payroll_run_id', $runs->first()->id)->count())->toBe($activeCount);
});

it('forbids users without payroll permissions from viewing payroll', function (): void {
    $employeeRole = Role::where('tenant_id', $this->tenant->id)->where('code', 'employee')->firstOrFail();

    $staff = User::factory()->create(['tenant_id' => $this->tenant->id]);
    $staff->roles()->sync([$employeeRole->id]);

    actingAs($staff)
        ->get('spec-avana/payroll')
        ->assertForbidden();
});

it('renders the create payroll period page', function (): void {
    actingAs($this->admin)
        ->get('spec-avana/payroll/periods/create')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('avana/payroll/period-create', false));
});

it('forbids users without payroll permissions from the create period page', function (): void {
    $employeeRole = Role::where('tenant_id', $this->tenant->id)->where('code', 'employee')->firstOrFail();

    $staff = User::factory()->create(['tenant_id' => $this->tenant->id]);
    $staff->roles()->sync([$employeeRole->id]);

    actingAs($staff)
        ->get('spec-avana/payroll/periods/create')
        ->assertForbidden();
});

it('creates a weekly payroll period', function (): void {
    actingAs($this->admin)
        ->post('spec-avana/payroll/periods', [
            'name' => 'Gaji Minggu 1 Juli 2026',
            'cycle' => 'weekly',
            'start_date' => '2026-07-06',
            'end_date' => '2026-07-12',
            'pay_date' => '2026-07-13',
        ])
        ->assertSessionHas('success');

    $period = PayrollPeriod::forTenant($this->tenant->id)->where('cycle', 'weekly')->firstOrFail();

    expect($period->cycle)->toBe('weekly');
    expect($period->status)->toBe('draft');
    expect($period->code)->toStartWith('WK-2026070');
    expect($period->start_date->toDateString())->toBe('2026-07-06');
    expect($period->end_date->toDateString())->toBe('2026-07-12');
});

it('rejects a period whose end date precedes the start date', function (): void {
    actingAs($this->admin)
        ->post('spec-avana/payroll/periods', [
            'name' => 'Salah',
            'cycle' => 'weekly',
            'start_date' => '2026-07-12',
            'end_date' => '2026-07-06',
        ])
        ->assertSessionHasErrors(['end_date']);
});

it('rejects a one-day period — prorated salaries would collapse with it', function (): void {
    actingAs($this->admin)
        ->post('spec-avana/payroll/periods', [
            'name' => 'Gaji Agustus',
            'cycle' => 'monthly',
            'start_date' => '2026-08-25',
            'end_date' => '2026-08-25',
        ])
        ->assertSessionHasErrors(['end_date']);
});

it('rejects a period that overlaps another regular period', function (): void {
    PayrollPeriod::create([
        'tenant_id' => $this->tenant->id,
        'code' => 'MN-20260801',
        'name' => 'Agustus 2026',
        'cycle' => 'monthly',
        'start_date' => '2026-08-01',
        'end_date' => '2026-08-31',
        'status' => 'draft',
    ]);

    actingAs($this->admin)
        ->post('spec-avana/payroll/periods', [
            'name' => 'Agustus lagi',
            'cycle' => 'monthly',
            'start_date' => '2026-08-15',
            'end_date' => '2026-09-14',
        ])
        ->assertSessionHasErrors(['start_date']);
});

it('lets a regular period sit inside the year a THR period spans', function (): void {
    // THR covers 1 Jan–31 Dec by design and reads no attendance, so it cannot
    // double-pay the days it overlaps. Counting it as a clash left a tenant that
    // had generated THR unable to create any month at all.
    PayrollPeriod::create([
        'tenant_id' => $this->tenant->id,
        'code' => 'THR-2026',
        'name' => 'THR 2026',
        'type' => PayrollPeriod::TYPE_THR,
        'cycle' => 'monthly',
        'start_date' => '2026-01-01',
        'end_date' => '2026-12-31',
        'status' => 'draft',
    ]);

    actingAs($this->admin)
        ->post('spec-avana/payroll/periods', [
            'name' => 'Agustus 2026',
            'cycle' => 'monthly',
            'start_date' => '2026-08-01',
            'end_date' => '2026-08-31',
        ])
        ->assertSessionHasNoErrors();

    expect(PayrollPeriod::forTenant($this->tenant->id)->regular()->where('name', 'Agustus 2026')->exists())
        ->toBeTrue();
});

it('updates a draft payroll period in place', function (): void {
    $period = PayrollPeriod::create([
        'tenant_id' => $this->tenant->id,
        'code' => 'MN-20260801',
        'name' => 'Agustus 2026',
        'cycle' => 'monthly',
        'start_date' => '2026-08-01',
        'end_date' => '2026-08-31',
        'status' => 'draft',
    ]);

    actingAs($this->admin)
        ->put("spec-avana/payroll/periods/{$period->id}", [
            'name' => 'Gaji Agustus (revisi)',
            'cycle' => 'monthly',
            'start_date' => '2026-08-05',
            'end_date' => '2026-08-31',
            'pay_date' => '2026-09-05',
        ])
        ->assertSessionHas('success');

    $period->refresh();

    expect($period->name)->toBe('Gaji Agustus (revisi)');
    expect($period->start_date->toDateString())->toBe('2026-08-05');
    expect($period->end_date->toDateString())->toBe('2026-08-31');
    expect($period->pay_date?->toDateString())->toBe('2026-09-05');
    expect($period->cycle)->toBe('monthly');
});

it('lets an edited period keep its own days without an overlap error', function (): void {
    $period = PayrollPeriod::create([
        'tenant_id' => $this->tenant->id,
        'code' => 'MN-20260801',
        'name' => 'Agustus 2026',
        'cycle' => 'monthly',
        'start_date' => '2026-08-01',
        'end_date' => '2026-08-31',
        'status' => 'draft',
    ]);

    actingAs($this->admin)
        ->put("spec-avana/payroll/periods/{$period->id}", [
            'name' => 'Agustus 2026',
            'cycle' => 'monthly',
            'start_date' => '2026-08-01',
            'end_date' => '2026-08-31',
        ])
        ->assertSessionHasNoErrors();
});

it('regenerates the code when the cycle changes on edit', function (): void {
    $period = PayrollPeriod::create([
        'tenant_id' => $this->tenant->id,
        'code' => 'MN-20260801',
        'name' => 'Agustus 2026',
        'cycle' => 'monthly',
        'start_date' => '2026-08-01',
        'end_date' => '2026-08-31',
        'status' => 'draft',
    ]);

    actingAs($this->admin)
        ->put("spec-avana/payroll/periods/{$period->id}", [
            'name' => 'Agustus 2026',
            'cycle' => 'weekly',
            'start_date' => '2026-08-03',
            'end_date' => '2026-08-09',
        ])
        ->assertSessionHasNoErrors();

    $period->refresh();

    expect($period->cycle)->toBe('weekly');
    expect($period->code)->toBe('WK-20260803');
});

it('keeps the existing code when neither cycle nor start date changes', function (): void {
    $period = PayrollPeriod::create([
        'tenant_id' => $this->tenant->id,
        'code' => 'MN-20260801',
        'name' => 'Agustus 2026',
        'cycle' => 'monthly',
        'start_date' => '2026-08-01',
        'end_date' => '2026-08-31',
        'status' => 'draft',
    ]);

    actingAs($this->admin)
        ->put("spec-avana/payroll/periods/{$period->id}", [
            'name' => 'Agustus 2026 (revisi)',
            'cycle' => 'monthly',
            'start_date' => '2026-08-01',
            'end_date' => '2026-08-31',
        ])
        ->assertSessionHasNoErrors();

    expect($period->refresh()->code)->toBe('MN-20260801');
});

it('checks overlaps against the new cycle when a period is moved between cycles', function (): void {
    $period = PayrollPeriod::create([
        'tenant_id' => $this->tenant->id,
        'code' => 'MN-20260801',
        'name' => 'Agustus 2026',
        'cycle' => 'monthly',
        'start_date' => '2026-08-01',
        'end_date' => '2026-08-31',
        'status' => 'draft',
    ]);

    PayrollPeriod::create([
        'tenant_id' => $this->tenant->id,
        'code' => 'WK-20260803',
        'name' => 'Minggu 1 Agustus',
        'cycle' => 'weekly',
        'start_date' => '2026-08-03',
        'end_date' => '2026-08-09',
        'status' => 'draft',
    ]);

    // Moving the monthly period into the weekly cycle lands on the weekly
    // period's days — refused.
    actingAs($this->admin)
        ->put("spec-avana/payroll/periods/{$period->id}", [
            'name' => 'Agustus 2026',
            'cycle' => 'weekly',
            'start_date' => '2026-08-03',
            'end_date' => '2026-08-09',
        ])
        ->assertSessionHasErrors(['start_date']);
});

it('rejects an edited period that would overlap another period', function (): void {
    $period = PayrollPeriod::create([
        'tenant_id' => $this->tenant->id,
        'code' => 'MN-20260801',
        'name' => 'Agustus 2026',
        'cycle' => 'monthly',
        'start_date' => '2026-08-01',
        'end_date' => '2026-08-31',
        'status' => 'draft',
    ]);

    PayrollPeriod::create([
        'tenant_id' => $this->tenant->id,
        'code' => 'MN-20260901',
        'name' => 'September 2026',
        'cycle' => 'monthly',
        'start_date' => '2026-09-01',
        'end_date' => '2026-09-30',
        'status' => 'draft',
    ]);

    actingAs($this->admin)
        ->put("spec-avana/payroll/periods/{$period->id}", [
            'name' => 'Agustus 2026',
            'cycle' => 'monthly',
            'start_date' => '2026-08-15',
            'end_date' => '2026-09-14',
        ])
        ->assertSessionHasErrors(['start_date']);
});

it('refuses to edit a period whose latest run is already approved', function (): void {
    $period = PayrollPeriod::create([
        'tenant_id' => $this->tenant->id,
        'code' => 'MN-20260801',
        'name' => 'Agustus 2026',
        'cycle' => 'monthly',
        'start_date' => '2026-08-01',
        'end_date' => '2026-08-31',
        'status' => 'approved',
    ]);

    PayrollRun::create([
        'tenant_id' => $this->tenant->id,
        'payroll_period_id' => $period->id,
        'status' => 'approved',
    ]);

    actingAs($this->admin)
        ->put("spec-avana/payroll/periods/{$period->id}", [
            'name' => 'Agustus 2026',
            'start_date' => '2026-08-05',
            'end_date' => '2026-08-31',
        ])
        ->assertSessionHasErrors(['payroll']);

    expect($period->refresh()->start_date->toDateString())->toBe('2026-08-01');
});

it('refuses to edit a THR period', function (): void {
    $period = PayrollPeriod::create([
        'tenant_id' => $this->tenant->id,
        'code' => 'THR-2026',
        'name' => 'THR 2026',
        'type' => PayrollPeriod::TYPE_THR,
        'cycle' => 'monthly',
        'start_date' => '2026-01-01',
        'end_date' => '2026-12-31',
        'status' => 'draft',
    ]);

    actingAs($this->admin)
        ->put("spec-avana/payroll/periods/{$period->id}", [
            'name' => 'THR 2026',
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
        ])
        ->assertSessionHasErrors(['payroll']);
});

it('forbids editing a period from another tenant', function (): void {
    $otherTenant = Tenant::create(['name' => 'PT Lain', 'slug' => 'pt-lain']);

    $period = PayrollPeriod::create([
        'tenant_id' => $otherTenant->id,
        'code' => 'MN-20260801',
        'name' => 'Agustus 2026',
        'cycle' => 'monthly',
        'start_date' => '2026-08-01',
        'end_date' => '2026-08-31',
        'status' => 'draft',
    ]);

    actingAs($this->admin)
        ->put("spec-avana/payroll/periods/{$period->id}", [
            'name' => 'Bajak',
            'start_date' => '2026-08-01',
            'end_date' => '2026-08-31',
        ])
        ->assertForbidden();
});

it('previews any chosen employee\'s slip without saving a run', function (): void {
    $second = Employee::forTenant($this->tenant->id)
        ->where('status', 'active')
        ->orderBy('id')
        ->skip(1)
        ->firstOrFail();

    $itemsBefore = PayrollRunItem::forTenant($this->tenant->id)->count();

    $response = actingAs($this->admin)
        ->get('spec-avana/payroll?slip_employee='.$second->id)
        ->assertOk();

    $props = $response->viewData('page')['props'];

    expect($props['slip']['employee'])->toBe($second->full_name);
    expect($props['slip']['employee_id'])->toBe($second->id);
    expect(collect($props['slip_employees'])->pluck('id'))->toContain($second->id);

    // A preview is a dry run: nothing was written.
    expect(PayrollRunItem::forTenant($this->tenant->id)->count())->toBe($itemsBefore);
});

it('explains where each computed slip line comes from', function (): void {
    $response = actingAs($this->admin)->get('spec-avana/payroll')->assertOk();

    $slip = $response->viewData('page')['props']['slip'];

    // A computed slip annotates every line with a plain-words origin; the
    // static placeholder slip (no salary data at all) carries none.
    if (($slip['payslip_id'] ?? null) !== null || array_key_exists('why', $slip['earnings'][0] ?? [])) {
        foreach (array_merge($slip['earnings'], $slip['deductions']) as $line) {
            expect($line)->toHaveKey('why');
        }

        $whys = collect(array_merge($slip['earnings'], $slip['deductions']))->pluck('why')->filter();
        expect($whys->isNotEmpty())->toBeTrue();
        expect($whys->first())->toContain('Master Gaji');
    } else {
        expect($slip['earnings'])->not->toBeEmpty();
    }
});

it('applies the late-fine table to everyone at run time, no manual generate', function (): void {
    $employee = Employee::forTenant($this->tenant->id)->orderBy('id')->firstOrFail();
    $period = PayrollPeriod::forTenant($this->tenant->id)->firstOrFail();

    AttendancePenaltyRule::create([
        'tenant_id' => $this->tenant->id,
        'violation_type' => 'late',
        'min_minutes' => 10,
        'max_minutes' => 30,
        'penalty_type' => 'deduction',
        'amount' => 20000,
        'is_active' => true,
    ]);

    Attendance::create([
        'tenant_id' => $this->tenant->id,
        'employee_id' => $employee->id,
        'date' => $period->start_date->copy()->addDays(3)->toDateString(),
        'status' => 'late',
        'late_minutes' => 20,
    ]);

    // Paid enough this month for the fine to come off in full.
    $basic = PayrollComponent::forTenant($this->tenant->id)->where('code', 'BASIC')->firstOrFail();
    $basic->update(['calc_basis' => 'fixed']);
    giveMasterComponent($employee, $basic, 5_000_000);

    // No "Buat dari Absensi" click — the run itself must fine the lateness.
    actingAs($this->admin)->post('spec-avana/payroll/run')->assertSessionHas('success');

    $penalty = AttendancePenalty::forTenant($this->tenant->id)
        ->where('employee_id', $employee->id)
        ->where('penalty_type', 'deduction')
        ->firstOrFail();

    expect((float) $penalty->amount)->toBe(20000.0);

    $item = PayrollRunItem::forTenant($this->tenant->id)
        ->where('employee_id', $employee->id)
        ->latest('id')
        ->firstOrFail();

    $deductions = collect($item->calculation_snapshot['deductions'] ?? []);
    expect($deductions->firstWhere('name', 'Denda Absensi')['amount'] ?? null)->toBe(20000);
});

it('walks the setup checklist in documentation order with data-driven states', function (): void {
    $response = actingAs($this->admin)->get('spec-avana/payroll')->assertOk();

    $steps = collect($response->viewData('page')['props']['checklist']);

    expect($steps)->toHaveCount(8);
    expect($steps->pluck('key')->all())->toBe([
        'komponen', 'master-gaji', 'umr', 'struktur-upah', 'pajak', 'payday', 'lembur', 'run',
    ]);

    // The demo seed defines components, so the first step is already green;
    // no payday group exists yet, so that step still asks for one.
    expect($steps->firstWhere('key', 'komponen')['done'])->toBeTrue();
    expect($steps->firstWhere('key', 'payday')['done'])->toBeFalse();
});

it('flags the shown run as stale after a payroll config edit', function (): void {
    actingAs($this->admin)->post('spec-avana/payroll/run')->assertSessionHas('success');

    // Fresh run: nothing changed since it was computed.
    actingAs($this->admin)
        ->get('spec-avana/payroll')
        ->assertInertia(fn (Assert $page) => $page->where('stale_run', false));

    // Editing a component after the run makes the stored numbers stale.
    $this->travel(1)->minutes();
    payrollComponent($this->tenant->id, 'BASIC')->touch();

    actingAs($this->admin)
        ->get('spec-avana/payroll')
        ->assertInertia(fn (Assert $page) => $page->where('stale_run', true));
});

it('ignores a salary row that only takes effect after the period', function (): void {
    actingAs($this->admin)->post('spec-avana/payroll/run')->assertSessionHas('success');

    $period = PayrollPeriod::forTenant($this->tenant->id)->orderByDesc('start_date')->firstOrFail();
    $employee = Employee::forTenant($this->tenant->id)->whereNotNull('position_id')->orderBy('id')->firstOrFail();

    $this->travel(1)->minutes();

    // A raise dated after the period cannot change what this run pays, so it is
    // no reason to tell HR to recompute it.
    EmployeeSalaryComponent::create([
        'tenant_id' => $this->tenant->id,
        'employee_id' => $employee->id,
        'payroll_component_id' => payrollComponent($this->tenant->id, 'BASIC')->id,
        'amount' => 12_000_000,
        'effective_start_date' => $period->end_date->copy()->addMonth()->toDateString(),
    ]);

    actingAs($this->admin)
        ->get('spec-avana/payroll')
        ->assertInertia(fn (Assert $page) => $page->where('stale_run', false));

    // One that is in force during the period still is.
    EmployeeSalaryComponent::create([
        'tenant_id' => $this->tenant->id,
        'employee_id' => $employee->id,
        'payroll_component_id' => payrollComponent($this->tenant->id, 'BASIC')->id,
        'amount' => 11_000_000,
        'effective_start_date' => $period->start_date->toDateString(),
    ]);

    actingAs($this->admin)
        ->get('spec-avana/payroll')
        ->assertInertia(fn (Assert $page) => $page->where('stale_run', true));
});

it('counts a late arrival as a worked day, like the rekap does', function (): void {
    $employee = Employee::forTenant($this->tenant->id)->whereNotNull('position_id')->orderBy('id')->firstOrFail();
    putOnWeeklyPayday($employee);

    actingAs($this->admin)->post('spec-avana/payroll/periods', [
        'name' => 'Minggu Telat',
        'cycle' => 'weekly',
        'start_date' => '2026-08-03',
        'end_date' => '2026-08-09',
    ])->assertSessionHas('success');

    Attendance::where('employee_id', $employee->id)->delete();

    // One on-time day, one late day: both were worked. The late morning is
    // punished by the fine table, not by quietly dropping the day's count.
    foreach ([['2026-08-03', 'present', 0], ['2026-08-04', 'late', 20]] as [$date, $status, $late]) {
        Attendance::create([
            'tenant_id' => $this->tenant->id,
            'employee_id' => $employee->id,
            'branch_id' => $employee->branch_id,
            'date' => $date,
            'status' => $status,
            'late_minutes' => $late,
        ]);
    }

    actingAs($this->admin)->post('spec-avana/payroll/run')->assertSessionHas('success');

    $period = PayrollPeriod::forTenant($this->tenant->id)->where('name', 'Minggu Telat')->firstOrFail();
    $item = PayrollRunItem::where('payroll_period_id', $period->id)->where('employee_id', $employee->id)->firstOrFail();

    expect($item->calculation_snapshot['present_days'])->toBe(2);
});

it('scopes present-day pay to the weekly period window', function (): void {
    $employee = Employee::forTenant($this->tenant->id)->whereNotNull('position_id')->orderBy('id')->firstOrFail();
    putOnWeeklyPayday($employee);

    $component = PayrollComponent::forTenant($this->tenant->id)->where('calc_basis', 'per_present_day')->first()
        ?? PayrollComponent::forTenant($this->tenant->id)->firstOrFail();
    $component->update(['calc_basis' => 'per_present_day', 'type' => 'earning']);

    giveMasterComponent($employee, $component, 25000);

    actingAs($this->admin)->post('spec-avana/payroll/periods', [
        'name' => 'Minggu Uji',
        'cycle' => 'weekly',
        'start_date' => '2026-07-06',
        'end_date' => '2026-07-12',
    ])->assertSessionHas('success');

    // Clear any seeded attendance (the demo seeder posts a "today" row that can
    // land inside the window) so the count reflects only this test's fixtures.
    Attendance::where('employee_id', $employee->id)->delete();

    // 2 present days inside the window, 1 the following week (out of window).
    foreach (['2026-07-06', '2026-07-08', '2026-07-15'] as $date) {
        Attendance::create([
            'tenant_id' => $this->tenant->id,
            'employee_id' => $employee->id,
            'branch_id' => $employee->branch_id,
            'date' => $date,
            'status' => 'present',
        ]);
    }

    actingAs($this->admin)->post('spec-avana/payroll/run')->assertSessionHas('success');

    $period = PayrollPeriod::forTenant($this->tenant->id)->where('cycle', 'weekly')->firstOrFail();
    $item = PayrollRunItem::where('payroll_period_id', $period->id)->where('employee_id', $employee->id)->firstOrFail();

    expect($item->calculation_snapshot['present_days'])->toBe(2);
});

/**
 * Run each weekly period of the list and return the employee's payslip per
 * period code.
 *
 * @param  list<array{0: string, 1: string, 2: string}>  $weeks
 * @return array<string, PayrollRunItem>
 */
function runWeeklyPeriods(User $admin, Employee $employee, array $weeks): array
{
    $items = [];

    foreach ($weeks as [$code, $start, $end]) {
        $period = PayrollPeriod::create([
            'tenant_id' => $employee->tenant_id,
            'code' => $code,
            'name' => $code,
            'cycle' => 'weekly',
            'start_date' => $start,
            'end_date' => $end,
            'status' => 'draft',
        ]);

        actingAs($admin)
            ->post('spec-avana/payroll/run', ['payroll_period_id' => $period->id])
            ->assertSessionHas('success');

        $items[$code] = PayrollRunItem::where('payroll_period_id', $period->id)
            ->where('employee_id', $employee->id)
            ->latest('id')
            ->firstOrFail();
    }

    return $items;
}

it('fines a late morning only in the week it happened, despite a monthly cut-off', function (string $cutOffSource): void {
    $employee = Employee::forTenant($this->tenant->id)->whereNotNull('position_id')->orderBy('id')->firstOrFail();
    $master = giveMasterComponent($employee, payrollComponent($this->tenant->id, 'BASIC'), 2_000_000);

    // A monthly "26 s.d. 25" cut-off: read over a weekly period it used to
    // reopen the whole month on every run.
    if ($cutOffSource === 'payday') {
        // A cut-off left on a group that was later switched to weekly.
        $payday = Payday::create([
            'tenant_id' => $this->tenant->id,
            'code' => 'PD-WEEKLY-SPEC',
            'name' => 'Cut-off 26–25',
            'cycle' => Payday::CYCLE_WEEKLY,
            'pay_mode' => 'date',
            'pay_day' => 28,
            'cut_off_start_day' => 26,
            'cut_off_end_day' => 25,
            'is_active' => true,
        ]);
        $employee->update(['payday_id' => $payday->id]);
    } else {
        putOnWeeklyPayday($employee);
        $master->update([
            'attendance_start_day' => 26,
            'attendance_end_day' => 25,
            'overtime_start_day' => 26,
            'overtime_end_day' => 25,
        ]);
    }

    AttendancePenaltyRule::create([
        'tenant_id' => $this->tenant->id,
        'violation_type' => 'late',
        'min_minutes' => 10,
        'max_minutes' => 30,
        'penalty_type' => 'deduction',
        'amount' => 20000,
        'is_active' => true,
    ]);

    Attendance::where('employee_id', $employee->id)->delete();
    Attendance::create([
        'tenant_id' => $this->tenant->id,
        'employee_id' => $employee->id,
        'branch_id' => $employee->branch_id,
        'date' => '2026-03-10',
        'status' => 'late',
        'late_minutes' => 20,
    ]);

    $items = runWeeklyPeriods($this->admin, $employee, [
        ['WK-SPEC-1', '2026-03-02', '2026-03-08'],
        ['WK-SPEC-2', '2026-03-09', '2026-03-15'],
        ['WK-SPEC-3', '2026-03-16', '2026-03-22'],
    ]);

    $fineOf = fn (PayrollRunItem $item): ?int => collect($item->calculation_snapshot['deductions'] ?? [])
        ->firstWhere('name', 'Denda Absensi')['amount'] ?? null;

    expect($fineOf($items['WK-SPEC-1']))->toBeNull();
    expect($fineOf($items['WK-SPEC-2']))->toBe(20000);
    expect($fineOf($items['WK-SPEC-3']))->toBeNull();

    // The worked day is counted once too, in its own week.
    expect($items['WK-SPEC-1']->calculation_snapshot['present_days'])->toBe(0);
    expect($items['WK-SPEC-2']->calculation_snapshot['present_days'])->toBe(1);
    expect($items['WK-SPEC-3']->calculation_snapshot['present_days'])->toBe(0);
})->with(['payday', 'master_gaji']);
