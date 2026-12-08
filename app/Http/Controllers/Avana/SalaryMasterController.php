<?php

namespace App\Http\Controllers\Avana;

use App\Http\Controllers\Controller;
use App\Models\BpjsProgram;
use App\Models\DayCalcMethod;
use App\Models\Employee;
use App\Models\PayrollComponent;
use App\Models\SalaryChangeSet;
use App\Models\SalaryGrade;
use App\Models\SalaryMaster;
use App\Models\SalaryMasterBpjsProgram;
use App\Models\SalaryMasterComponent;
use App\Models\SalaryMasterComponentTier;
use App\Models\User;
use App\Services\EmployeeSalaryWriter;
use App\Support\BasicWageComponent;
use App\Support\SalaryCompliance;
use App\Support\SalaryPeriodLock;
use App\Support\SalarySettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * "Master Gaji" (BPR manual 1.2.1): salary templates — a named set of
 * components plus period/cut-off/day settings — attached to employees so
 * payroll runs against a consistent structure per kategori gaji.
 */
class SalaryMasterController extends Controller
{
    /**
     * The permission module that gates this controller's action-level checks.
     */
    private const MODULE = 'payroll';

    public function index(Request $request): Response
    {
        $this->ensureCan($request, 'view');

        $tenantId = (int) $request->user()->tenant_id;

        $masters = SalaryMaster::forTenant($tenantId)
            ->withCount(['employees', 'components as included_count' => fn ($q) => $q->where('included', true)])
            ->orderBy('code')
            ->get()
            ->map(fn (SalaryMaster $m): array => [
                'id' => $m->id,
                'code' => $m->code,
                'category' => $m->category,
                'note' => $m->note,
                'is_active' => $m->is_active,
                'employees_count' => $m->employees_count,
                'included_count' => $m->included_count,
            ]);

        // One screen, three tabs: Master Gaji → Gaji Karyawan → Penetapan
        // Massal. Each keeps its own URL so links and redirects still land on
        // the right tab.
        return Inertia::render('avana/payroll-master-gaji/index', [
            'tab' => 'master',
            'masters' => $masters,
        ]);
    }

    /**
     * The Master Gaji detail/setting form (BPR reference screens): the
     * Penerimaan|Potongan membership checklist, the perhitungan settings, and
     * the Prorate / Overtime / Kompensasi component checklists.
     */
    public function setting(Request $request, SalaryMaster $master): Response
    {
        $this->ensureCan($request, 'view');
        $this->ensureOwnership($request, $master->tenant_id);

        $tenantId = (int) $request->user()->tenant_id;

        $master->load('components.tiers');

        $flags = $master->components->keyBy('payroll_component_id');
        $bpjsFlags = SalaryMasterBpjsProgram::query()
            ->where('tenant_id', $tenantId)
            ->where('salary_master_id', $master->id)
            ->get()
            ->keyBy('bpjs_program_id');
        $hasSavedBpjsSelection = $bpjsFlags->isNotEmpty();

        // Only active components are offered: the documented setup ends with
        // "aktifkan komponen — setelah aktif, komponen otomatis tersedia untuk
        // dipilih di Master Gaji", and a deactivated one is no longer paid.
        $components = PayrollComponent::forTenant($tenantId)
            ->where(fn ($query) => $query->whereNull('status')->orWhere('status', 'active'))
            ->orderBy('name')
            ->get(['id', 'name', 'component_group', 'is_bpjs_base', 'calc_basis', 'tier_counts_late', 'tier_requires_shift', 'tier_rate_mode'])
            ->map(fn (PayrollComponent $c): array => [
                'id' => $c->id,
                'name' => $c->name,
                // Its rupiah is this template's own tier table, so ticking the
                // box only says who gets it — the figures are edited below the row.
                'tiered' => $c->calc_basis === PayrollComponent::BASIS_PER_ON_TIME_DAY,
                // The table itself, editable here; empty until HR prices the bands.
                'tier_detail' => $c->calc_basis === PayrollComponent::BASIS_PER_ON_TIME_DAY ? [
                    'tiers' => ($flags[$c->id]->tiers ?? collect())
                        ->map(fn (SalaryMasterComponentTier $tier): array => [
                            'min_days' => $tier->min_days,
                            'max_days' => $tier->max_days,
                            'amount' => (float) $tier->amount,
                        ])
                        ->values()
                        ->all(),
                    // The counting rules stay on the component — only the
                    // rupiah moved onto the template.
                    'mode' => $c->tier_rate_mode ?? PayrollComponent::TIER_RATE_PER_DAY,
                    'counts_late' => (bool) $c->tier_counts_late,
                    'requires_shift' => (bool) ($c->tier_requires_shift ?? true),
                ] : null,
                'group' => $c->component_group ?? 'penerimaan',
                'is_bpjs_base' => (bool) $c->is_bpjs_base,
                'included' => (bool) ($flags[$c->id]->included ?? false),
                'is_bpjs_exempt' => (bool) ($flags[$c->id]->is_bpjs_exempt ?? false),
                'amount' => (float) ($flags[$c->id]->amount ?? 0),
                'is_prorate' => (bool) ($flags[$c->id]->is_prorate ?? false),
                'is_kompensasi' => (bool) ($flags[$c->id]->is_kompensasi ?? false),
            ]);

        return Inertia::render('avana/payroll-master-gaji/setting', [
            'master' => [
                'id' => $master->id,
                'code' => $master->code,
                'category' => $master->category,
                'note' => $master->note,
                'is_active' => $master->is_active,
                'process_type' => $master->process_type,
                'period_start_day' => $master->period_start_day,
                'period_end_day' => $master->period_end_day,
                'cut_off_day' => $master->cut_off_day,
                'day_divisor' => $master->day_divisor,
                'day_calc_method' => $master->day_calc_method,
                'day_calc_method_id' => $master->day_calc_method_id,
                'overtime_calc_method' => $master->overtime_calc_method,
                'overtime_start_day' => $master->overtime_start_day,
                'overtime_end_day' => $master->overtime_end_day,
                'overtime_period' => $master->overtime_period,
                'attendance_start_day' => $master->attendance_start_day,
                'attendance_end_day' => $master->attendance_end_day,
                'attendance_period' => $master->attendance_period,
                'compensation_method' => $master->compensation_method,
                'probation_months' => $master->probation_months,
                'employees_count' => $master->employees()->count(),
            ],
            'components' => $components,
            'bpjsPrograms' => BpjsProgram::forTenant($tenantId)
                ->where('is_active', true)
                ->orderBy('name')
                ->get(['id', 'code', 'name'])
                ->map(fn (BpjsProgram $program): array => [
                    'id' => $program->id,
                    'code' => $program->code,
                    'name' => $program->name,
                    'included' => $hasSavedBpjsSelection
                        ? (bool) ($bpjsFlags[$program->id]->included ?? true)
                        : true,
                ])->all(),
            'dayCalcMethods' => DayCalcMethod::forTenant($tenantId)
                ->where('is_active', true)
                ->orderBy('name')
                ->get(['id', 'name', 'basis', 'divisor'])
                ->map(fn (DayCalcMethod $m): array => [
                    'id' => $m->id,
                    'name' => $m->name,
                    'basis' => $m->basis,
                    'divisor' => $m->divisor,
                ])->all(),
            'gradeOptions' => SalaryGrade::forTenant($tenantId)
                ->orderBy('level')
                ->get(['id', 'grade_code', 'grade_name', 'min_salary', 'mid_salary', 'max_salary'])
                ->map(fn (SalaryGrade $grade): array => [
                    'id' => $grade->id,
                    'label' => $grade->grade_code.' · '.$grade->grade_name,
                    'min' => (float) $grade->min_salary,
                    'mid' => (float) $grade->mid_salary,
                    'max' => (float) $grade->max_salary,
                ])->all(),
            'salaries' => $this->employeeSalaries($master, $tenantId),
            // The earliest date a salary change may start: anything on or
            // before it sits inside a payroll that has already been finalized.
            'salaryFloor' => SalaryPeriodLock::lockedThrough($tenantId)?->addDay()->toDateString(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->ensureCan($request, 'create');
        $tenantId = (int) $request->user()->tenant_id;

        $data = $this->validateMaster($request, $tenantId);

        SalaryMaster::create([
            'tenant_id' => $tenantId,
            ...$this->masterAttributes($data, $request),
        ]);

        return back()->with('success', 'Master Gaji disimpan');
    }

    /**
     * Save the whole setting form in one go: the master's own fields plus the
     * component checklist and its nominals.
     *
     * The checklist used to save itself the moment a box was ticked or a nominal
     * lost focus, so a typo was already stored before it could be spotted and
     * leaving the form without pressing Simpan still changed the template.
     * Nothing is written now until this request, and it lands back on the list.
     */
    public function update(Request $request, SalaryMaster $master): RedirectResponse
    {
        $this->ensureCan($request, 'update');
        $this->ensureOwnership($request, $master->tenant_id);

        $data = $this->validateMaster($request, (int) $master->tenant_id, $master->id);
        $components = $this->validateComponents($request, (int) $master->tenant_id);
        $bpjsPrograms = $this->validateBpjsPrograms($request, (int) $master->tenant_id);

        DB::transaction(function () use ($master, $data, $request, $components, $bpjsPrograms): void {
            $master->update($this->masterAttributes($data, $request));

            if ($components !== null) {
                $this->syncComponents($master, $components);
            }

            if ($bpjsPrograms !== null) {
                $this->syncBpjsPrograms($master, $bpjsPrograms);
            }
        });

        return to_route('avana.payroll.master-gaji')->with('success', 'Master Gaji diperbarui');
    }

    /**
     * The component checklist as the form posts it, or null when the request
     * carries none (the list screen's inline edit does not send one).
     *
     * @return list<array<string, mixed>>|null
     */
    private function validateComponents(Request $request, int $tenantId): ?array
    {
        if (! is_array($request->input('components'))) {
            return null;
        }

        $data = $request->validate([
            'components' => ['array'],
            'components.*.payroll_component_id' => [
                'required',
                'integer',
                'distinct:strict',
                Rule::exists('payroll_components', 'id')->where('tenant_id', $tenantId),
            ],
            'components.*.included' => ['required', 'boolean'],
            'components.*.is_bpjs_exempt' => ['sometimes', 'boolean'],
            'components.*.is_prorate' => ['required', 'boolean'],
            'components.*.is_kompensasi' => ['required', 'boolean'],
            'components.*.amount' => ['required', 'numeric', 'min:0'],
            'components.*.tiers' => ['nullable', 'array', 'max:20'],
            'components.*.tiers.*.min_days' => ['required', 'integer', 'min:1', 'max:31'],
            'components.*.tiers.*.max_days' => ['nullable', 'integer', 'min:1', 'max:31', 'gte:components.*.tiers.*.min_days'],
            'components.*.tiers.*.amount' => ['required', 'numeric', 'min:0'],
        ], [
            'components.*.tiers.*.max_days.gte' => 'Hari "sampai" tidak boleh lebih kecil dari "dari".',
        ]);

        foreach ($data['components'] as $index => $component) {
            $this->validatedTierTable($component['tiers'] ?? [], "components.{$index}.tiers");
        }

        return $data['components'];
    }

    /**
     * The posted band table of one tiered checklist row, sorted, with
     * overlapping bands refused before anything is saved — a day count must
     * land in exactly one band.
     *
     * @param  list<array<string, mixed>>  $tiers
     * @return list<array{min_days: int, max_days: int|null, amount: float}>
     */
    private function validatedTierTable(array $tiers, string $errorKey): array
    {
        $table = collect($tiers)
            ->map(fn (array $tier): array => [
                'min_days' => (int) $tier['min_days'],
                'max_days' => isset($tier['max_days']) && $tier['max_days'] !== '' ? (int) $tier['max_days'] : null,
                'amount' => (float) $tier['amount'],
            ])
            ->sortBy('min_days')
            ->values();

        foreach ($table as $index => $tier) {
            $next = $table->get($index + 1);

            if ($next !== null && ($tier['max_days'] === null || $tier['max_days'] >= $next['min_days'])) {
                throw ValidationException::withMessages([
                    $errorKey => sprintf('Jenjang %d hari ke atas bertumpuk dengan jenjang %d hari — satu jumlah hari hanya boleh masuk satu jenjang.', $tier['min_days'], $next['min_days']),
                ]);
            }
        }

        return $table->all();
    }

    /**
     * @return list<array{bpjs_program_id: int, included: bool}>|null
     */
    private function validateBpjsPrograms(Request $request, int $tenantId): ?array
    {
        if (! is_array($request->input('bpjs_programs'))) {
            return null;
        }

        $data = $request->validate([
            'bpjs_programs' => ['array'],
            'bpjs_programs.*.bpjs_program_id' => [
                'required',
                'integer',
                'distinct:strict',
                Rule::exists('bpjs_programs', 'id')->where('tenant_id', $tenantId),
            ],
            'bpjs_programs.*.included' => ['required', 'boolean'],
        ]);

        return $data['bpjs_programs'];
    }

    /**
     * Write the checklist onto the template: a row is kept while any flag is
     * set on it and dropped once every flag is cleared, so an unticked
     * component leaves nothing behind.
     *
     * @param  list<array<string, mixed>>  $components
     */
    private function syncComponents(SalaryMaster $master, array $components): void
    {
        // Which checklist rows carry their own rate table: only the Per Hari
        // Tepat Waktu components — every other row's money is its amount.
        $tieredComponentIds = PayrollComponent::forTenant((int) $master->tenant_id)
            ->where('calc_basis', PayrollComponent::BASIS_PER_ON_TIME_DAY)
            ->pluck('id')
            ->flip();

        foreach ($components as $component) {
            $row = $master->components()->firstOrNew([
                'payroll_component_id' => $component['payroll_component_id'],
            ]);

            $row->included = (bool) $component['included'];
            $row->is_bpjs_exempt = $row->included && (bool) ($component['is_bpjs_exempt'] ?? false);
            $row->is_prorate = (bool) $component['is_prorate'];
            $row->is_kompensasi = (bool) $component['is_kompensasi'];
            // A nominal belongs to a component that is actually paid; keeping it
            // on an unticked row would resurrect an old figure the next time
            // somebody ticks the box back on.
            $row->amount = $row->included ? $component['amount'] : 0;

            $stillReferenced = $row->included || $row->is_prorate || $row->is_kompensasi;

            if (! $stillReferenced) {
                if ($row->exists) {
                    $row->delete();
                }

                continue;
            }

            $row->save();

            if ($tieredComponentIds->has($component['payroll_component_id'])) {
                // The band table only lives on a row that is actually paid;
                // dropping the membership must not leave old rates behind.
                $this->syncTierTable(
                    $row,
                    $row->included ? $this->validatedTierTable($component['tiers'] ?? [], 'components') : [],
                    (int) $master->tenant_id,
                );
            }
        }
    }

    /**
     * Replace a template row's rate table with the posted one. Tiers of a
     * deleted row go with it through the foreign key's cascade.
     *
     * @param  list<array{min_days: int, max_days: int|null, amount: float}>  $tiers
     */
    private function syncTierTable(SalaryMasterComponent $row, array $tiers, int $tenantId): void
    {
        $row->tiers()->delete();

        foreach ($tiers as $tier) {
            $row->tiers()->create([...$tier, 'tenant_id' => $tenantId]);
        }
    }

    /**
     * Persist one selected/unselected row per BPJS program shown on the form.
     *
     * @param  list<array{bpjs_program_id: int, included: bool}>  $programs
     */
    private function syncBpjsPrograms(SalaryMaster $master, array $programs): void
    {
        $programIds = collect($programs)
            ->pluck('bpjs_program_id')
            ->map(fn (int $id): int => $id)
            ->all();

        $existingPrograms = SalaryMasterBpjsProgram::query()
            ->where('tenant_id', $master->tenant_id)
            ->where('salary_master_id', $master->id);

        if ($programIds !== []) {
            $existingPrograms->whereNotIn('bpjs_program_id', $programIds);
        }

        $existingPrograms->delete();

        foreach ($programs as $program) {
            SalaryMasterBpjsProgram::updateOrCreate(
                [
                    'tenant_id' => $master->tenant_id,
                    'salary_master_id' => $master->id,
                    'bpjs_program_id' => $program['bpjs_program_id'],
                ],
                ['included' => (bool) $program['included']],
            );
        }
    }

    public function destroy(Request $request, SalaryMaster $master): RedirectResponse
    {
        $this->ensureCan($request, 'archive');
        $this->ensureOwnership($request, $master->tenant_id);

        $master->delete();

        return back()->with('success', 'Master Gaji dihapus');
    }

    /**
     * @var array<int, string>
     */
    private const COMPONENT_FLAGS = ['included', 'is_prorate', 'is_kompensasi'];

    /**
     * Toggle one checklist flag (included membership, or the prorate / overtime /
     * kompensasi section flags) on a component for this Master Gaji. The row is
     * kept while any flag is set and removed once every flag is cleared.
     */
    public function setComponent(Request $request, SalaryMaster $master): RedirectResponse
    {
        $this->ensureCan($request, 'update');
        $this->ensureOwnership($request, $master->tenant_id);

        $tenantId = (int) $request->user()->tenant_id;

        $data = $request->validate([
            'payroll_component_id' => ['required', 'integer', Rule::exists('payroll_components', 'id')->where('tenant_id', $tenantId)],
            'flag' => ['required', Rule::in(self::COMPONENT_FLAGS)],
            'checked' => ['required', 'boolean'],
        ]);

        $row = $master->components()->firstOrNew(['payroll_component_id' => $data['payroll_component_id']]);

        // A brand-new row must start with every flag off (the table default for
        // `included` is true), so toggling e.g. prorate never silently marks the
        // component as a paid member.
        if (! $row->exists) {
            $row->included = false;
            $row->is_prorate = false;
            $row->is_kompensasi = false;
        }

        $row->{$data['flag']} = $data['checked'];

        if ($data['flag'] === 'included' && ! $data['checked']) {
            $row->is_bpjs_exempt = false;
        }

        $row->save();

        if ($data['flag'] === 'included' && ! $data['checked']) {
            $row->tiers()->delete();
        }

        // Drop the row once no flag is set so it does not linger empty.
        $stillReferenced = collect(self::COMPONENT_FLAGS)->contains(fn (string $f): bool => (bool) $row->{$f});

        if (! $stillReferenced) {
            $row->delete();
        }

        return back()->with('success', 'Komponen master diperbarui');
    }

    /**
     * Set the monthly nominal for a component on this Master Gaji. Master Gaji is
     * the single place nominals live; a per-employee salary row still overrides
     * it. The component is marked included so the amount is actually paid.
     */
    public function setComponentAmount(Request $request, SalaryMaster $master): RedirectResponse
    {
        $this->ensureCan($request, 'update');
        $this->ensureOwnership($request, $master->tenant_id);

        $tenantId = (int) $request->user()->tenant_id;

        $data = $request->validate([
            'payroll_component_id' => ['required', 'integer', Rule::exists('payroll_components', 'id')->where('tenant_id', $tenantId)],
            'amount' => ['required', 'numeric', 'min:0'],
        ]);

        $row = $master->components()->firstOrNew(['payroll_component_id' => $data['payroll_component_id']]);

        // Setting a nominal implies membership, so a fresh row is paid.
        if (! $row->exists) {
            $row->included = true;
            $row->is_prorate = false;
            $row->is_kompensasi = false;
        }

        $row->amount = $data['amount'];
        $row->save();

        return back()->with('success', 'Nominal komponen master disimpan');
    }

    /**
     * Keep the legacy endpoint harmless: every mass change must pass through
     * the canonical preview before salary rows can be written.
     */
    public function assign(Request $request, SalaryMaster $master): RedirectResponse
    {
        $this->ensureCan($request, 'update');
        $this->ensureOwnership($request, $master->tenant_id);

        return redirect()
            ->route('avana.payroll.penetapan-massal', ['salary_master_id' => $master->id])
            ->with('warning', 'Pilih karyawan dan periksa preview sebelum menerapkan Master Gaji.');
    }

    /**
     * Put an employee in a Struktur & Skala Upah grade, so their salary has a
     * band to be judged against.
     */
    public function setEmployeeGrade(Request $request, SalaryMaster $master): RedirectResponse
    {
        $this->ensureCan($request, 'update');
        $this->ensureOwnership($request, $master->tenant_id);

        $tenantId = (int) $request->user()->tenant_id;

        $data = $request->validate([
            'employee_id' => ['required', 'integer', Rule::exists('employees', 'id')->where('tenant_id', $tenantId)],
            'salary_grade_id' => ['nullable', 'integer', Rule::exists('salary_grades', 'id')->where('tenant_id', $tenantId)],
        ]);

        Employee::forTenant($tenantId)
            ->whereKey($data['employee_id'])
            ->update(['salary_grade_id' => $data['salary_grade_id'] ?? null]);

        return back()->with('success', 'Grade karyawan disimpan');
    }

    /**
     * Set an employee's own Gaji Pokok, overriding the template nominal, and
     * report back when the result falls under the UMR or outside the grade band
     * rather than saving it silently.
     *
     * The salary is versioned, not overwritten: the row in force is closed the
     * day before the new one starts, so last year's payslips keep computing
     * from last year's figure.
     */
    public function setEmployeeSalary(Request $request, SalaryMaster $master): RedirectResponse
    {
        $this->ensureCan($request, 'update');
        $this->ensureOwnership($request, $master->tenant_id);

        $tenantId = (int) $request->user()->tenant_id;

        if (! $master->is_active) {
            return back()->withErrors(['salary_master_id' => 'Master Gaji nonaktif tidak dapat dipakai untuk mengubah gaji karyawan.']);
        }

        $data = $request->validate([
            'employee_id' => ['required', 'integer', Rule::exists('employees', 'id')->where('tenant_id', $tenantId)->where('status', 'active')],
            'amount' => ['required', 'numeric', 'min:0'],
            'effective_start_date' => ['nullable', 'date'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $basic = BasicWageComponent::for((int) $tenantId);

        if ($basic === null) {
            return back()->withErrors(['amount' => 'Komponen Gaji Pokok (BASIC) belum ada di Master Komponen.']);
        }

        $from = Carbon::parse(
            $data['effective_start_date'] ?? SalaryPeriodLock::suggestedDate($tenantId),
        )->startOfDay();

        $refusal = SalaryPeriodLock::refusal($tenantId, $from);

        if ($refusal !== null) {
            return back()->withErrors(['effective_start_date' => $refusal]);
        }

        $status = SalarySettings::statusFor($tenantId);

        DB::transaction(function () use ($tenantId, $data, $from, $request, $master, $basic, $status): void {
            $changeSet = SalaryChangeSet::create([
                'tenant_id' => $tenantId,
                'employee_id' => $data['employee_id'],
                'salary_master_id' => $master->id,
                'change_type' => 'individual',
                'effective_start_date' => $from->toDateString(),
                'status' => $status,
                'reason' => $data['reason'] ?? null,
                'created_by' => $request->user()->id,
            ]);

            EmployeeSalaryWriter::record(
                $tenantId,
                (int) $data['employee_id'],
                (int) $basic->id,
                (float) $data['amount'],
                $from,
                $data['reason'] ?? null,
                (int) $request->user()->id,
                (int) $master->id,
                $status,
                $changeSet->id,
                'employee_override',
            );

            if ($status === 'active' && $from->lte(today())) {
                Employee::forTenant($tenantId)
                    ->whereKey($data['employee_id'])
                    ->update(['salary_master_id' => $master->id]);
            }
        });

        $employee = Employee::forTenant($tenantId)->with('salaryGrade')->findOrFail($data['employee_id']);
        $wage = SalaryCompliance::monthlyWage($employee, $tenantId);
        $verdict = SalaryCompliance::verdict(
            $wage['total'],
            SalaryCompliance::umrFor($employee, $tenantId),
            $employee->salaryGrade,
        );

        $warnings = array_values(array_filter([
            $verdict['umr_status'] === 'below' ? $verdict['umr_label'] : null,
            in_array($verdict['grade_status'], ['below_min', 'above_max'], true) ? $verdict['grade_label'] : null,
        ]));

        if ($warnings !== []) {
            return back()->with('warning', 'Gaji tersimpan, tapi: '.implode(' · ', $warnings));
        }

        return back()->with('success', 'Gaji pokok karyawan disimpan');
    }

    /**
     * The employees on this Master Gaji with their grade, wage split and the
     * UMR / skala upah verdict — the "Contoh Data — Master Gaji" table of the
     * setup documentation, computed rather than typed.
     *
     * @return list<array<string, mixed>>
     */
    private function employeeSalaries(SalaryMaster $master, int $tenantId): array
    {
        return Employee::forTenant($tenantId)
            ->where('salary_master_id', $master->id)
            ->with(['salaryGrade', 'branch:id,name'])
            ->orderBy('full_name')
            ->get()
            ->map(function (Employee $employee) use ($tenantId): array {
                $wage = SalaryCompliance::monthlyWage($employee, $tenantId);
                $umr = SalaryCompliance::umrFor($employee, $tenantId);

                return [
                    'id' => $employee->id,
                    'name' => $employee->full_name,
                    'number' => $employee->employee_number,
                    'branch' => $employee->branch?->name,
                    'salary_grade_id' => $employee->salary_grade_id,
                    'effective_from' => $wage['effective_from'],
                    'basic' => $wage['basic'],
                    'allowances' => $wage['allowances'],
                    'total' => $wage['total'],
                    ...SalaryCompliance::verdict($wage['total'], $umr, $employee->salaryGrade),
                ];
            })
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function validateMaster(Request $request, int $tenantId, ?int $ignoreId = null): array
    {
        $code = Rule::unique('salary_masters', 'code')->where('tenant_id', $tenantId);

        if ($ignoreId !== null) {
            $code->ignore($ignoreId);
        }

        $day = ['nullable', 'integer', 'min:1', 'max:31'];
        $period = ['nullable', Rule::in(['berjalan', 'bulan_lalu'])];

        return $request->validate([
            'code' => ['required', 'string', 'max:255', $code],
            'category' => ['required', 'string', 'max:255'],
            'note' => ['nullable', 'string', 'max:255'],
            'is_active' => ['boolean'],
            'process_type' => ['nullable', Rule::in(['normal', 'bulan_lalu'])],
            'period_start_day' => $day,
            'period_end_day' => $day,
            'cut_off_day' => $day,
            'day_divisor' => ['nullable', 'integer', 'min:1', 'max:31'],
            'day_calc_method' => ['nullable', Rule::in(['absen', 'hari_kerja', 'hari_kalender', 'formula'])],
            'day_calc_method_id' => ['nullable', 'integer', Rule::exists('day_calc_methods', 'id')->where('tenant_id', $tenantId)],
            'overtime_calc_method' => ['nullable', Rule::in(SalaryMaster::OVERTIME_METHODS)],
            'overtime_start_day' => $day,
            'overtime_end_day' => $day,
            'overtime_period' => $period,
            'attendance_start_day' => $day,
            'attendance_end_day' => $day,
            'attendance_period' => $period,
            'compensation_method' => ['nullable', 'string', 'max:255'],
            'probation_months' => ['nullable', 'integer', 'min:0', 'max:36'],
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function masterAttributes(array $data, Request $request): array
    {
        return [
            'code' => $data['code'],
            'category' => $data['category'],
            'note' => $data['note'] ?? null,
            'is_active' => $request->boolean('is_active', true),
            'process_type' => $data['process_type'] ?? null,
            'period_start_day' => $data['period_start_day'] ?? null,
            'period_end_day' => $data['period_end_day'] ?? null,
            'cut_off_day' => $data['cut_off_day'] ?? null,
            'day_divisor' => $data['day_divisor'] ?? null,
            'day_calc_method' => $data['day_calc_method'] ?? null,
            'day_calc_method_id' => $data['day_calc_method_id'] ?? null,
            'overtime_calc_method' => $data['overtime_calc_method'] ?? null,
            'overtime_start_day' => $data['overtime_start_day'] ?? null,
            'overtime_end_day' => $data['overtime_end_day'] ?? null,
            'overtime_period' => $data['overtime_period'] ?? null,
            'attendance_start_day' => $data['attendance_start_day'] ?? null,
            'attendance_end_day' => $data['attendance_end_day'] ?? null,
            'attendance_period' => $data['attendance_period'] ?? null,
            'compensation_method' => $data['compensation_method'] ?? null,
            'probation_months' => $data['probation_months'] ?? null,
        ];
    }

    private function ensureOwnership(Request $request, int|string|null $tenantId): void
    {
        abort_if((int) $tenantId !== (int) $request->user()->tenant_id, 404);
    }

    private function ensureCan(Request $request, string $action): void
    {
        /** @var User $user */
        $user = $request->user();

        if ($user->isSuperAdmin()) {
            return;
        }

        abort_unless($user->hasPermissionTo(self::MODULE.'.'.$action), 403);
    }
}
