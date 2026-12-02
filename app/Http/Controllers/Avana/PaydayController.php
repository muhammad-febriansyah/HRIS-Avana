<?php

namespace App\Http\Controllers\Avana;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\Payday;
use App\Models\User;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * "Mapping Payday": which employees are paid when, and which slice of
 * attendance their pay is computed from.
 *
 * A group's cut-off takes precedence over the Master Gaji window during a
 * payroll run, and its pay date lands in the payslip snapshot — so unlike the
 * screen this replaces, what is configured here shows up in the result.
 */
class PaydayController extends Controller
{
    /**
     * The permission module that gates this controller's action-level checks.
     */
    private const MODULE = 'payroll';

    public function index(Request $request): Response
    {
        $this->ensureCan($request, 'view');

        $tenantId = (int) $request->user()->tenant_id;
        $month = Carbon::now();

        $paydays = Payday::forTenant($tenantId)
            ->withCount('employees')
            ->orderBy('code')
            ->get()
            ->map(fn (Payday $payday): array => [
                'id' => $payday->id,
                'code' => $payday->code,
                'name' => $payday->name,
                'cycle' => $payday->cycle ?? Payday::CYCLE_MONTHLY,
                'cycle_label' => Payday::CYCLE_LABELS[$payday->cycle ?? Payday::CYCLE_MONTHLY] ?? $payday->cycle,
                'pay_mode' => $payday->pay_mode,
                'pay_day' => $payday->pay_day,
                'pay_label' => $payday->payLabel(),
                'next_pay_date' => $payday->isPaidByPeriod() ? null : $payday->payDateFor($month)->toDateString(),
                'cut_off_start_day' => $payday->cut_off_start_day,
                'cut_off_end_day' => $payday->cut_off_end_day,
                'cut_off_label' => $payday->cutOffLabel(),
                'description' => $payday->description,
                'is_active' => $payday->is_active,
                'employees_count' => $payday->employees_count,
            ]);

        return Inertia::render('avana/payroll-payday/index', [
            'paydays' => $paydays,
            'employees' => Employee::forTenant($tenantId)
                ->where('status', 'active')
                ->orderBy('full_name')
                ->get(['id', 'full_name', 'employee_number', 'payday_id'])
                ->map(fn (Employee $employee): array => [
                    'id' => $employee->id,
                    'name' => $employee->full_name,
                    'number' => $employee->employee_number,
                    'payday_id' => $employee->payday_id,
                ])->values(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->ensureCan($request, 'create');

        $tenantId = (int) $request->user()->tenant_id;
        $data = $this->validatePayday($request, $tenantId);

        Payday::create(['tenant_id' => $tenantId] + $data);

        return back()->with('success', 'Kelompok payday dibuat');
    }

    public function update(Request $request, Payday $payday): RedirectResponse
    {
        $this->ensureCan($request, 'update');
        abort_if((int) $payday->tenant_id !== (int) $request->user()->tenant_id, 404);

        $payday->update($this->validatePayday($request, (int) $payday->tenant_id, $payday->id));

        return back()->with('success', 'Kelompok payday diperbarui');
    }

    public function destroy(Request $request, Payday $payday): RedirectResponse
    {
        $this->ensureCan($request, 'archive');
        abort_if((int) $payday->tenant_id !== (int) $request->user()->tenant_id, 404);

        $payday->delete();

        return back()->with('success', 'Kelompok payday dihapus');
    }

    /**
     * Map employees to a group — or, with a null group, unmap them.
     */
    public function assign(Request $request): RedirectResponse
    {
        $this->ensureCan($request, 'update');

        $tenantId = (int) $request->user()->tenant_id;

        $data = $request->validate([
            'payday_id' => ['nullable', 'integer', Rule::exists('paydays', 'id')->where('tenant_id', $tenantId)],
            'employee_ids' => ['required', 'array', 'min:1'],
            'employee_ids.*' => ['integer', Rule::exists('employees', 'id')->where('tenant_id', $tenantId)],
        ]);

        Employee::forTenant($tenantId)
            ->whereIn('id', $data['employee_ids'])
            ->update(['payday_id' => $data['payday_id'] ?? null]);

        return back()->with('success', $data['payday_id'] === null
            ? 'Karyawan dilepas dari kelompok payday'
            : 'Karyawan dipetakan ke kelompok payday');
    }

    /**
     * @return array<string, mixed>
     */
    private function validatePayday(Request $request, int $tenantId, ?int $ignoreId = null): array
    {
        $code = Rule::unique('paydays', 'code')->where(fn ($query) => $query->where('tenant_id', $tenantId));

        if ($ignoreId !== null) {
            $code = $code->ignore($ignoreId);
        }

        $data = $request->validate([
            'code' => ['required', 'string', 'max:50', $code],
            'name' => ['required', 'string', 'max:255'],
            'cycle' => ['sometimes', Rule::in(Payday::CYCLES)],
            'pay_mode' => ['required', Rule::in(['date', 'end_of_month'])],
            'pay_day' => [
                'nullable', 'integer', 'min:1', 'max:31',
                Rule::requiredIf(fn (): bool => $request->input('pay_mode') === 'date'
                    && in_array($request->input('cycle', Payday::CYCLE_MONTHLY), [null, Payday::CYCLE_MONTHLY], true)),
            ],
            'cut_off_start_day' => ['nullable', 'integer', 'min:1', 'max:31', 'required_with:cut_off_end_day'],
            'cut_off_end_day' => [
                'nullable', 'integer', 'min:1', 'max:31', 'required_with:cut_off_start_day',
                $this->closesBeforePayday($request),
            ],
            'description' => ['nullable', 'string', 'max:255'],
            'is_active' => ['required', 'boolean'],
        ], [
            'pay_day.required' => 'Tanggal pembayaran wajib diisi untuk mode tanggal tetap.',
            'cut_off_start_day.required_with' => 'Cut-off harus punya tanggal awal dan akhir.',
            'cut_off_end_day.required_with' => 'Cut-off harus punya tanggal awal dan akhir.',
        ]);

        $data['cycle'] ??= Payday::CYCLE_MONTHLY;

        // A group paid at month end has no fixed day; keep the column clean so
        // the label never contradicts the mode.
        if ($data['pay_mode'] === 'end_of_month') {
            $data['pay_day'] = null;
        }

        // A weekly or biweekly group is paid on its period's own dates: a day
        // of the month and a monthly cut-off would only mislead.
        if ($data['cycle'] !== Payday::CYCLE_MONTHLY) {
            $data['pay_day'] = null;
            $data['cut_off_start_day'] = null;
            $data['cut_off_end_day'] = null;
        }

        return $data;
    }

    /**
     * A cut-off has to close before payday, or the month cannot be paid.
     *
     * Payroll reads attendance up to the cut-off, and a per-day allowance is
     * only totalled once that window shuts; the bank transfer file in turn
     * needs a locked run. So a group whose cut-off closes on or after its pay
     * date can never be paid on time — the failure shows up as a stuck payroll
     * weeks later, which is far from the screen that caused it.
     *
     * A group paid at month end is measured against the shortest month, so the
     * rule holds in February too.
     */
    private function closesBeforePayday(Request $request): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($request): void {
            if ($value === null || $value === '') {
                return;
            }

            // A weekly or biweekly group drops its cut-off on save.
            if (! in_array($request->input('cycle', Payday::CYCLE_MONTHLY), [null, Payday::CYCLE_MONTHLY], true)) {
                return;
            }

            if ($request->input('pay_mode') === 'end_of_month') {
                if ((int) $value >= 28) {
                    $fail('Cut-off harus tutup sebelum tanggal bayar. Kelompok yang dibayar akhir bulan perlu cut-off paling lambat tanggal 27.');
                }

                return;
            }

            $payDay = $request->input('pay_day');

            if ($payDay !== null && $payDay !== '' && (int) $value >= (int) $payDay) {
                $fail('Cut-off harus tutup sebelum tanggal bayar — payroll tidak bisa dihitung sebelum kehadiran ditutup. Contoh: cut-off 21 s.d. 20 untuk gajian tanggal 25.');
            }
        };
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
