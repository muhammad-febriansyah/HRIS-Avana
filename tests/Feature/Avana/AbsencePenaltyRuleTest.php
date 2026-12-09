<?php

use App\Http\Controllers\Avana\PayrollController;
use App\Models\AbsencePenaltyRule;
use App\Models\Attendance;
use App\Models\Employee;
use App\Models\PayrollComponent;
use App\Models\PayrollPeriod;
use App\Models\PayrollRun;
use App\Models\PayrollRunItem;
use App\Models\SalaryMaster;
use App\Models\Tenant;
use App\Models\User;
use Database\Seeders\AvanaDemoSeeder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;

use function Pest\Laravel\actingAs;

beforeEach(function (): void {
    $this->withoutVite();
    $this->seed(AvanaDemoSeeder::class);

    $this->admin = User::where('email', 'rina.a@nusantara.co.id')->firstOrFail();
    $this->tenant = Tenant::findOrFail($this->admin->tenant_id);
});

/** A Denda Alpa band for the seeded tenant, optionally narrowed to employees. */
function alpaBand(object $ctx, array $attributes = [], array $employeeIds = []): AbsencePenaltyRule
{
    $rule = AbsencePenaltyRule::factory()->create(['tenant_id' => $ctx->tenant->id] + $attributes);
    $rule->employees()->sync($employeeIds);

    return $rule;
}

describe('band matching', function (): void {
    it('picks the narrowest band covering the Alpa days', function (): void {
        $wide = alpaBand($this, ['min_days' => 1, 'max_days' => null]);
        $narrow = alpaBand($this, ['min_days' => 2, 'max_days' => 3]);
        $bands = AbsencePenaltyRule::bandsFor($this->tenant->id, 999_999);

        expect(AbsencePenaltyRule::match($bands, 0))->toBeNull()
            ->and(AbsencePenaltyRule::match($bands, 1)?->id)->toBe($wide->id)
            ->and(AbsencePenaltyRule::match($bands, 3)?->id)->toBe($narrow->id)
            ->and(AbsencePenaltyRule::match($bands, 9)?->id)->toBe($wide->id);
    });

    it('charges per Alpa day or once for the period', function (): void {
        $perDay = alpaBand($this, ['amount' => 50_000]);
        $perPeriod = alpaBand($this, ['amount' => 300_000, 'mode' => AbsencePenaltyRule::MODE_PER_PERIOD]);

        expect($perDay->fineFor(3))->toBe(150_000.0)
            ->and($perPeriod->fineFor(3))->toBe(300_000.0);
    });

    it('judges an employee by their own bands, everyone else by the general ones', function (): void {
        $employees = Employee::forTenant($this->tenant->id)->orderBy('id')->limit(2)->get();
        $general = alpaBand($this);
        $own = alpaBand($this, ['amount' => 100_000], [$employees[0]->id]);

        expect(AbsencePenaltyRule::bandsFor($this->tenant->id, $employees[0]->id)->pluck('id')->all())->toBe([$own->id])
            ->and(AbsencePenaltyRule::bandsFor($this->tenant->id, $employees[1]->id)->pluck('id')->all())->toBe([$general->id]);
    });

    it('ignores inactive bands', function (): void {
        alpaBand($this, ['is_active' => false]);

        expect(AbsencePenaltyRule::bandsFor($this->tenant->id, 1))->toBeEmpty();
    });

    it('reports Alpa counts no band covers', function (): void {
        alpaBand($this, ['min_days' => 1, 'max_days' => 1]);
        alpaBand($this, ['min_days' => 4, 'max_days' => null]);

        expect(AbsencePenaltyRule::gaps(AbsencePenaltyRule::bandsFor($this->tenant->id, 1)))
            ->toBe([['from' => 2, 'to' => 3]]);
    });
});

describe('Sanksi Absensi screen', function (): void {
    it('lists the Alpa bands with their employees', function (): void {
        $employee = Employee::forTenant($this->tenant->id)->orderBy('id')->firstOrFail();
        alpaBand($this, ['min_days' => 2, 'max_days' => 3], [$employee->id]);

        actingAs($this->admin)->get(route('avana.sanksi'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('avana/sanksi/index')
                ->has('absence_rules', 1)
                ->where('absence_rules.0.min_days', 2)
                ->where('absence_rules.0.max_days', 3)
                ->where('absence_rules.0.employees.0.id', $employee->id)
                ->has('absence_rule_gaps')
                ->has('auto_alpa_enabled'));
    });

    it('stores a proportional band without requiring a nominal amount', function (): void {
        actingAs($this->admin)->post(route('avana.sanksi.aturan-alpa.store'), [
            'min_days' => 1,
            'max_days' => null,
            'mode' => AbsencePenaltyRule::MODE_PROPORTIONAL,
            'amount' => 0,
            'replaces_proration' => false,
            'is_active' => true,
            'employee_ids' => [],
        ])->assertSessionHas('success');

        $rule = AbsencePenaltyRule::forTenant($this->tenant->id)->sole();

        expect($rule->mode)->toBe(AbsencePenaltyRule::MODE_PROPORTIONAL)
            ->and((float) $rule->amount)->toBe(0.0)
            ->and($rule->replaces_proration)->toBeFalse()
            ->and($rule->fineFor(3))->toBe(0.0);
    });

    it('stores a band narrowed to chosen employees', function (): void {
        $employees = Employee::forTenant($this->tenant->id)->orderBy('id')->limit(2)->pluck('id')->all();

        actingAs($this->admin)->post(route('avana.sanksi.aturan-alpa.store'), [
            'min_days' => 1,
            'max_days' => 2,
            'mode' => AbsencePenaltyRule::MODE_PER_DAY,
            'amount' => 75_000,
            'replaces_proration' => true,
            'employee_ids' => $employees,
        ])->assertSessionHas('success');

        $rule = AbsencePenaltyRule::forTenant($this->tenant->id)->sole();

        expect($rule->employees->pluck('id')->sort()->values()->all())->toBe($employees)
            ->and((float) $rule->amount)->toBe(75_000.0);
    });

    it('updates a band and clears its employees back to everyone', function (): void {
        $employee = Employee::forTenant($this->tenant->id)->orderBy('id')->firstOrFail();
        $rule = alpaBand($this, [], [$employee->id]);

        actingAs($this->admin)->post(route('avana.sanksi.aturan-alpa.store'), [
            'id' => $rule->id,
            'min_days' => 3,
            'max_days' => null,
            'mode' => AbsencePenaltyRule::MODE_PER_PERIOD,
            'amount' => 300_000,
            'replaces_proration' => false,
            'employee_ids' => [],
        ])->assertSessionHas('success');

        $rule->refresh();

        expect($rule->min_days)->toBe(3)
            ->and($rule->mode)->toBe(AbsencePenaltyRule::MODE_PER_PERIOD)
            ->and($rule->replaces_proration)->toBeFalse()
            ->and($rule->employees)->toBeEmpty();
    });

    it('rejects a band whose end is before its start, or without an amount', function (): void {
        actingAs($this->admin)->post(route('avana.sanksi.aturan-alpa.store'), [
            'min_days' => 3,
            'max_days' => 2,
            'mode' => AbsencePenaltyRule::MODE_PER_DAY,
            'amount' => 0,
            'replaces_proration' => true,
        ])->assertSessionHasErrors(['max_days', 'amount']);

        expect(AbsencePenaltyRule::forTenant($this->tenant->id)->count())->toBe(0);
    });

    it("refuses another tenant's employees", function (): void {
        $otherTenant = Tenant::create([
            'name' => 'PT Lain', 'company_name' => 'PT Lain', 'slug' => 'lain-alpa', 'status' => 'active',
        ]);
        $source = Employee::forTenant($this->tenant->id)->orderBy('id')->firstOrFail();
        $foreign = $source->replicate()->fill([
            'tenant_id' => $otherTenant->id,
            'user_id' => null,
            'employee_number' => 'LAIN-001',
            'email' => 'lain-alpa@example.test',
            'public_id' => null,
            'nik_hash' => null,
        ]);
        $foreign->save();
        $foreign = $foreign->id;

        actingAs($this->admin)->post(route('avana.sanksi.aturan-alpa.store'), [
            'min_days' => 1,
            'mode' => AbsencePenaltyRule::MODE_PER_DAY,
            'amount' => 50_000,
            'replaces_proration' => true,
            'employee_ids' => [$foreign],
        ])->assertSessionHasErrors('employee_ids.0');
    });

    it('deletes a band', function (): void {
        $rule = alpaBand($this);

        actingAs($this->admin)->delete(route('avana.sanksi.aturan-alpa.destroy', $rule))
            ->assertSessionHas('success');

        expect(AbsencePenaltyRule::find($rule->id))->toBeNull();
    });
});

describe('payroll', function (): void {
    beforeEach(function (): void {
        Route::middleware('web')->prefix('spec-absence-fine')->group(function (): void {
            Route::post('payroll/run', [PayrollController::class, 'run']);
        });

        $this->period = PayrollPeriod::forTenant($this->tenant->id)->orderByDesc('start_date')->firstOrFail();
        $this->employee = Employee::forTenant($this->tenant->id)->whereNotNull('position_id')->orderBy('id')->firstOrFail();
        $this->employee->update(['payday_id' => null]);

        $basic = PayrollComponent::forTenant($this->tenant->id)->where('code', 'BASIC')->firstOrFail();
        giveMasterComponent($this->employee, $basic, 6_000_000);
        SalaryMaster::whereKey($this->employee->fresh()->salary_master_id)->update([
            'day_divisor' => 20,
            'day_calc_method_id' => null,
            'attendance_start_day' => null,
            'attendance_end_day' => null,
        ]);

        Attendance::where('employee_id', $this->employee->id)
            ->whereBetween('date', [$this->period->start_date->toDateString(), $this->period->end_date->toDateString()])
            ->delete();
    });

    function writeAlpaDays(object $ctx, int $days): void
    {
        $date = $ctx->period->start_date->copy();

        for ($i = 0; $i < $days; $i++) {
            Attendance::create([
                'tenant_id' => $ctx->tenant->id,
                'employee_id' => $ctx->employee->id,
                'branch_id' => $ctx->employee->branch_id,
                'date' => $date->toDateString(),
                'status' => 'absent',
            ]);
            $date = $date->addDay();
        }
    }

    function runAlpaFinePayroll(object $ctx): PayrollRunItem
    {
        actingAs($ctx->admin)->post('spec-absence-fine/payroll/run')->assertSessionHas('success');

        $run = PayrollRun::forTenant($ctx->tenant->id)->where('payroll_period_id', $ctx->period->id)->latest('id')->firstOrFail();

        return PayrollRunItem::where('payroll_run_id', $run->id)->where('employee_id', $ctx->employee->id)->firstOrFail();
    }

    /** @return Collection<int, string> */
    function deductionNames(PayrollRunItem $item): Collection
    {
        return collect($item->calculation_snapshot['deductions'])->pluck('name');
    }

    it('charges Denda Alpa per day in place of the proportional cut', function (): void {
        alpaBand($this, ['amount' => 50_000]);
        $before = runAlpaFinePayroll($this);
        writeAlpaDays($this, 3);

        $item = runAlpaFinePayroll($this);
        $snapshot = $item->calculation_snapshot;

        expect((float) collect($snapshot['deductions'])->firstWhere('name', 'Denda Alpa (3 hari)')['amount'])->toBe(150_000.0)
            ->and(deductionNames($item)->filter(fn (string $name): bool => str_starts_with($name, 'Potongan Alpa')))->toBeEmpty()
            ->and($snapshot['absence']['skipped'])->toBe('denda_alpa')
            ->and($snapshot['absence_fine'])->toMatchArray(['days' => 3, 'mode' => 'per_day', 'amount' => 150_000.0])
            // A fine is charged on pay earned: the PPh 21 base does not move.
            ->and((float) $item->taxable_gross)->toBe((float) $before->taxable_gross);
    });

    it('charges a per-period band once', function (): void {
        alpaBand($this, ['min_days' => 1, 'max_days' => 2, 'amount' => 100_000, 'mode' => AbsencePenaltyRule::MODE_PER_PERIOD]);
        alpaBand($this, ['min_days' => 3, 'max_days' => null, 'amount' => 300_000, 'mode' => AbsencePenaltyRule::MODE_PER_PERIOD]);
        writeAlpaDays($this, 4);

        $item = runAlpaFinePayroll($this);

        expect((float) collect($item->calculation_snapshot['deductions'])->firstWhere('name', 'Denda Alpa (4 hari)')['amount'])->toBe(300_000.0);
    });

    it('keeps the proportional cut as well when the band says so', function (): void {
        alpaBand($this, ['amount' => 50_000, 'replaces_proration' => false]);
        writeAlpaDays($this, 2);

        $names = deductionNames(runAlpaFinePayroll($this));

        expect($names)->toContain('Denda Alpa (2 hari)')
            ->and($names)->toContain('Potongan Alpa (2 hari)');
    });

    it('deducts nothing when no Denda Alpa rule is configured', function (): void {
        writeAlpaDays($this, 2);

        $item = runAlpaFinePayroll($this);
        $names = deductionNames($item);

        expect($item->calculation_snapshot['absence_fine'])->toBeNull()
            ->and($item->calculation_snapshot['absence']['skipped'])->toBe('aturan_denda_alpa_belum_diatur')
            ->and((float) $item->calculation_snapshot['absence']['amount'])->toBe(0.0)
            ->and($names->filter(fn (string $name): bool => str_starts_with($name, 'Potongan Alpa') || str_starts_with($name, 'Denda Alpa')))->toBeEmpty();
    });

    it('charges proportional Potongan Alpa when a proportional band is configured', function (): void {
        alpaBand($this, [
            'min_days' => 1,
            'max_days' => null,
            'mode' => AbsencePenaltyRule::MODE_PROPORTIONAL,
            'amount' => 0,
            'replaces_proration' => false,
        ]);
        $before = runAlpaFinePayroll($this);
        writeAlpaDays($this, 2);

        $item = runAlpaFinePayroll($this);
        $snapshot = $item->calculation_snapshot;
        $line = collect($snapshot['deductions'])->firstWhere('name', 'Potongan Alpa (2 hari)');

        expect($line)->not->toBeNull()
            ->and((float) $line['amount'])->toBe(600_000.0)
            ->and($snapshot['absence']['skipped'])->toBeNull()
            ->and(deductionNames($item)->filter(fn (string $name): bool => str_starts_with($name, 'Denda Alpa')))->toBeEmpty()
            ->and((float) $item->taxable_gross)->toBe((float) $before->taxable_gross - 600_000.0);
    });

    it('deducts nothing for an employee outside a narrowed band', function (): void {
        $other = Employee::forTenant($this->tenant->id)->whereKeyNot($this->employee->id)->firstOrFail();
        alpaBand($this, ['amount' => 50_000], [$other->id]);
        writeAlpaDays($this, 2);

        $item = runAlpaFinePayroll($this);

        expect($item->calculation_snapshot['absence_fine'])->toBeNull()
            ->and($item->calculation_snapshot['absence']['skipped'])->toBe('aturan_denda_alpa_belum_diatur')
            ->and(deductionNames($item)->filter(fn (string $name): bool => str_starts_with($name, 'Potongan Alpa')))->toBeEmpty();
    });

    it('deducts nothing when no band covers the Alpa count', function (): void {
        alpaBand($this, ['min_days' => 3, 'max_days' => null, 'amount' => 50_000]);
        writeAlpaDays($this, 2);

        $item = runAlpaFinePayroll($this);

        expect($item->calculation_snapshot['absence_fine'])->toBeNull()
            ->and($item->calculation_snapshot['absence']['skipped'])->toBe('aturan_denda_alpa_belum_diatur')
            ->and(deductionNames($item)->filter(fn (string $name): bool => str_starts_with($name, 'Potongan Alpa')))->toBeEmpty();
    });

    it('flags missing_absence_penalty_rule on payroll index until an active rule exists', function (): void {
        actingAs($this->admin)
            ->get('/avana/payroll')
            ->assertInertia(fn (Assert $page) => $page
                ->where('missing_absence_penalty_rule', true),
            );

        alpaBand($this, [
            'mode' => AbsencePenaltyRule::MODE_PROPORTIONAL,
            'amount' => 0,
            'replaces_proration' => false,
        ]);

        actingAs($this->admin)
            ->get('/avana/payroll')
            ->assertInertia(fn (Assert $page) => $page
                ->where('missing_absence_penalty_rule', false),
            );
    });

    it('fines nothing without Alpa days', function (): void {
        alpaBand($this, ['amount' => 50_000]);

        $item = runAlpaFinePayroll($this);

        expect($item->calculation_snapshot['absence_fine'])->toBeNull()
            ->and(deductionNames($item)->filter(fn (string $name): bool => str_starts_with($name, 'Denda Alpa')))->toBeEmpty();
    });
});
