<?php

namespace App\Http\Controllers\Avana;

use App\Exceptions\Pph21ConfigurationException;
use App\Exports\PayrollTransferExport;
use App\Http\Controllers\Controller;
use App\Http\Resources\Avana\PayrollPeriodResource;
use App\Jobs\RunPayrollJob;
use App\Models\AbsencePenaltyRule;
use App\Models\Attendance;
use App\Models\AttendancePenalty;
use App\Models\AuditLog;
use App\Models\BpjsProgram;
use App\Models\Company;
use App\Models\DayCalcMethod;
use App\Models\Employee;
use App\Models\EmployeeBpjsProfile;
use App\Models\EmployeeBpjsProgram;
use App\Models\EmployeeSalaryComponent;
use App\Models\IncentiveCalculation;
use App\Models\Loan;
use App\Models\OvertimeRequest;
use App\Models\OvertimeSalaryBand;
use App\Models\Payday;
use App\Models\PayrollComponent;
use App\Models\PayrollCorrection;
use App\Models\PayrollPeriod;
use App\Models\PayrollRun;
use App\Models\PayrollRunItem;
use App\Models\PkpRate;
use App\Models\PtkpRate;
use App\Models\SalaryMaster;
use App\Models\SalaryMasterBpjsProgram;
use App\Models\SalaryMasterComponent;
use App\Models\SalaryMasterComponentTier;
use App\Models\SalaryRapel;
use App\Models\TaxProfile;
use App\Models\Tenant;
use App\Models\UmrRate;
use App\Services\IncentiveCalculator;
use App\Services\OvertimePayableHours;
use App\Services\SalaryMasterAssignment;
use App\Support\AttendanceFines;
use App\Support\BasicWageComponent;
use App\Support\OvertimeRules;
use App\Support\PayrollAttendanceWindow;
use App\Support\Pph21Calculator;
use App\Support\Pph21Ter;
use App\Support\TaxForm1721;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Maatwebsite\Excel\Facades\Excel;
use Mpdf\Mpdf;
use Mpdf\Output\Destination;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PayrollController extends Controller
{
    use AuthorizesRequests;

    /**
     * Supported payroll cycles (period length presets).
     *
     * @var array<int, string>
     */
    private const CYCLES = ['monthly', 'weekly', 'biweekly'];

    /**
     * Bases earned day by day: their month's total only exists once the
     * attendance cut-off has closed.
     *
     * @var list<string>
     */
    private const DAY_EARNED_BASES = [PayrollComponent::BASIS_PER_PRESENT_DAY, PayrollComponent::BASIS_PER_ON_TIME_DAY];

    /** Employees computed per committed chunk of a payroll run. */
    private const RUN_CHUNK = 50;

    /**
     * Company-paid premiums that are the employee's income for PPh 21.
     *
     * JKK, JKM and BPJS Kesehatan are a benefit the employee receives now, so
     * they belong in the month's bruto the TER rate is applied to. JHT and JP
     * are deliberately absent: those are deferred, and taxed when the employee
     * draws them, not when the company pays them in.
     *
     * @var array<int, string>
     */
    private const TAXABLE_COMPANY_PREMIUMS = ['jkk', 'jkm', 'kesehatan'];

    /**
     * Employee-paid premiums that come off gross in the annual reconciliation.
     *
     * The employee's own JHT and JP are pension-type contributions and reduce
     * the year's taxable income. They do NOT reduce the monthly TER base — TER
     * is applied to bruto by definition.
     *
     * @var array<int, string>
     */
    private const DEDUCTIBLE_EMPLOYEE_PREMIUMS = ['jht', 'jp'];

    /**
     * Payslip label for each programme's employee premium.
     *
     * The premium is deducted per programme rather than as one "BPJS
     * (Karyawan)" figure: HR reconciles a payslip against their own sheet line
     * by line, and a single total hides which rate or which contribution base
     * produced it.
     *
     * @var array<string, string>
     */
    private const BPJS_EMPLOYEE_LABELS = [
        'kesehatan' => 'BPJS Kesehatan (Karyawan)',
        'jht' => 'JHT (Karyawan)',
        'jp' => 'JP (Karyawan)',
        'jkk' => 'JKK (Karyawan)',
        'jkm' => 'JKM (Karyawan)',
    ];

    public function __construct(
        private readonly OvertimePayableHours $overtimeHoursVerifier,
        private readonly IncentiveCalculator $incentiveCalculator,
    ) {}

    /**
     * Display the payroll dashboard as its own read-only feature page.
     */
    public function dashboard(Request $request): Response
    {
        $this->authorize('viewAny', PayrollPeriod::class);

        $tenantId = $request->user()->tenant_id;
        $periodQuery = PayrollPeriod::forTenant($tenantId)
            ->regular()
            ->whereNotNull('start_date');

        $selectedPeriod = $request->filled('period')
            ? (clone $periodQuery)->whereKey($request->integer('period'))->first()
            : null;

        $selectedPeriod ??= $periodQuery
            ->orderByDesc('start_date')
            ->orderByDesc('id')
            ->first();

        $selectedRun = $selectedPeriod === null
            ? null
            : PayrollRun::forTenant($tenantId)
                ->current()
                ->where('payroll_period_id', $selectedPeriod->id)
                ->whereNull('branch_id')
                ->orderByDesc('id')
                ->first();

        return Inertia::render('avana/payroll/dashboard', [
            'dashboard' => $this->payrollDashboard($tenantId, $selectedPeriod, $selectedRun),
        ]);
    }

    /**
     * Display the payroll periods list, latest-run summary and a sample payslip.
     */
    public function index(Request $request): Response
    {
        $this->authorize('viewAny', PayrollPeriod::class);

        $tenantId = $request->user()->tenant_id;

        $periods = PayrollPeriod::forTenant($tenantId)
            ->withCount('runs')
            ->with(['runs' => fn ($query) => $query->orderByDesc('id')])
            ->orderByDesc('start_date')
            ->paginate(10)
            ->withQueryString();

        // The period whose payslips are shown — a chosen one (?period) or the
        // latest. This lets HR open the recipient list for any month, not just
        // the current draft.
        $selectedPeriod = $request->filled('period')
            ? PayrollPeriod::forTenant($tenantId)
                ->with(['runs' => fn ($query) => $query->orderByDesc('id')])
                ->find($request->integer('period'))
            : null;

        $selectedPeriod ??= PayrollPeriod::forTenant($tenantId)
            ->with(['runs' => fn ($query) => $query->orderByDesc('id')])
            ->orderByDesc('start_date')
            ->first();

        $selectedRun = $selectedPeriod?->runs->first();

        // Recipient list is server-side paginated + filterable so a period with
        // hundreds of employees stays a small payload. HR can narrow by name/NIP,
        // tax scheme, or hide the not-yet-paid (net 0) rows.
        $search = trim((string) $request->input('search', ''));
        $scheme = trim((string) $request->input('scheme', ''));
        $onlyPaid = $request->boolean('only_paid');
        $perPage = min(max((int) $request->input('per_page', 20), 10), 100);

        $recipientsPage = $selectedRun === null ? null : PayrollRunItem::where('payroll_run_id', $selectedRun->id)
            ->with('employee:id,full_name,employee_number')
            ->when($search !== '', fn ($query) => $query->whereHas(
                'employee',
                fn ($sub) => $sub->where('full_name', 'like', "%{$search}%")
                    ->orWhere('employee_number', 'like', "%{$search}%"),
            ))
            ->when($scheme !== '', fn ($query) => $query->where('calculation_snapshot->tax->method', $scheme))
            ->when($onlyPaid, fn ($query) => $query->where('net_salary', '>', 0))
            ->orderByDesc('net_salary')
            ->paginate($perPage)
            ->withQueryString();

        $recipients = $recipientsPage === null ? [] : collect($recipientsPage->items())
            ->map(function (PayrollRunItem $item): array {
                $snapshot = is_array($item->calculation_snapshot) ? $item->calculation_snapshot : [];

                return [
                    'id' => $item->id,
                    'route_key' => $item->public_id,
                    'employee_id' => $item->employee_id,
                    'name' => $item->employee?->full_name ?? '—',
                    'employee_number' => $item->employee?->employee_number,
                    'gross' => $this->rupiah($item->gross_salary),
                    'deduction' => $this->rupiah($item->total_deduction),
                    'tax' => $this->rupiah($item->pph21_total),
                    'net' => $this->rupiah($item->net_salary),
                    'tax_method' => $snapshot['tax']['method'] ?? null,
                ];
            })
            ->all();

        $recipientMeta = $recipientsPage === null ? null : [
            'current_page' => $recipientsPage->currentPage(),
            'last_page' => $recipientsPage->lastPage(),
            'per_page' => $recipientsPage->perPage(),
            'from' => $recipientsPage->firstItem(),
            'to' => $recipientsPage->lastItem(),
            'total' => $recipientsPage->total(),
        ];

        return Inertia::render('avana/payroll/index', [
            'periods' => PayrollPeriodResource::collection($periods),
            'summary' => [
                'period' => $selectedPeriod?->name,
                'period_id' => $selectedPeriod?->id,
                'pay_date' => $selectedPeriod?->pay_date?->toDateString(),
                'start_date' => $selectedPeriod?->start_date?->toDateString(),
                'end_date' => $selectedPeriod?->end_date?->toDateString(),
                'status' => $selectedRun?->status ?? $selectedPeriod?->status,
                'status_label' => PayrollPeriodResource::statusLabel($selectedRun?->status ?? $selectedPeriod?->status),
                'approval_note' => $selectedRun?->approval_note,
                'rejection_note' => $selectedRun?->rejection_note,
                'total_gross' => $this->rupiah($selectedRun?->total_gross ?? 0),
                'total_deduction' => $this->rupiah($selectedRun?->total_deduction ?? 0),
                'total_tax' => $this->rupiah($selectedRun?->total_tax ?? 0),
                'total_net' => $this->rupiah($selectedRun?->total_net ?? 0),
                'employee_count' => (int) ($selectedRun?->employee_count ?? 0),
                'recipient_count' => $recipientMeta['total'] ?? 0,
            ],
            'recipients' => $recipients,
            'recipient_meta' => $recipientMeta,
            'slip' => $this->buildSampleSlip($tenantId, $selectedPeriod, $request->integer('slip_employee') ?: null, $selectedRun),
            'slip_employees' => Employee::forTenant($tenantId)
                ->where('status', 'active')
                ->orderBy('full_name')
                ->get(['id', 'full_name'])
                ->map(fn (Employee $employee): array => ['id' => $employee->id, 'name' => $employee->full_name])
                ->all(),
            'stale_run' => $this->runIsStale($tenantId, $selectedRun),
            // A queued run in progress, or one whose job died: the screen polls
            // the first and explains the second.
            'calculation' => $selectedRun !== null && in_array($selectedRun->status, [PayrollRun::STATUS_CALCULATING, PayrollRun::STATUS_FAILED], true) ? [
                'status' => $selectedRun->status,
                'done' => (int) $selectedRun->progress_done,
                'total' => (int) $selectedRun->progress_total,
                'stalled' => $selectedRun->status === PayrollRun::STATUS_CALCULATING && ! $selectedRun->isCalculating(),
                'failure_message' => $selectedRun->failure_message,
            ] : null,
            'pending_attendance_cut_off' => $selectedRun !== null
                ? $this->deferredAttendanceCutOff($selectedRun, $tenantId)
                : null,
            'missing_absence_penalty_rule' => ! AbsencePenaltyRule::forTenant($tenantId)
                ->where('is_active', true)
                ->exists(),
            'checklist' => $this->setupChecklist($tenantId),
            'filters' => $request->only(['search', 'status', 'per_page', 'period', 'scheme', 'only_paid', 'slip_employee']),
        ]);
    }

    /**
     * Build the read-only overview shown above the payroll operations.
     *
     * @return array<string, mixed>
     */
    private function payrollDashboard(int $tenantId, ?PayrollPeriod $selectedPeriod, ?PayrollRun $selectedRun): array
    {
        $regularPeriods = PayrollPeriod::forTenant($tenantId)
            ->regular()
            ->whereNotNull('start_date')
            ->orderByDesc('start_date')
            ->orderByDesc('id')
            ->get(['id', 'name', 'start_date']);

        $runsByPeriod = PayrollRun::forTenant($tenantId)
            ->current()
            ->whereNull('branch_id')
            ->whereIn('payroll_period_id', $regularPeriods->pluck('id'))
            ->orderByDesc('id')
            ->get([
                'id', 'payroll_period_id', 'status', 'total_gross', 'total_deduction',
                'total_tax', 'total_net', 'employee_count',
            ])
            ->groupBy('payroll_period_id')
            ->map(fn (Collection $runs): PayrollRun => $runs->first());

        $current = $this->dashboardRunData($selectedRun);
        $previousPeriod = $regularPeriods->first(
            fn (PayrollPeriod $period): bool => ($selectedPeriod?->start_date === null
                || $period->start_date?->lt($selectedPeriod->start_date))
                && $runsByPeriod->has($period->id),
        );
        $previous = $this->dashboardRunData(
            $previousPeriod === null ? null : $runsByPeriod->get($previousPeriod->id),
        );

        $trendEnd = $selectedPeriod?->start_date?->copy()->startOfMonth() ?? now()->startOfMonth();
        $monthLabels = [
            1 => 'Jan', 2 => 'Feb', 3 => 'Mar', 4 => 'Apr', 5 => 'Mei', 6 => 'Jun',
            7 => 'Jul', 8 => 'Agu', 9 => 'Sep', 10 => 'Okt', 11 => 'Nov', 12 => 'Des',
        ];
        $trend = collect(range(5, 0))
            ->map(function (int $monthsAgo) use ($trendEnd, $regularPeriods, $runsByPeriod, $monthLabels): array {
                $month = $trendEnd->copy()->subMonths($monthsAgo);
                $period = $regularPeriods->first(
                    fn (PayrollPeriod $candidate): bool => $candidate->start_date?->isSameMonth($month) ?? false,
                );
                $run = $period === null ? null : $runsByPeriod->get($period->id);

                return [
                    'label' => $monthLabels[$month->month].' '.$month->year,
                    'value' => $this->dashboardRunData($run)['gross'],
                ];
            })
            ->all();

        $periodOptions = $regularPeriods
            ->map(fn (PayrollPeriod $period): array => [
                'id' => $period->id,
                'label' => $period->name,
            ])
            ->values()
            ->all();

        if ($selectedPeriod !== null && ! collect($periodOptions)->contains('id', $selectedPeriod->id)) {
            array_unshift($periodOptions, ['id' => $selectedPeriod->id, 'label' => $selectedPeriod->name]);
        }

        return [
            'period' => $selectedPeriod?->name,
            'period_id' => $selectedPeriod?->id,
            'previous_period' => $previousPeriod?->name,
            'period_options' => $periodOptions,
            'kpis' => $this->dashboardKpis($current, $previous),
            'comparison' => [
                'current' => $current['gross'],
                'previous' => $previous['gross'],
                'change_percent' => $this->percentageChange($current['gross'], $previous['gross']),
                'difference' => $current['gross'] - $previous['gross'],
            ],
            'trend' => $trend,
            'distribution' => [
                ['label' => 'Gaji Bersih (Net)', 'value' => $current['net']],
                ['label' => 'PPh 21', 'value' => $current['tax']],
                ['label' => 'BPJS', 'value' => $current['bpjs']],
                ['label' => 'Lainnya', 'value' => $current['other_deduction']],
            ],
            'status' => $this->dashboardStatuses($selectedRun, $current['employee_count'], $current['error_count']),
            'departments' => $this->dashboardDepartments($selectedRun),
            'payment_summary' => $this->dashboardPaymentSummary($selectedRun, $current),
            'insight' => $this->dashboardInsight($current, $previous, $selectedPeriod),
        ];
    }

    /**
     * @return array{gross: float, deduction: float, tax: float, net: float, bpjs: float, other_deduction: float, employee_count: int, error_count: int}
     */
    private function dashboardRunData(?PayrollRun $run): array
    {
        if ($run === null) {
            return [
                'gross' => 0.0, 'deduction' => 0.0, 'tax' => 0.0, 'net' => 0.0,
                'bpjs' => 0.0, 'other_deduction' => 0.0, 'employee_count' => 0, 'error_count' => 0,
            ];
        }

        $itemTotals = DB::table('payroll_run_items')
            ->where('payroll_run_id', $run->id)
            ->selectRaw('COALESCE(SUM(bpjs_employee_total + bpjs_company_total), 0) AS bpjs')
            ->selectRaw("COALESCE(SUM(CASE WHEN status = 'error' THEN 1 ELSE 0 END), 0) AS error_count")
            ->first();

        $gross = (float) $run->total_gross;
        $tax = (float) $run->total_tax;
        $net = (float) $run->total_net;
        $bpjs = (float) ($itemTotals->bpjs ?? 0);

        return [
            'gross' => $gross,
            'deduction' => (float) $run->total_deduction,
            'tax' => $tax,
            'net' => $net,
            'bpjs' => $bpjs,
            'other_deduction' => max(0.0, $gross - $net - $tax - $bpjs),
            'employee_count' => (int) $run->employee_count,
            'error_count' => (int) ($itemTotals->error_count ?? 0),
        ];
    }

    /**
     * @param  array{gross: float, deduction: float, tax: float, net: float, bpjs: float, other_deduction: float, employee_count: int, error_count: int}  $current
     * @param  array{gross: float, deduction: float, tax: float, net: float, bpjs: float, other_deduction: float, employee_count: int, error_count: int}  $previous
     * @return array<int, array<string, mixed>>
     */
    private function dashboardKpis(array $current, array $previous): array
    {
        return collect([
            ['key' => 'gross', 'label' => 'Total Payroll (Gross)', 'icon' => 'coins', 'color' => '#2F54C9'],
            ['key' => 'employee_count', 'label' => 'Total Karyawan', 'icon' => 'users', 'color' => '#16A34A'],
            ['key' => 'net', 'label' => 'Gaji Bersih (Net)', 'icon' => 'wallet', 'color' => '#7C3AED'],
            ['key' => 'deduction', 'label' => 'Total Potongan', 'icon' => 'chart-pie', 'color' => '#DC2626'],
            ['key' => 'tax', 'label' => 'PPh 21', 'icon' => 'file-text', 'color' => '#D97706'],
            ['key' => 'bpjs', 'label' => 'BPJS', 'icon' => 'shield-check', 'color' => '#0D9488'],
        ])->map(function (array $kpi) use ($current, $previous): array {
            $value = (float) $current[$kpi['key']];
            $previousValue = (float) $previous[$kpi['key']];

            return [
                ...$kpi,
                'value' => $value,
                'previous_value' => $previousValue,
                'change_percent' => $this->percentageChange($value, $previousValue),
            ];
        })->all();
    }

    /**
     * @return array<int, array{key: string, label: string, count: int, color: string}>
     */
    private function dashboardStatuses(?PayrollRun $run, int $employeeCount, int $errorCount): array
    {
        $errors = $run === null ? 0 : min($employeeCount, $errorCount);
        $remaining = max(0, $employeeCount - $errors);

        return [
            ['key' => 'completed', 'label' => 'Selesai', 'count' => $run?->status === PayrollRun::STATUS_LOCKED ? $remaining : 0, 'color' => '#16A34A'],
            ['key' => 'pending', 'label' => 'Menunggu Review', 'count' => $run?->status === PayrollRun::STATUS_APPROVED ? $remaining : 0, 'color' => '#D97706'],
            ['key' => 'not_processed', 'label' => 'Belum Diproses', 'count' => $run !== null && ! in_array($run->status, [PayrollRun::STATUS_LOCKED, PayrollRun::STATUS_APPROVED], true) ? $remaining : 0, 'color' => '#94A3B8'],
            ['key' => 'error', 'label' => 'Error', 'count' => $errors, 'color' => '#DC2626'],
        ];
    }

    /**
     * Summarise payment readiness from the payroll lifecycle available here.
     * The application has no separate bank-payment table, so this is a
     * payroll-status view rather than a claim about an external transfer.
     *
     * @param  array{gross: float, deduction: float, tax: float, net: float, bpjs: float, other_deduction: float, employee_count: int, error_count: int}  $current
     * @return array<int, array{key: string, label: string, amount: float, count: int, percentage: float, color: string, icon: string}>
     */
    private function dashboardPaymentSummary(?PayrollRun $run, array $current): array
    {
        $completed = $run?->status === PayrollRun::STATUS_LOCKED;
        $readyCount = $completed ? max(0, $current['employee_count'] - $current['error_count']) : 0;
        $pendingCount = $completed ? 0 : max(0, $current['employee_count'] - $current['error_count']);
        $totalCount = max(1, $readyCount + $pendingCount);

        return [
            [
                'key' => 'successful',
                'label' => 'Pembayaran Berhasil',
                'amount' => $completed ? $current['net'] : 0.0,
                'count' => $readyCount,
                'percentage' => ($readyCount / $totalCount) * 100,
                'color' => '#16A34A',
                'icon' => 'shield-check',
            ],
            [
                'key' => 'pending',
                'label' => 'Menunggu Pembayaran',
                'amount' => $completed ? 0.0 : $current['net'],
                'count' => $pendingCount,
                'percentage' => ($pendingCount / $totalCount) * 100,
                'color' => '#DC2626',
                'icon' => 'circle-dollar-sign',
            ],
        ];
    }

    /**
     * There is no cost-centre table in this application. Department is the
     * available organisational dimension and keeps this chart fully real.
     *
     * @return array<int, array{code: string, label: string, value: float, employee_count: int}>
     */
    private function dashboardDepartments(?PayrollRun $run): array
    {
        if ($run === null) {
            return [];
        }

        return DB::table('payroll_run_items AS items')
            ->join('employees AS employees', 'employees.id', '=', 'items.employee_id')
            ->leftJoin('departments AS departments', 'departments.id', '=', 'employees.department_id')
            ->where('items.payroll_run_id', $run->id)
            ->groupBy('departments.id', 'departments.code', 'departments.name')
            ->orderByDesc(DB::raw('SUM(items.gross_salary)'))
            ->get([
                DB::raw("COALESCE(departments.code, '—') AS code"),
                DB::raw("COALESCE(departments.name, 'Tanpa Departemen') AS label"),
                DB::raw('SUM(items.gross_salary) AS value'),
                DB::raw('COUNT(items.id) AS employee_count'),
            ])
            ->map(fn (object $row): array => [
                'code' => (string) $row->code,
                'label' => (string) $row->label,
                'value' => (float) $row->value,
                'employee_count' => (int) $row->employee_count,
            ])
            ->all();
    }

    /**
     * @param  array{gross: float, deduction: float, tax: float, net: float, bpjs: float, other_deduction: float, employee_count: int, error_count: int}  $current
     * @param  array{gross: float, deduction: float, tax: float, net: float, bpjs: float, other_deduction: float, employee_count: int, error_count: int}  $previous
     */
    private function dashboardInsight(array $current, array $previous, ?PayrollPeriod $period): string
    {
        if ($period === null || $current['gross'] <= 0) {
            return 'Belum ada perhitungan payroll pada periode ini.';
        }

        if ($previous['gross'] <= 0) {
            $grossLabel = $this->rupiah($current['gross']);

            return "Payroll periode {$period->name} sudah memiliki total gross {$grossLabel}. Belum ada periode sebelumnya yang dapat dibandingkan.";
        }

        $change = $this->percentageChange($current['gross'], $previous['gross']);
        $direction = ($change ?? 0) >= 0 ? 'naik' : 'turun';

        return 'Total payroll periode '.$period->name.' '.$direction.' '
            .number_format(abs($change ?? 0), 1, ',', '.')
            .'% dibandingkan periode sebelumnya.';
    }

    private function percentageChange(float $current, float $previous): ?float
    {
        return $previous > 0 ? (($current - $previous) / $previous) * 100 : null;
    }

    /**
     * The setup steps, in the order the payroll documentation walks them, each
     * marked done from the tenant's own data. A new tenant sees where they are
     * and what is still missing before their first run — the checklist earns
     * its screen space only until every step is green, then disappears.
     *
     * @return list<array{key: string, label: string, done: bool, href: string|null, hint: string|null}>
     */
    private function setupChecklist(int $tenantId): array
    {
        $activeEmployees = Employee::forTenant($tenantId)->where('status', 'active')->count();

        $components = DB::table('payroll_components')
            ->where('tenant_id', $tenantId)
            ->whereNull('deleted_at')
            ->where('status', 'active')
            ->count();

        $linkedToMaster = Employee::forTenant($tenantId)
            ->where('status', 'active')
            ->whereNotNull('salary_master_id')
            ->count();

        $umr = DB::table('umr_rates')->where('tenant_id', $tenantId)->count();
        $grades = DB::table('salary_grades')->where('tenant_id', $tenantId)->count();

        $taxProfiles = DB::table('tax_profiles')
            ->where('tenant_id', $tenantId)
            ->whereNull('deleted_at')
            ->count();

        $paydayGroups = DB::table('paydays')->where('tenant_id', $tenantId)->where('is_active', true)->count();
        $paydayAssigned = Employee::forTenant($tenantId)
            ->where('status', 'active')
            ->whereNotNull('payday_id')
            ->count();

        $overtimeReady = DB::table('overtime_policies')->where('tenant_id', $tenantId)->exists()
            && DB::table('overtime_rates')->where('tenant_id', $tenantId)->exists();

        $hasRun = PayrollRun::forTenant($tenantId)->exists();

        return [
            [
                'key' => 'komponen',
                'label' => 'Master Komponen',
                'done' => $components > 0,
                'href' => '/avana/payroll/komponen',
                'hint' => $components > 0 ? $components.' komponen aktif' : 'Definisikan pendapatan & potongan',
            ],
            [
                'key' => 'master-gaji',
                'label' => 'Master Gaji',
                'done' => $linkedToMaster > 0,
                'href' => '/avana/payroll/master-gaji',
                'hint' => $linkedToMaster > 0
                    ? $linkedToMaster.' dari '.$activeEmployees.' karyawan tertaut'
                    : 'Belum ada karyawan tertaut template gaji',
            ],
            [
                'key' => 'umr',
                'label' => 'UMR',
                'done' => $umr > 0,
                'href' => '/avana/payroll/umr',
                'hint' => $umr > 0 ? $umr.' wilayah' : 'Isi UMR untuk validasi gaji',
            ],
            [
                'key' => 'struktur-upah',
                'label' => 'Struktur & Skala Upah',
                'done' => $grades > 0,
                'href' => '/avana/struktur-upah',
                'hint' => $grades > 0 ? $grades.' grade' : 'Buat rentang gaji per grade',
            ],
            [
                'key' => 'pajak',
                'label' => 'BPJS & Pajak',
                'done' => $taxProfiles >= $activeEmployees && $activeEmployees > 0,
                'href' => '/avana/payroll/konfigurasi',
                'hint' => $taxProfiles >= $activeEmployees && $activeEmployees > 0
                    ? 'Profil pajak lengkap'
                    : ($activeEmployees - $taxProfiles).' karyawan tanpa profil pajak — PPh21 memakai TK/0',
            ],
            [
                'key' => 'payday',
                'label' => 'Mapping Payday',
                'done' => $paydayGroups > 0 && $paydayAssigned > 0,
                'href' => '/avana/payroll/payday',
                'hint' => $paydayGroups > 0 && $paydayAssigned > 0
                    ? $paydayAssigned.' karyawan terpetakan'
                    : 'Buat kelompok payday & assign karyawan',
            ],
            [
                'key' => 'lembur',
                'label' => 'Setup Lembur',
                'done' => $overtimeReady,
                'href' => '/avana/payroll/lembur',
                'hint' => $overtimeReady ? 'Aturan & pengali siap' : 'Atur basis, pengali, dan batas jam',
            ],
            [
                'key' => 'run',
                'label' => 'Jalankan Payroll',
                'done' => $hasRun,
                'href' => null,
                'hint' => $hasRun ? 'Sudah pernah dihitung' : 'Klik Jalankan di halaman ini',
            ],
        ];
    }

    /**
     * Whether the shown run was computed before the tenant last touched any
     * payroll configuration — the tester's "I changed the salary but the table
     * still shows the old number" moment. The table is a stored result, not a
     * live view, so the page says so instead of leaving them to guess.
     */
    private function runIsStale(int $tenantId, ?PayrollRun $run): bool
    {
        return $this->staleReason($tenantId, $run) !== null;
    }

    /**
     * What changed since the run was computed, or null when nothing did.
     *
     * Used for the warning on screen AND as the gate on approve/lock: a run
     * computed on Monday, approved on Wednesday and locked on Friday pays what
     * Monday's data said, even if somebody raised a salary, corrected an
     * attendance, approved an incentive or filed a rapel in between. Finalising
     * stale figures is how an employee gets paid a number nobody can point at.
     */
    private function staleReason(int $tenantId, ?PayrollRun $run): ?string
    {
        if ($run === null || $run->status === PayrollRun::STATUS_LOCKED) {
            return null;
        }

        // An imported payroll is not derived from this data at all, so none of
        // it can make the upload out of date.
        if ($run->source === PayrollRun::SOURCE_IMPORT) {
            return null;
        }

        // The moment the run was calculated — not the items' updated_at, which a
        // recomputation producing identical figures never touches.
        $computedAt = $run->computed_at?->toDateTimeString()
            ?? PayrollRunItem::where('payroll_run_id', $run->id)->max('updated_at');

        if ($computedAt === null) {
            return null;
        }

        $period = $run->period ?? PayrollPeriod::find($run->payroll_period_id);

        foreach ($this->payrollInputChanges($tenantId, $period, $run) as $label => $changedAt) {
            if ($changedAt !== null && $changedAt > $computedAt) {
                return $label;
            }
        }

        return null;
    }

    /**
     * Every input the run was computed from, with the moment it last changed:
     * the tenant's configuration, and the transactions dated inside the period.
     *
     * @return array<string, string|null>
     */
    private function payrollInputChanges(int $tenantId, ?PayrollPeriod $period, ?PayrollRun $run = null): array
    {
        $changes = ['konfigurasi payroll (komponen, Master Gaji, gaji karyawan, lembur, denda, payday, BPJS)' => $this->latestConfigChangeAt($tenantId, $period)];

        $start = $period?->start_date?->toDateString();
        $end = $period?->end_date?->toDateString();

        if ($start === null || $end === null) {
            return $changes;
        }

        [$attendanceStart, $attendanceEnd] = $this->attendanceInputWindow($run, $start, $end);

        $between = fn (string $table, string $column) => DB::table($table)
            ->where('tenant_id', $tenantId)
            ->whereBetween($column, [$start, $end])
            ->max('updated_at');

        return $changes + [
            'data kehadiran di periode ini' => DB::table('attendances')
                ->where('tenant_id', $tenantId)
                ->whereBetween('date', [$attendanceStart, $attendanceEnd])
                ->max('updated_at'),
            'pengajuan lembur di periode ini' => $between('overtime_requests', 'date'),
            'koreksi gaji di periode ini' => $between('payroll_corrections', 'correction_date'),
            'rapel di periode ini' => $between('salary_rapels', 'posting_date'),
            'insentif periode ini' => DB::table('incentive_calculations')
                ->where('tenant_id', $tenantId)
                ->where('payroll_period_id', $period->id)
                ->max('updated_at'),
            'pinjaman/cicilan karyawan' => DB::table('loans')
                ->where('tenant_id', $tenantId)
                ->max('updated_at'),
        ];
    }

    /**
     * The widest attendance window frozen into this run's employee snapshots.
     *
     * A payday or Master Gaji cut-off may begin in the previous month, outside
     * the payroll period itself. A correction in that part of the window must
     * still make the run stale before it can be approved or locked.
     *
     * @return array{0: string, 1: string}
     */
    private function attendanceInputWindow(?PayrollRun $run, string $periodStart, string $periodEnd): array
    {
        $starts = [$periodStart];
        $ends = [$periodEnd];

        if ($run === null) {
            return [$periodStart, $periodEnd];
        }

        $items = PayrollRunItem::where('payroll_run_id', $run->id)->get(['calculation_snapshot']);

        foreach ($items as $item) {
            $snapshot = $item->calculation_snapshot ?? [];
            $cutOff = $snapshot['attendance_cut_off'] ?? [];
            $window = $snapshot['payday']['window'] ?? [];
            $start = $cutOff['start'] ?? $window[0] ?? null;
            $end = $cutOff['end'] ?? $window[1] ?? null;

            if (is_string($start) && $start !== '') {
                $starts[] = $start;
            }

            if (is_string($end) && $end !== '') {
                $ends[] = $end;
            }
        }

        return [min($starts), max($ends)];
    }

    /**
     * The most recent moment any payroll input this tenant edits was changed:
     * components and their values, salary templates and per-employee rows,
     * overtime policy/multipliers, late-fine tiers, payday groups and BPJS
     * enrolments.
     *
     * Salary rows are dated, so they are judged against the period rather than
     * counted wholesale: a raise that starts in October cannot change what an
     * August run pays, and warning about it told HR to recompute a period the
     * change never touches.
     */
    private function latestConfigChangeAt(int $tenantId, ?PayrollPeriod $period = null): ?string
    {
        $masterIds = DB::table('salary_masters')->where('tenant_id', $tenantId)->pluck('id');
        $start = $period?->start_date?->toDateString();
        $end = $period?->end_date?->toDateString();

        $stamps = [
            DB::table('payroll_components')->where('tenant_id', $tenantId)->max('updated_at'),
            DB::table('payroll_component_values')->where('tenant_id', $tenantId)->max('updated_at'),
            DB::table('salary_masters')->where('tenant_id', $tenantId)->max('updated_at'),
            $masterIds->isEmpty() ? null : DB::table('salary_master_components')->whereIn('salary_master_id', $masterIds)->max('updated_at'),
            DB::table('employee_salary_components')
                ->where('tenant_id', $tenantId)
                ->when($start !== null && $end !== null, fn ($query) => $query
                    ->where(fn ($from) => $from
                        ->whereNull('effective_start_date')
                        ->orWhereDate('effective_start_date', '<=', $end))
                    ->where(fn ($to) => $to
                        ->whereNull('effective_end_date')
                        ->orWhereDate('effective_end_date', '>=', $start)))
                ->max('updated_at'),
            DB::table('overtime_policies')->where('tenant_id', $tenantId)->max('updated_at'),
            DB::table('overtime_rates')->where('tenant_id', $tenantId)->max('updated_at'),
            DB::table('overtime_salary_bands')->where('tenant_id', $tenantId)->max('updated_at'),
            DB::table('attendance_penalty_rules')->where('tenant_id', $tenantId)->max('updated_at'),
            DB::table('absence_penalty_rules')->where('tenant_id', $tenantId)->max('updated_at'),
            DB::table('paydays')->where('tenant_id', $tenantId)->max('updated_at'),
            DB::table('employee_bpjs_profiles')->where('tenant_id', $tenantId)->max('updated_at'),
        ];

        return collect($stamps)->filter()->max();
    }

    /**
     * Create or refresh the payroll run for the current draft period and
     * recompute every active employee's run item.
     */
    public function run(Request $request): RedirectResponse
    {
        $this->authorize('create', PayrollPeriod::class);

        $tenantId = $request->user()->tenant_id;

        // The run-confirmation popup lets HR verify/adjust the pay date before
        // executing, since it drives the bank disbursement (BPR manual 1.3.1).
        $data = $request->validate([
            'pay_date' => ['nullable', 'date'],
            'payroll_period_id' => ['nullable', 'integer', Rule::exists('payroll_periods', 'id')->where('tenant_id', $tenantId)],
        ]);

        $actorId = (int) $request->user()->id;

        [$run, $employeeIds, $queued] = DB::transaction(function () use ($tenantId, $data, $request, $actorId): array {
            $period = $this->targetPeriodFor($request, $tenantId, true);

            abort_if($period === null, 404);

            if ($period->status === 'locked') {
                throw ValidationException::withMessages([
                    'payroll' => 'Periode terkunci, tidak bisa dihitung ulang.',
                ]);
            }

            if (! empty($data['pay_date']) && $data['pay_date'] !== $period->pay_date?->toDateString()) {
                $period->update(['pay_date' => $data['pay_date']]);
            }

            // Only the revision still in play is recomputed. After an unlock the
            // finalised run is closed off, so this opens the next revision
            // instead of writing over what the payslips already said.
            $run = PayrollRun::forTenant($tenantId)
                ->where('payroll_period_id', $period->id)
                ->whereNull('branch_id')
                ->current()
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first() ?? new PayrollRun([
                    'tenant_id' => $tenantId,
                    'payroll_period_id' => $period->id,
                    'branch_id' => null,
                    'revision' => 1 + (int) PayrollRun::forTenant($tenantId)
                        ->where('payroll_period_id', $period->id)
                        ->max('revision'),
                ]);
            // Recomputing over an uploaded payroll would silently replace the
            // tenant's own figures with the engine's. Both are legitimate, but
            // swapping one for the other is a decision, not a side effect.
            if ($run->exists && $run->source === PayrollRun::SOURCE_IMPORT && $run->items()->exists()) {
                throw ValidationException::withMessages([
                    'payroll' => 'Periode ini memakai payroll hasil impor. Menghitung ulang akan menimpanya — kosongkan hasil impor lebih dulu bila memang ingin dihitung sistem.',
                ]);
            }

            $this->refuseWhileCalculating($run);

            // "Calculating" until the figures are all written: a run that dies
            // half-way must not look finished, and nothing may approve it.
            $run->fill([
                'status' => PayrollRun::STATUS_CALCULATING,
                'progress_total' => null,
                'progress_done' => null,
                'calculation_started_at' => now(),
                'failure_message' => null,
                'computed_at' => now(),
                'source' => PayrollRun::SOURCE_ENGINE,
                'reconciliation' => null,
                'run_by' => $request->user()->id,
                'approved_by' => null,
                'approved_at' => null,
                'approval_note' => null,
                'rejected_by' => null,
                'rejected_at' => null,
                'rejection_note' => null,
            ])->save();

            $employees = $this->payableEmployees($tenantId, $period);

            // A PTKP status nobody mapped to a TER category cannot be taxed on
            // a guess: the whole run stops until the configuration is fixed,
            // rather than withholding these employees at Kategori A.
            $this->assertPtkpMapped($employees, $tenantId, $period);

            if ($employees->isEmpty() && $this->periodCycle($period) !== Payday::CYCLE_MONTHLY) {
                throw ValidationException::withMessages([
                    'payroll' => 'Belum ada karyawan yang digaji '.strtolower(Payday::CYCLE_LABELS[$this->periodCycle($period)] ?? $period->cycle)
                        .'. Atur siklus kelompoknya di Payroll → Mapping Payday, lalu masukkan karyawannya ke kelompok itu.',
                ]);
            }

            $employeeIds = $employees->pluck('id')->all();
            $run->items()->whereNotIn('employee_id', $employeeIds)->delete();

            // A large payroll is computed by a queued job, so the request does
            // not time out half-way through a thousand payslips. A small one
            // stays here and shows its figures at once.
            if (count($employeeIds) > (int) config('payroll.queue_threshold', 150)) {
                $run->update(['progress_total' => count($employeeIds), 'progress_done' => 0]);

                return [$run, $employeeIds, true];
            }

            $this->computeRun($run, $period, $employeeIds, $actorId);

            return [$run, $employeeIds, false];
        });

        if ($queued) {
            RunPayrollJob::dispatch($run->id, $employeeIds, $actorId);

            return back()->with('success', sprintf(
                'Payroll %d karyawan sedang dihitung di latar belakang. Halaman ini memperbarui progresnya sendiri.',
                count($employeeIds),
            ));
        }

        return back()->with('success', 'Payroll dihitung');
    }

    /**
     * Work a prepared run's employees through the salary engine and total it.
     *
     * Called inside the request for a small payroll and by {@see RunPayrollJob}
     * for a large one. Each chunk of employees commits on its own and records
     * its progress, so a job that dies leaves behind a run marked failed with
     * the payslips it had reached, never one that looks finished.
     *
     * @param  list<int>  $employeeIds
     */
    public function computeRun(PayrollRun $run, PayrollPeriod $period, array $employeeIds, int $actorId): void
    {
        $tenantId = (int) $run->tenant_id;

        // Rule-based incentives flagged "hitung otomatis saat payroll" (a
        // meal allowance tiered by on-time days) are worked out first, over
        // the same attendance the payslips are about to read.
        $this->incentiveCalculator->calculateForPayroll($tenantId, $period, $employeeIds, $actorId);

        $done = 0;

        foreach (array_chunk($employeeIds, self::RUN_CHUNK) as $chunk) {
            DB::transaction(function () use ($run, $period, $tenantId, $chunk): void {
                $employees = Employee::forTenant($tenantId)->whereIn('id', $chunk)->get();

                foreach ($employees as $employee) {
                    $this->writeRunItem($run, $employee, $period, $tenantId);
                }
            });

            $done += count($chunk);

            // Straight to the table: progress is bookkeeping, not a change
            // anybody needs an audit row for, once per chunk.
            PayrollRun::whereKey($run->id)->update(['progress_done' => $done]);
        }

        $this->refreshRunTotals($run->refresh(), $actorId);
    }

    /**
     * Refuse to start anything on a run a job is still computing.
     */
    private function refuseWhileCalculating(PayrollRun $run): void
    {
        if ($run->exists && $run->isCalculating()) {
            throw ValidationException::withMessages([
                'payroll' => sprintf(
                    'Payroll periode ini sedang dihitung (%d dari %d karyawan). Tunggu sampai selesai.',
                    (int) $run->progress_done,
                    (int) $run->progress_total,
                ),
            ]);
        }
    }

    /**
     * Recompute a handful of named employees inside the run that already
     * exists, instead of the whole period.
     *
     * A payroll of a thousand people where four figures are wrong does not need
     * the other 996 recomputed: their input has not changed, so the engine
     * would write back the same numbers after several minutes of work — long
     * enough to risk a request timeout on the way. This touches only the rows
     * asked for, then re-adds the run totals from every stored row so the
     * header still matches the sum of its parts.
     *
     * The run drops back to "calculated" and loses its approval, exactly as a
     * full recalculation does: the figures somebody signed off are no longer
     * the figures on file.
     */
    public function recalculate(Request $request): RedirectResponse
    {
        $this->authorize('create', PayrollPeriod::class);

        $tenantId = $request->user()->tenant_id;

        $data = $request->validate([
            'payroll_period_id' => ['nullable', 'integer', Rule::exists('payroll_periods', 'id')->where('tenant_id', $tenantId)],
            'employee_ids' => ['required', 'array', 'min:1', 'max:200'],
            'employee_ids.*' => ['integer', Rule::exists('employees', 'id')->where('tenant_id', $tenantId)],
        ], [
            'employee_ids.required' => 'Pilih dulu karyawan yang mau dihitung ulang.',
            'employee_ids.max' => 'Maksimal 200 karyawan sekali jalan — untuk lebih dari itu, hitung ulang seluruh periode.',
        ]);

        $count = DB::transaction(function () use ($tenantId, $data, $request): int {
            $period = $this->targetPeriodFor($request, $tenantId, true);

            abort_if($period === null, 404);

            if ($period->status === 'locked') {
                throw ValidationException::withMessages([
                    'payroll' => 'Periode terkunci, tidak bisa dihitung ulang. Pakai Koreksi Gaji untuk memperbaiki karyawan tertentu.',
                ]);
            }

            $run = PayrollRun::forTenant($tenantId)
                ->where('payroll_period_id', $period->id)
                ->whereNull('branch_id')
                ->current()
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();

            if ($run === null) {
                throw ValidationException::withMessages([
                    'payroll' => 'Periode ini belum pernah dihitung. Jalankan proses gaji lebih dulu.',
                ]);
            }

            if ($run->source === PayrollRun::SOURCE_IMPORT && $run->items()->exists()) {
                throw ValidationException::withMessages([
                    'payroll' => 'Periode ini memakai payroll hasil impor — menghitung ulang akan menimpa angka yang diunggah.',
                ]);
            }

            $this->refuseWhileCalculating($run);

            // Only people this period is allowed to pay, so a targeted rerun
            // cannot slip in somebody who joined after it closed or left before
            // it opened.
            $employees = $this->payableEmployees($tenantId, $period)
                ->whereIn('id', $data['employee_ids'])
                ->values();

            if ($employees->isEmpty()) {
                throw ValidationException::withMessages([
                    'employee_ids' => 'Karyawan yang dipilih tidak termasuk dalam periode ini.',
                ]);
            }

            $this->assertPtkpMapped($employees, $tenantId, $period);

            $this->incentiveCalculator->calculateForPayroll($tenantId, $period, $employees->pluck('id')->all(), (int) $request->user()->id);

            foreach ($employees as $employee) {
                $this->writeRunItem($run, $employee, $period, $tenantId);
            }

            $this->refreshRunTotals($run, $request->user()->id);

            return $employees->count();
        });

        return back()->with('success', "Payroll {$count} karyawan dihitung ulang");
    }

    /**
     * Compute one employee and store the run item, returning what was computed.
     *
     * @return array<string, mixed>
     */
    private function writeRunItem(PayrollRun $run, Employee $employee, PayrollPeriod $period, int $tenantId): array
    {
        $pay = $this->computeEmployeePay($employee, $period, $tenantId);

        PayrollRunItem::updateOrCreate(
            ['payroll_run_id' => $run->id, 'employee_id' => $employee->id],
            [
                'tenant_id' => $tenantId,
                'payroll_period_id' => $period->id,
                'gross_salary' => $pay['gross'],
                'taxable_gross' => $pay['taxable_gross'],
                'tax_deductible_premium' => $pay['tax_deductible_premium'],
                'total_allowance' => max(0.0, $pay['gross'] - $pay['basic']),
                'total_deduction' => $pay['deduction'],
                'bpjs_employee_total' => $pay['bpjs_employee'],
                'bpjs_company_total' => $pay['bpjs_company'],
                'pph21_total' => $pay['pph21'],
                'net_salary' => $pay['net'],
                'calculation_snapshot' => [
                    'earnings' => $pay['earnings'],
                    'deductions' => $pay['deductions'],
                    'present_days' => $pay['present_days'],
                    'absence' => $pay['absence'],
                    'absence_fine' => $pay['absence_fine'],
                    'absent_day_cuts' => $pay['absent_day_cuts'],
                    'on_time_days' => $pay['on_time_days'],
                    'on_time_allowances' => $pay['on_time_allowances'],
                    'cycle_share' => $pay['cycle_share'],
                    'attendance_cut_off' => $pay['attendance_cut_off'],
                    'overtime_hours' => $pay['overtime_hours'],
                    'overtime' => $pay['overtime_snapshot'],
                    'overtime_records' => $pay['overtime_records'],
                    'incentives' => $pay['incentives'],
                    'payday' => $pay['payday_snapshot'],
                    'salary_sources' => $pay['salary_sources'],
                    'salary_master_id' => $pay['salary_master_id'],
                    'proration_factor' => $pay['proration_factor'],
                    'loan_ids' => $pay['loan_ids'],
                    'uncollected_deductions' => $pay['uncollected_deductions'],
                    'gross' => $pay['gross'],
                    'deduction' => $pay['deduction'],
                    'bpjs' => $pay['bpjs_snapshot'],
                    'tax' => $pay['tax_snapshot'],
                    'net' => $pay['net'],
                ],
                'status' => 'calculated',
                'released_at' => $this->releaseDateFor($pay['payday_snapshot']['pay_date'] ?? null, $period),
            ],
        );

        return $pay;
    }

    /**
     * When this payslip may be read by the employee: H-1 before the pay date.
     *
     * The employee's Mapping Payday group answers first — two groups in one
     * period are paid on different days, so the period's single pay date cannot
     * speak for both. Null when neither states a pay date, which releases the
     * slip as soon as the run is locked.
     */
    private function releaseDateFor(?string $paydayDate, PayrollPeriod $period): ?string
    {
        return PayrollRunItem::releaseDateFrom($paydayDate ?? $period->pay_date?->toDateString());
    }

    /**
     * Re-add the run header from the rows it holds, and send it back to
     * "calculated" — an approval covers figures, and the figures moved.
     */
    private function refreshRunTotals(PayrollRun $run, int $runBy): void
    {
        $totals = $run->items()
            ->selectRaw('COALESCE(SUM(gross_salary), 0) AS gross')
            ->selectRaw('COALESCE(SUM(total_deduction), 0) AS deduction')
            ->selectRaw('COALESCE(SUM(pph21_total), 0) AS tax')
            ->selectRaw('COALESCE(SUM(net_salary), 0) AS net')
            ->selectRaw('COUNT(*) AS employee_count')
            ->first();

        $run->update([
            'total_gross' => (float) $totals->gross,
            'total_deduction' => (float) $totals->deduction,
            'total_tax' => (float) $totals->tax,
            'total_net' => (float) $totals->net,
            'employee_count' => (int) $totals->employee_count,
            'status' => 'calculated',
            'computed_at' => now(),
            'run_by' => $runBy,
            'approved_by' => null,
            'approved_at' => null,
            'approval_note' => null,
            'rejected_by' => null,
            'rejected_at' => null,
            'rejection_note' => null,
        ]);
    }

    /**
     * Stop the run when any employee's PTKP status is missing from the tax
     * profile, or is not covered by the TER category mapping in force.
     *
     * Both cases used to resolve to Kategori A — the wrong tax, charged
     * quietly, for as many months as it took somebody to notice. A payroll that
     * refuses to run names exactly whose configuration to fix.
     *
     * @param  Collection<int, Employee>  $employees
     *
     * @throws ValidationException
     */
    private function assertPtkpMapped(iterable $employees, int $tenantId, PayrollPeriod $period): void
    {
        $on = ($period->end_date ?? now())->toDateString();

        $statuses = TaxProfile::where('tenant_id', $tenantId)
            ->pluck('ptkp_status', 'employee_id');

        $unmapped = [];

        foreach ($employees as $employee) {
            // Only the subjects whose tax actually depends on PTKP — a peserta
            // kegiatan or bukan pegawai is taxed without one.
            if (! Pph21Calculator::needsAnnualReconciliation($this->taxSubjectOf($employee, $tenantId))) {
                continue;
            }

            // Nothing is withheld for an exempt employee, so a missing PTKP
            // status changes no figure and should not stall the run.
            if ($this->isPph21Exempt($employee, $tenantId)) {
                continue;
            }

            if (! Pph21Ter::hasCategory($statuses[$employee->id] ?? null, $on)) {
                $unmapped[] = (string) $employee->full_name;
            }
        }

        if ($unmapped === []) {
            return;
        }

        throw ValidationException::withMessages([
            'payroll' => count($unmapped).' karyawan punya status PTKP yang kosong atau tidak ada di mapping Kategori TER, '
                .'jadi payroll dihentikan: '
                .implode(', ', array_slice($unmapped, 0, 5))
                .(count($unmapped) > 5 ? ', …' : '')
                .'. Lengkapi di Konfigurasi Payroll → Profil Pajak, atau tambahkan statusnya di Tarif TER PPh 21.',
        ]);
    }

    /**
     * Render the standalone "create payroll period" page.
     */
    public function createPeriod(): Response
    {
        $this->authorize('create', PayrollPeriod::class);

        return Inertia::render('avana/payroll/period-create');
    }

    /**
     * Create a new draft payroll period for a given cycle and date range.
     * Weekly/biweekly periods reuse the same engine — pay components keyed on
     * present-days/overtime are counted within the period's date window.
     */
    public function storePeriod(Request $request): RedirectResponse
    {
        $this->authorize('create', PayrollPeriod::class);

        $tenantId = $request->user()->tenant_id;

        // `after`, not `after_or_equal`: a tester once made a one-day "monthly"
        // period (25-08 s.d. 25-08) and every prorated salary collapsed to 1/25
        // of itself. A period is a range by definition.
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'cycle' => ['required', Rule::in(self::CYCLES)],
            'start_date' => ['required', 'date'],
            'end_date' => ['required', 'date', 'after:start_date'],
            'pay_date' => ['nullable', 'date'],
        ], [
            'end_date.after' => 'Periode tidak boleh satu hari — tanggal selesai harus setelah tanggal mulai. Gaji bulanan yang diprorata akan terpotong mengikuti panjang periode.',
        ]);

        // Two periods covering the same day would each pick up the attendance,
        // overtime, corrections and rapel dated in the overlap — the same work
        // paid twice, in two different payslips.
        //
        // THR is exempt: it reads none of those, and its period deliberately
        // spans the whole year. Counting it here made a tenant that had once
        // generated THR unable to create any regular period at all.
        // Periods of different cycles may share days: each pays a different
        // set of employees (by their payday group), so nobody is paid twice.
        $overlapping = PayrollPeriod::forTenant($tenantId)
            ->regular()
            ->where('cycle', $data['cycle'])
            ->whereNotNull('start_date')
            ->whereNotNull('end_date')
            ->whereDate('start_date', '<=', $data['end_date'])
            ->whereDate('end_date', '>=', $data['start_date'])
            ->first();

        if ($overlapping !== null) {
            throw ValidationException::withMessages([
                'start_date' => 'Rentang ini beririsan dengan periode '
                    .($overlapping->name ?? $overlapping->code)
                    .' ('.$overlapping->start_date->format('d M Y').'–'.$overlapping->end_date->format('d M Y').'). '
                    .'Satu hari kerja hanya boleh masuk satu periode payroll per siklus.',
            ]);
        }

        $salaryChangeInsidePeriod = EmployeeSalaryComponent::forTenant($tenantId)
            ->where(fn ($query) => $query->whereNull('status')->orWhereIn('status', ['active', 'pending_approval']))
            ->whereDate('effective_start_date', '>', $data['start_date'])
            ->whereDate('effective_start_date', '<=', $data['end_date'])
            ->exists();

        if ($salaryChangeInsidePeriod) {
            throw ValidationException::withMessages([
                'start_date' => 'Rentang periode membelah perubahan gaji yang sudah dijadwalkan. Sesuaikan awal/akhir periode agar perubahan gaji jatuh tepat pada awal periode.',
            ]);
        }

        PayrollPeriod::create([
            'tenant_id' => $tenantId,
            'code' => $this->generatePeriodCode($tenantId, $data['cycle'], $data['start_date']),
            'name' => $data['name'],
            'cycle' => $data['cycle'],
            'start_date' => $data['start_date'],
            'end_date' => $data['end_date'],
            'pay_date' => $data['pay_date'] ?? null,
            'status' => 'draft',
        ]);

        return back()->with('success', 'Periode payroll dibuat');
    }

    /**
     * Update a draft (or still-calculated) payroll period's name, cycle and
     * date range. Refused once its latest run is approved/locked — the figures
     * are already committed — and for THR periods, which the generator owns.
     * The code is regenerated when the cycle or start date moves, since the
     * code encodes both.
     */
    public function updatePeriod(Request $request, PayrollPeriod $payrollPeriod): RedirectResponse
    {
        $this->authorize('update', $payrollPeriod);

        abort_if($payrollPeriod->tenant_id !== $request->user()->tenant_id, 404);

        if ($payrollPeriod->type === PayrollPeriod::TYPE_THR) {
            throw ValidationException::withMessages([
                'payroll' => 'Periode THR tidak dapat diedit — hapus lalu buat ulang lewat Generate THR.',
            ]);
        }

        $latestRun = $payrollPeriod->runs()->orderByDesc('id')->first();

        if ($latestRun !== null && in_array($latestRun->status, ['approved', 'locked', 'paid'], true)) {
            throw ValidationException::withMessages([
                'payroll' => 'Periode sudah disetujui atau dikunci — tidak bisa diubah lagi.',
            ]);
        }

        // `after`, not `after_or_equal`: same rule as storePeriod — a one-day
        // period collapses every prorated salary to 1/25 of itself.
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'cycle' => ['required', Rule::in(self::CYCLES)],
            'start_date' => ['required', 'date'],
            'end_date' => ['required', 'date', 'after:start_date'],
            'pay_date' => ['nullable', 'date'],
        ], [
            'end_date.after' => 'Periode tidak boleh satu hari — tanggal selesai harus setelah tanggal mulai. Gaji bulanan yang diprorata akan terpotong mengikuti panjang periode.',
        ]);

        // Same double-pay guard as storePeriod, minus the period being edited:
        // its own days must not count as an overlap against itself. The check
        // runs against the NEW cycle — moving a period to another cycle moves
        // it into that cycle's overlap territory.
        $overlapping = PayrollPeriod::forTenant($request->user()->tenant_id)
            ->regular()
            ->where('cycle', $data['cycle'])
            ->where('id', '!=', $payrollPeriod->id)
            ->whereNotNull('start_date')
            ->whereNotNull('end_date')
            ->whereDate('start_date', '<=', $data['end_date'])
            ->whereDate('end_date', '>=', $data['start_date'])
            ->first();

        if ($overlapping !== null) {
            throw ValidationException::withMessages([
                'start_date' => 'Rentang ini beririsan dengan periode '
                    .($overlapping->name ?? $overlapping->code)
                    .' ('.$overlapping->start_date->format('d M Y').'–'.$overlapping->end_date->format('d M Y').'). '
                    .'Satu hari kerja hanya boleh masuk satu periode payroll per siklus.',
            ]);
        }

        $salaryChangeInsidePeriod = EmployeeSalaryComponent::forTenant($request->user()->tenant_id)
            ->where(fn ($query) => $query->whereNull('status')->orWhereIn('status', ['active', 'pending_approval']))
            ->whereDate('effective_start_date', '>', $data['start_date'])
            ->whereDate('effective_start_date', '<=', $data['end_date'])
            ->exists();

        if ($salaryChangeInsidePeriod) {
            throw ValidationException::withMessages([
                'start_date' => 'Rentang periode membelah perubahan gaji yang sudah dijadwalkan. Sesuaikan awal/akhir periode agar perubahan gaji jatuh tepat pada awal periode.',
            ]);
        }

        // The code encodes cycle + start date, so it follows when either
        // changes; the period itself is excluded from the uniqueness check.
        $code = $payrollPeriod->code;

        if ($data['cycle'] !== $payrollPeriod->cycle
            || $data['start_date'] !== $payrollPeriod->start_date->toDateString()) {
            $code = $this->generatePeriodCode(
                $request->user()->tenant_id,
                $data['cycle'],
                $data['start_date'],
                $payrollPeriod->id,
            );
        }

        $payrollPeriod->update([
            'code' => $code,
            'name' => $data['name'],
            'cycle' => $data['cycle'],
            'start_date' => $data['start_date'],
            'end_date' => $data['end_date'],
            'pay_date' => $data['pay_date'] ?? null,
        ]);

        return back()
            ->with('success', 'Periode payroll diperbarui')
            ->with('warning', $latestRun !== null
                ? 'Rentang/tanggal berubah setelah perhitungan terakhir — jalankan ulang payroll agar angka mengikuti periode baru.'
                : null);
    }

    /**
     * Build a unique per-tenant period code from its cycle and start date.
     * Pass `$excludeId` when editing so the period's own existing code does
     * not count as a collision against its regenerated one.
     */
    private function generatePeriodCode(int $tenantId, string $cycle, string $start, ?int $excludeId = null): string
    {
        $prefix = ['monthly' => 'MN', 'weekly' => 'WK', 'biweekly' => 'BW'][$cycle] ?? 'PR';
        $base = $prefix.'-'.Carbon::parse($start)->format('Ymd');

        $code = $base;
        $suffix = 1;

        while (PayrollPeriod::forTenant($tenantId)
            ->when($excludeId !== null, fn ($query) => $query->where('id', '!=', $excludeId))
            ->where('code', $code)
            ->exists()) {
            $code = $base.'-'.(++$suffix);
        }

        return $code;
    }

    /**
     * Generate a prorated THR (religious holiday allowance) run.
     *
     * THR per employee = monthly base x min(1, monthsWorked / 12). Employees
     * with at least a full year of tenure receive a whole month's base; newer
     * hires receive a proportionally smaller amount.
     */
    public function thr(Request $request): RedirectResponse
    {
        $this->authorize('create', PayrollPeriod::class);

        $tenantId = $request->user()->tenant_id;
        $asOf = now()->startOfDay();

        // Compute every employee's monthly bruto against the latest regular
        // (non-THR) period; fall back to the THR period when none exists.
        $basePeriod = PayrollPeriod::forTenant($tenantId)
            ->regular()
            ->orderByDesc('start_date')
            ->first();

        $year = (int) $asOf->year;

        [$totalThr, $totalThrTax] = DB::transaction(function () use ($tenantId, $year, $asOf, $basePeriod, $request): array {
            DB::table('tenants')->where('id', $tenantId)->lockForUpdate()->first();

            $period = PayrollPeriod::firstOrCreate(
                ['tenant_id' => $tenantId, 'code' => 'THR-'.$year],
                [
                    'name' => 'THR '.$year,
                    'type' => PayrollPeriod::TYPE_THR,
                    'start_date' => $year.'-01-01',
                    'end_date' => $year.'-12-31',
                    'pay_date' => $asOf->toDateString(),
                    'status' => 'draft',
                ],
            );
            $period = PayrollPeriod::forTenant($tenantId)
                ->whereKey($period->id)
                ->lockForUpdate()
                ->firstOrFail();

            $run = PayrollRun::forTenant($tenantId)
                ->where('payroll_period_id', $period->id)
                ->whereNull('branch_id')
                ->lockForUpdate()
                ->first();

            if ($period->status === 'locked' || $run?->status === 'locked') {
                throw ValidationException::withMessages([
                    'payroll' => 'THR sudah dikunci dan tidak dapat dihitung ulang.',
                ]);
            }

            $period->update([
                'name' => 'THR '.$year,
                'start_date' => $year.'-01-01',
                'end_date' => $year.'-12-31',
                'pay_date' => $asOf->toDateString(),
                'status' => 'draft',
            ]);

            $run ??= new PayrollRun([
                'tenant_id' => $tenantId,
                'payroll_period_id' => $period->id,
                'branch_id' => null,
            ]);
            $run->fill([
                'status' => 'calculated',
                'run_by' => $request->user()->id,
                'approved_by' => null,
                'approved_at' => null,
                'approval_note' => null,
            ])->save();

            $employees = Employee::forTenant($tenantId)
                ->where(function ($query) use ($asOf): void {
                    $query->where('status', 'active')
                        ->orWhere(fn ($sub) => $sub
                            ->whereNotNull('resign_date')
                            ->where('resign_date', '>=', $asOf->copy()->subDays(30)->toDateString()));
                })
                ->get();

            $this->assertPtkpMapped($employees, $tenantId, $period);

            $run->items()->whereNotIn('employee_id', $employees->pluck('id'))->delete();

            $totalThr = 0.0;
            $totalThrTax = 0.0;

            foreach ($employees as $employee) {
                $monthsWorked = $employee->join_date !== null
                    ? (int) floor(abs($employee->join_date->diffInMonths($asOf)))
                    : 12;
                $base = $this->monthlyBaseWage($employee, $tenantId, $asOf);
                $pay = $this->computeEmployeePay($employee, $basePeriod ?? $period, $tenantId);

                if ($base <= 0) {
                    $base = $pay['basic'] > 0 ? $pay['basic'] : $pay['gross'];
                }

                $factor = $monthsWorked >= 1 ? min(1.0, $monthsWorked / 12) : 0.0;
                $thr = round($base * $factor);
                $tax = $this->computeThrPph21($employee, $tenantId, (float) $thr, (float) $pay['taxable_gross'], $period);

                PayrollRunItem::updateOrCreate(
                    ['payroll_run_id' => $run->id, 'employee_id' => $employee->id],
                    [
                        'tenant_id' => $tenantId,
                        'payroll_period_id' => $period->id,
                        'gross_salary' => $thr,
                        'taxable_gross' => $thr,
                        'tax_deductible_premium' => 0,
                        'total_allowance' => $thr,
                        'total_deduction' => $tax['amount'],
                        'bpjs_employee_total' => 0,
                        'bpjs_company_total' => 0,
                        'pph21_total' => $tax['amount'],
                        'net_salary' => $thr - $tax['amount'],
                        'calculation_snapshot' => [
                            'months_worked' => $monthsWorked,
                            'base' => $base,
                            'factor' => $factor,
                            'thr' => $thr,
                            'formula' => 'THR = base x min(1, months_worked / 12)',
                            'tax' => $tax['snapshot'],
                        ],
                        'status' => 'calculated',
                        'released_at' => $this->releaseDateFor(null, $period),
                    ],
                );

                $totalThr += $thr;
                $totalThrTax += $tax['amount'];
            }

            $run->update([
                'total_gross' => $totalThr,
                'total_deduction' => $totalThrTax,
                'total_tax' => $totalThrTax,
                'total_net' => $totalThr - $totalThrTax,
                'employee_count' => $employees->count(),
                'status' => 'calculated',
            ]);

            return [$totalThr, $totalThrTax];
        });

        return back()->with('success', 'THR dihitung — total '.$this->rupiah($totalThr)
            .($totalThrTax > 0 ? ', PPh 21 '.$this->rupiah($totalThrTax) : ''));
    }

    /**
     * Supported bank transfer file layouts. Each entry defines the CSV header
     * and the ordered columns produced per employee. `generic` is the default.
     *
     * @var array<string, array{header: list<string>}>
     */
    private const BANK_FORMATS = [
        'generic' => ['header' => ['Nama', 'Bank', 'No Rekening', 'Atas Nama', 'Net']],
        'bca' => ['header' => ['No Rekening Tujuan', 'Nama Penerima', 'Jumlah', 'Berita']],
        'mandiri' => ['header' => ['No Rekening', 'Nama Penerima', 'Jumlah', 'Keterangan']],
        'bni' => ['header' => ['No Rekening', 'Nama', 'Nominal', 'Keterangan']],
        'bri' => ['header' => ['No Rekening', 'Nama', 'Nominal', 'Keterangan']],
    ];

    /**
     * Export the bank transfer file (net pay per employee) for the latest run,
     * in a selectable per-bank column layout (?bank=bca|mandiri|bni|bri).
     */
    public function transferFile(Request $request): StreamedResponse|BinaryFileResponse|RedirectResponse
    {
        $this->authorize('export', PayrollPeriod::class);

        $tenantId = $request->user()->tenant_id;

        $format = $request->query('bank', 'generic');
        $format = isset(self::BANK_FORMATS[$format]) ? $format : 'generic';
        $header = self::BANK_FORMATS[$format]['header'];

        // An explicit period id disburses that run (e.g. a THR period, which the
        // default latest-regular resolver excludes); otherwise the latest regular
        // run is used.
        $periodId = $request->query('payroll_period_id');

        $run = PayrollRun::forTenant($tenantId)
            ->when(
                $periodId !== null && $periodId !== '',
                fn ($query) => $query->where('payroll_period_id', (int) $periodId),
                fn ($query) => $query->whereHas('period', fn ($q) => $q->regular()),
            )
            ->orderByDesc('id')
            ->with(['period', 'items.employee.bankAccounts'])
            ->first();

        abort_if($run === null, 404);

        // Disbursement is only allowed on finalized (locked) figures.
        if ($run->status !== 'locked') {
            return back()->withErrors(['payroll' => 'Kunci periode terlebih dahulu sebelum membuat file transfer bank.']);
        }

        $periodCode = $run->period?->code ?? 'run-'.$run->id;
        $note = ($run->period?->isThr() === true ? 'THR ' : 'Gaji ').($run->period?->name ?? $periodCode);

        // The generic layout is the sheet finance reads and forwards, so it goes
        // out as a proper document. The per-bank layouts stay bare CSV: an
        // upload form rejects a file carrying a letterhead.
        if ($format === 'generic') {
            return $this->transferWorkbook($request, $run, $periodCode, $note);
        }

        $filename = 'transfer-'.$format.'-'.$periodCode.'-'.now()->format('Y-m-d').'.csv';

        return response()->streamDownload(function () use ($run, $format, $header, $note): void {
            $out = fopen('php://output', 'w');
            fputcsv($out, $header);

            foreach ($run->items as $item) {
                $employee = $item->employee;
                $bank = $employee?->bankAccounts->firstWhere('is_primary', true)
                    ?? $employee?->bankAccounts->first();

                $name = $bank?->account_holder ?? $employee?->full_name ?? '-';
                $account = $bank?->account_number ?? '-';
                $net = (int) round((float) $item->net_salary);

                $row = match ($format) {
                    'bca' => [$account, $name, $net, $note],
                    'mandiri', 'bni', 'bri' => [$account, $name, $net, $note],
                    default => [
                        $employee?->full_name ?? '-',
                        $bank?->bank_name ?? '-',
                        $account,
                        $name,
                        $net,
                    ],
                };

                fputcsv($out, $row);
            }

            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv']);
    }

    /**
     * The disbursement list as a finished document: the company's letterhead,
     * the period being paid, one row per employee and a total, with the amounts
     * written as rupiah.
     */
    private function transferWorkbook(Request $request, PayrollRun $run, string $periodCode, string $note): BinaryFileResponse
    {
        $company = Company::forTenant($request->user()->tenant_id)->first();
        $tenant = $request->user()->tenant;

        $logo = $company?->logo_path;
        $logoFile = $logo !== null && Storage::disk('public')->exists($logo)
            ? Storage::disk('public')->path($logo)
            : null;

        $rows = [];

        foreach ($run->items as $item) {
            $employee = $item->employee;
            $bank = $employee?->primaryBankAccount();

            $rows[] = [
                'name' => $employee?->full_name ?? '-',
                'bank' => $bank?->bank_name ?? '-',
                'account' => $bank?->account_number ?? '-',
                'holder' => $bank?->account_holder ?? $employee?->full_name ?? '-',
                'net' => (int) round((float) $item->net_salary),
            ];
        }

        $export = new PayrollTransferExport(
            $rows,
            $company?->legal_name ?: ($company?->name ?: ($tenant?->company_name ?: ($tenant?->name ?? 'Perusahaan'))),
            $run->period?->name ?? $periodCode,
            $note,
            $logoFile,
        );

        return Excel::download($export, 'daftar-transfer-'.$periodCode.'-'.now()->format('Y-m-d').'.xlsx');
    }

    /**
     * Export the BPJS contribution report (employee/company split per program)
     * for the latest run — the data needed to file via SIPP/EDABU (BR-12.3).
     */
    public function bpjsFile(Request $request): StreamedResponse|RedirectResponse
    {
        $this->authorize('export', PayrollPeriod::class);

        $tenantId = $request->user()->tenant_id;

        // The period on screen: exporting the month HR is looking at, not
        // whichever run happens to be newest. Without it, a newer month that
        // was only calculated made every locked month's export refuse.
        $periodId = $request->query('payroll_period_id');

        $run = PayrollRun::forTenant($tenantId)
            ->when(
                $periodId !== null && $periodId !== '',
                fn ($query) => $query->where('payroll_period_id', (int) $periodId),
                fn ($query) => $query->whereHas('period', fn ($q) => $q->regular()),
            )
            ->current()
            ->orderByDesc('id')
            ->with(['period', 'items.employee'])
            ->first();

        abort_if($run === null, 404);

        // BPJS reporting is filed from finalized (locked) figures.
        if ($run->status !== 'locked') {
            return back()->withErrors(['payroll' => 'Kunci periode terlebih dahulu sebelum ekspor BPJS.']);
        }

        $periodCode = $run->period?->code ?? 'run-'.$run->id;
        $filename = 'bpjs-'.$periodCode.'-'.now()->format('Y-m-d').'.csv';

        return response()->streamDownload(function () use ($run): void {
            $out = fopen('php://output', 'w');
            fputcsv($out, [
                'Nama', 'No Karyawan', 'Upah Dilaporkan',
                'Kesehatan (Karyawan)', 'Kesehatan (Perusahaan)',
                'JHT (Karyawan)', 'JHT (Perusahaan)',
                'JP (Karyawan)', 'JP (Perusahaan)',
                'JKK (Perusahaan)', 'JKM (Perusahaan)',
                'Total Karyawan', 'Total Perusahaan',
            ]);

            foreach ($run->items as $item) {
                $employee = $item->employee;
                $bpjs = $item->calculation_snapshot['bpjs'] ?? [];
                $programs = $bpjs['programs'] ?? [];
                $cell = fn (string $code, string $side): int => (int) round((float) ($programs[$code][$side] ?? 0));

                fputcsv($out, [
                    $employee?->full_name ?? '-',
                    $employee?->employee_number ?? '-',
                    (int) round((float) ($bpjs['base_wage'] ?? 0)),
                    $cell('kesehatan', 'employee'), $cell('kesehatan', 'company'),
                    $cell('jht', 'employee'), $cell('jht', 'company'),
                    $cell('jp', 'employee'), $cell('jp', 'company'),
                    $cell('jkk', 'company'), $cell('jkm', 'company'),
                    (int) round((float) $item->bpjs_employee_total),
                    (int) round((float) $item->bpjs_company_total),
                ]);
            }

            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv']);
    }

    /**
     * Stream a single employee's payslip as a PDF.
     */
    public function payslipPdf(Request $request, PayrollRunItem $item): \Illuminate\Http\Response
    {
        $this->authorize('viewAny', PayrollPeriod::class);

        abort_if((int) $item->tenant_id !== (int) $request->user()->tenant_id, 404);

        $item->loadMissing(['employee.position', 'employee.department', 'employee.tenant', 'period']);
        $employee = $item->employee;

        abort_if($employee === null, 404);

        $snapshot = $item->calculation_snapshot ?? [];

        $item->loadMissing('run:id,status');

        $html = view('pdf.payslip', [
            // Admins may preview a payslip before the run is locked; the sheet
            // is stamped so a preview cannot be handed over as the real thing.
            'final' => $item->isPublished(),
            'company' => $employee->tenant?->company_name ?? $employee->tenant?->name ?? 'AvanaHR',
            'period' => $item->period?->name ?? '-',
            'employee' => [
                'name' => $employee->full_name,
                'number' => $employee->nik ?: $employee->employee_number,
                'position' => $employee->position?->name ?? '-',
                'department' => $employee->department?->name ?? '-',
            ],
            'earnings' => array_map(
                fn (array $row): array => ['name' => $row['name'], 'amount' => $this->rupiah($row['amount'])],
                [...($snapshot['earnings'] ?? []), ...$this->refundLines($snapshot['deductions'] ?? [])],
            ),
            'deductions' => array_map(
                fn (array $row): array => ['name' => $row['name'], 'amount' => $this->rupiah($row['amount'])],
                $this->chargedDeductions($snapshot['deductions'] ?? []),
            ),
            'gross' => $this->rupiah($item->gross_salary),
            'deduction' => $this->rupiah($item->total_deduction),
            'net' => $this->rupiah($item->net_salary),
        ])->render();

        $tempDir = storage_path('app/mpdf');

        if (! is_dir($tempDir)) {
            mkdir($tempDir, 0775, true);
        }

        $mpdf = new Mpdf(['tempDir' => $tempDir]);
        $mpdf->WriteHTML($html);

        $filename = 'slip-'.$employee->employee_number.'-'.($item->period?->code ?? $item->id).'.pdf';

        return response($mpdf->Output('', Destination::STRING_RETURN), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ]);
    }

    /**
     * Generate an annual PPh 21 withholding slip (form 1721-A1) for an employee,
     * aggregating every run item in the requested tax year.
     */
    public function taxForm1721(Request $request, Employee $employee): \Illuminate\Http\Response
    {
        $this->authorize('viewAny', PayrollPeriod::class);

        $tenantId = (int) $request->user()->tenant_id;

        abort_if((int) $employee->tenant_id !== $tenantId, 404);

        $year = (int) $request->query('year', (string) now()->year);

        $pdf = Pdf::loadView('pdf.bukti-potong-1721', TaxForm1721::viewData($employee, $year))
            ->setPaper('a4');

        return $pdf->download('1721-A1-'.$employee->employee_number.'-'.$year.'.pdf');
    }

    /**
     * Lock the latest payroll run/period so figures can no longer be recomputed.
     */
    public function lock(Request $request): RedirectResponse
    {
        $this->authorize('update', PayrollPeriod::class);

        $tenantId = $request->user()->tenant_id;

        $request->validate([
            'payroll_period_id' => ['nullable', 'integer', Rule::exists('payroll_periods', 'id')->where('tenant_id', $tenantId)],
        ]);

        DB::transaction(function () use ($request, $tenantId): void {
            $period = $this->targetPeriodFor($request, $tenantId, true);
            abort_if($period === null, 404);

            $run = PayrollRun::forTenant($tenantId)
                ->where('payroll_period_id', $period->id)
                ->current()
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();
            abort_if($run === null, 404);

            if (! in_array($run->status, ['approved', 'locked'], true)) {
                throw ValidationException::withMessages([
                    'payroll' => 'Payroll harus direview & disetujui sebelum dikunci.',
                ]);
            }

            // Checked again here, not only at approval: the gap between signing
            // off and locking is exactly where a late salary change or an
            // attendance correction slips in.
            $stale = $this->staleReason($tenantId, $run);

            if ($stale !== null) {
                throw ValidationException::withMessages([
                    'payroll' => 'Ada perubahan pada '.$stale.' setelah payroll dihitung. Jalankan ulang lalu setujui lagi sebelum mengunci.',
                ]);
            }

            // Locking a run whose per-day attendance allowance is still waiting
            // for its cut-off would close the period on a payslip that will
            // never carry the line at all — the allowance has to be generated
            // first, and only a recompute after the cut-off can do that.
            $cutOff = $this->deferredAttendanceCutOff($run, $tenantId);

            if ($cutOff !== null) {
                throw ValidationException::withMessages([
                    'payroll' => 'Tunjangan per hari hadir belum dihitung: cut-off kehadiran ('
                        .Carbon::parse($cutOff)->translatedFormat('d F Y')
                        .') belum lewat. Jalankan ulang payroll setelah tanggal itu, lalu setujui dan kunci.',
                ]);
            }

            // Finalizing advances loan/cash-advance installments exactly once.
            if ($run->status !== 'locked') {
                $this->advanceInstallments($run, $tenantId);
                $run->update(['status' => 'locked']);
            }

            // The incentives this period paid are now history: locked rows are
            // read-only, and a recalculation skips them.
            IncentiveCalculation::forTenant($tenantId)
                ->where('payroll_period_id', $period->id)
                ->where('status', IncentiveCalculation::STATUS_APPROVED)
                ->update(['status' => IncentiveCalculation::STATUS_LOCKED]);

            $period->update(['status' => 'locked']);
        });

        return back()->with('success', 'Payroll dikunci');
    }

    /**
     * Authorized unlock of a finalized period (UAT: "data payroll tidak berubah
     * tanpa proses unlock/adjustment berotorisasi"). Reverses the installment
     * advances made at lock time, reopens the period for recompute/re-lock, and
     * records the actor + reason to the audit trail. Requires an explicit period
     * id because a locked period is never the implicit "target" period.
     */
    public function unlock(Request $request): RedirectResponse
    {
        $this->authorize('update', PayrollPeriod::class);

        $tenantId = $request->user()->tenant_id;

        $data = $request->validate([
            'payroll_period_id' => [
                'required', 'integer',
                Rule::exists('payroll_periods', 'id')->where('tenant_id', $tenantId),
            ],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ]);

        DB::transaction(function () use ($tenantId, $request, $data): void {
            $period = PayrollPeriod::forTenant($tenantId)
                ->whereKey($data['payroll_period_id'])
                ->lockForUpdate()
                ->firstOrFail();

            if ($period->status !== 'locked') {
                throw ValidationException::withMessages([
                    'payroll' => 'Periode belum terkunci, tidak perlu dibuka.',
                ]);
            }

            $run = PayrollRun::forTenant($tenantId)
                ->where('payroll_period_id', $period->id)
                ->current()
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();
            abort_if($run === null, 404);

            // Reverse the installment advances made when the period was locked so
            // reopening does not leave loans/advances over-counted.
            if ($run->status === 'locked') {
                $this->reverseInstallments($run, $tenantId);

                // The finalised run stays exactly as it was paid; it is closed
                // off, and the next calculation writes a new revision.
                $run->update(['superseded_at' => now()]);
            }

            // Incentives paid by the reopened period go back to approved: they
            // are still signed off, but the period may now be recomputed.
            IncentiveCalculation::forTenant($tenantId)
                ->where('payroll_period_id', $period->id)
                ->where('status', IncentiveCalculation::STATUS_LOCKED)
                ->update(['status' => IncentiveCalculation::STATUS_APPROVED]);

            // Reopen the period so it can be recomputed or re-locked.
            $period->update(['status' => 'draft']);

            AuditLog::create([
                'tenant_id' => $tenantId,
                'user_id' => $request->user()->id,
                'auditable_type' => $run->getMorphClass(),
                'auditable_id' => $run->getKey(),
                'action' => 'payroll_unlocked',
                'old_values' => ['status' => 'locked'],
                'new_values' => ['status' => 'draft', 'period_code' => $period->code, 'reason' => $data['reason']],
                'ip_address' => $request->ip(),
            ]);
        });

        return back()->with('success', 'Periode dibuka kembali');
    }

    /**
     * Mark the latest calculated run as reviewed & approved (BR-11.3), recording
     * the approver. Recomputing a run resets it to 'calculated', requiring
     * re-approval before it can be locked.
     */
    public function approve(Request $request): RedirectResponse
    {
        $this->authorize('approve', PayrollPeriod::class);

        $tenantId = $request->user()->tenant_id;

        $data = $request->validate([
            'note' => ['nullable', 'string', 'max:255'],
            'payroll_period_id' => ['nullable', 'integer', Rule::exists('payroll_periods', 'id')->where('tenant_id', $tenantId)],
        ]);

        DB::transaction(function () use ($request, $tenantId, $data): void {
            $period = $this->targetPeriodFor($request, $tenantId, true);
            abort_if($period === null, 404);

            $run = PayrollRun::forTenant($tenantId)
                ->where('payroll_period_id', $period->id)
                ->current()
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();
            abort_if($run === null, 404);

            if ($run->status === 'locked') {
                throw ValidationException::withMessages(['payroll' => 'Payroll sudah dikunci.']);
            }

            $this->refuseWhileCalculating($run);

            if (! in_array($run->status, ['calculated', 'approved'], true)) {
                throw ValidationException::withMessages(['payroll' => 'Hitung payroll terlebih dahulu.']);
            }

            if (
                $request->user()->tenant?->enforce_payroll_segregation
                && $run->run_by !== null
                && (int) $run->run_by === (int) $request->user()->id
            ) {
                throw ValidationException::withMessages([
                    'payroll' => 'Pemroses payroll tidak boleh menyetujui hasilnya sendiri (segregation of duties). Minta pengguna lain untuk menyetujui.',
                ]);
            }

            $stale = $this->staleReason($tenantId, $run);

            if ($stale !== null) {
                throw ValidationException::withMessages([
                    'payroll' => 'Ada perubahan pada '.$stale.' setelah payroll dihitung. Jalankan ulang perhitungan sebelum menyetujui.',
                ]);
            }

            $cutOff = $this->deferredAttendanceCutOff($run, $tenantId);

            if ($cutOff !== null) {
                $cutOffDate = Carbon::parse($cutOff);
                $message = $cutOffDate->endOfDay()->isPast()
                    ? 'Cut-off kehadiran sudah lewat, tetapi tunjangan per hari hadir belum dihitung. Jalankan ulang payroll sebelum menyetujui.'
                    : 'Tunjangan per hari hadir belum dapat dihitung sebelum cut-off kehadiran ('
                        .$cutOffDate->translatedFormat('d F Y')
                        .'). Jalankan ulang payroll setelah tanggal itu sebelum menyetujui.';

                throw ValidationException::withMessages(['payroll' => $message]);
            }

            // An imported payroll never passed the engine's checks, so signing
            // it off is a statement about somebody else's figures: it needs a
            // note saying the reconciliation was read.
            if ($run->source === PayrollRun::SOURCE_IMPORT && blank($data['note'] ?? null)) {
                throw ValidationException::withMessages([
                    'note' => 'Payroll hasil impor: tulis catatan persetujuan setelah memeriksa rekonsiliasinya (selisih, karyawan terlewat, karyawan tak terduga).',
                ]);
            }

            $run->update([
                'status' => 'approved',
                'approved_by' => $request->user()->id,
                'approved_at' => now(),
                'approval_note' => $data['note'] ?? null,
                'rejected_by' => null,
                'rejected_at' => null,
                'rejection_note' => null,
            ]);
        });

        return back()->with('success', 'Payroll disetujui');
    }

    /**
     * Reject a calculated/approved run back to "calculated" with a mandatory
     * reason (BPR manual 1.3.1 approval: status can be rejected). The run must be
     * recomputed/re-approved before it can be locked; the reason is surfaced to
     * the processor.
     */
    public function reject(Request $request): RedirectResponse
    {
        $this->authorize('approve', PayrollPeriod::class);

        $tenantId = $request->user()->tenant_id;

        $data = $request->validate([
            'note' => ['required', 'string', 'min:3', 'max:255'],
            'payroll_period_id' => ['nullable', 'integer', Rule::exists('payroll_periods', 'id')->where('tenant_id', $tenantId)],
        ]);

        DB::transaction(function () use ($request, $tenantId, $data): void {
            $period = $this->targetPeriodFor($request, $tenantId, true);
            abort_if($period === null, 404);

            $run = PayrollRun::forTenant($tenantId)
                ->where('payroll_period_id', $period->id)
                ->current()
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();
            abort_if($run === null, 404);

            if ($run->status === 'locked') {
                throw ValidationException::withMessages(['payroll' => 'Payroll sudah dikunci, tidak bisa ditolak.']);
            }

            $this->refuseWhileCalculating($run);

            if (! in_array($run->status, ['calculated', 'approved'], true)) {
                throw ValidationException::withMessages(['payroll' => 'Hitung payroll terlebih dahulu.']);
            }

            $run->update([
                'status' => 'calculated',
                'approved_by' => null,
                'approved_at' => null,
                'approval_note' => null,
                'rejected_by' => $request->user()->id,
                'rejected_at' => now(),
                'rejection_note' => $data['note'],
            ]);
        });

        return back()->with('success', 'Payroll ditolak, dikembalikan untuk diperbaiki');
    }

    /**
     * Advance the installment counters for every loan that was deducted in this
     * run, settling them once fully paid.
     */
    private function advanceInstallments(PayrollRun $run, int $tenantId): void
    {
        foreach (Loan::forTenant($tenantId)->whereIn('id', $this->deductedLoanIds($run, $tenantId))->orderBy('id')->lockForUpdate()->get() as $loan) {
            $paid = min((int) $loan->tenor_months, (int) $loan->paid_installments + 1);
            $loan->paid_installments = $paid;

            if ($paid >= (int) $loan->tenor_months) {
                $loan->status = 'paid';
            }

            $loan->save();
        }
    }

    /**
     * Reverse {@see advanceInstallments} when a period is unlocked: step each
     * loan deducted in this run back by one installment and reopen it if the
     * reversal drops it below fully-paid.
     */
    private function reverseInstallments(PayrollRun $run, int $tenantId): void
    {
        foreach (Loan::forTenant($tenantId)->whereIn('id', $this->deductedLoanIds($run, $tenantId))->orderBy('id')->lockForUpdate()->get() as $loan) {
            $paid = max(0, (int) $loan->paid_installments - 1);
            $loan->paid_installments = $paid;

            // A loan settled by this run reverts to the approved (still-deducting) state.
            if ($paid < (int) $loan->tenor_months && $loan->status === 'paid') {
                $loan->status = 'approved';
            }

            $loan->save();
        }
    }

    /**
     * The distinct loan ids this run's snapshots recorded a deduction for.
     *
     * @return array<int, int>
     */
    private function deductedLoanIds(PayrollRun $run, int $tenantId): array
    {
        $items = PayrollRunItem::forTenant($tenantId)
            ->where('payroll_run_id', $run->id)
            ->get(['calculation_snapshot']);

        $loanIds = [];

        foreach ($items as $item) {
            $snapshot = $item->calculation_snapshot ?? [];

            foreach ((array) ($snapshot['loan_ids'] ?? []) as $id) {
                $loanIds[] = (int) $id;
            }
        }

        return array_values(array_unique($loanIds));
    }

    /**
     * The cut-off date a run is still waiting on, when any of its payslips left
     * a per-day attendance allowance out because that window had not closed.
     * Null when every item's allowance is settled.
     */
    private function deferredAttendanceCutOff(PayrollRun $run, int $tenantId): ?string
    {
        $items = PayrollRunItem::forTenant($tenantId)
            ->where('payroll_run_id', $run->id)
            ->get(['calculation_snapshot']);

        $ends = [];

        foreach ($items as $item) {
            $snapshot = $item->calculation_snapshot ?? [];
            $cutOff = $snapshot['attendance_cut_off'] ?? [];

            if (($cutOff['deferred'] ?? []) !== []) {
                $ends[] = (string) ($cutOff['end'] ?? '');
            }
        }

        $ends = array_filter($ends);

        // The latest window is the one every payslip in the run has cleared.
        return $ends === [] ? null : max($ends);
    }

    /**
     * Resolve the period payroll actions should target: the latest draft period,
     * falling back to the most recent period overall.
     */
    private function resolveTargetPeriod(int $tenantId, bool $lock = false): ?PayrollPeriod
    {
        $query = PayrollPeriod::forTenant($tenantId)
            ->regular()
            ->where('status', 'draft')
            ->orderByDesc('start_date');

        $period = $query->first();

        if ($period !== null) {
            return $lock ? $period->newQuery()->whereKey($period->id)->lockForUpdate()->first() : $period;
        }

        $query = PayrollPeriod::forTenant($tenantId)
            ->regular()
            ->orderByDesc('start_date');

        $period = $query->first();

        return $lock && $period !== null
            ? $period->newQuery()->whereKey($period->id)->lockForUpdate()->first()
            : $period;
    }

    /**
     * The period an action targets: an explicit `payroll_period_id` when given
     * (e.g. a per-row action, or a THR period which the implicit resolver
     * excludes), otherwise the default regular target period.
     */
    private function targetPeriodFor(Request $request, int $tenantId, bool $lock = false): ?PayrollPeriod
    {
        $periodId = $request->input('payroll_period_id');

        if ($periodId !== null && $periodId !== '') {
            $query = PayrollPeriod::forTenant($tenantId)->whereKey((int) $periodId);

            return ($lock ? $query->lockForUpdate() : $query)->first();
        }

        return $this->resolveTargetPeriod($tenantId, $lock);
    }

    /**
     * Build a computed sample payslip for the first active employee, falling
     * back to a representative example when no components are configured.
     *
     * @return array<string, mixed>
     */
    private function buildSampleSlip(int $tenantId, ?PayrollPeriod $period, ?int $employeeId = null, ?PayrollRun $run = null): array
    {
        // A chosen employee makes this a dry-run preview: HR picks anyone and
        // sees their slip computed live from the current configuration, before
        // (and without) running the whole payroll.
        $employee = $employeeId !== null
            ? Employee::forTenant($tenantId)->where('status', 'active')->find($employeeId)
            : null;

        $employee ??= Employee::forTenant($tenantId)
            ->where('status', 'active')
            ->orderBy('id')
            ->first();

        if ($employee !== null && $period !== null) {
            // An uploaded payroll never went through the engine, so computing
            // one here would show the figures the system WOULD have paid rather
            // than the ones the period actually pays — the summary and the
            // recipient table beside it already read the uploaded numbers.
            $imported = $this->importedSlip($tenantId, $employee, $run);

            if ($imported !== null) {
                return $imported;
            }

            try {
                $pay = $this->computeEmployeePay($employee, $period, $tenantId);
            } catch (Pph21ConfigurationException $exception) {
                // The sample slip is a convenience, not the payroll itself: a
                // tax profile nobody has filled in should send HR to the screen
                // that fixes it, not take the whole Payroll page down with a
                // 500. Running payroll still refuses, by name, in
                // assertPtkpMapped().
                return [
                    'employee' => $employee->full_name,
                    'employee_id' => $employee->id,
                    'notice' => 'Slip contoh belum bisa dihitung: '.$exception->getMessage()
                        .' Lengkapi Status PTKP karyawan ini di BPJS & Pajak → Profil Pajak.',
                    'earnings' => [],
                    'deductions' => [],
                    'gross' => $this->rupiah(0),
                    'deduction' => $this->rupiah(0),
                    'net' => $this->rupiah(0),
                ];
            }

            if ($pay['earnings'] !== [] || $pay['deductions'] !== []) {
                // A saved run item enables a downloadable, protected PDF payslip.
                $payslipId = PayrollRunItem::forTenant($tenantId)
                    ->where('payroll_period_id', $period->id)
                    ->where('employee_id', $employee->id)
                    ->orderByDesc('id')
                    ->value('id');

                return [
                    'employee' => $employee->full_name,
                    'employee_id' => $employee->id,
                    'payslip_id' => $payslipId,
                    'earnings' => array_map(
                        fn (array $row): array => [
                            'k' => $row['name'],
                            'v' => $this->rupiah($row['amount']),
                            'why' => $this->explainEarning($row, $pay),
                        ],
                        [...$pay['earnings'], ...$this->refundLines($pay['deductions'])],
                    ),
                    'deductions' => array_map(
                        fn (array $row): array => [
                            'k' => $row['name'],
                            'v' => $this->rupiah($row['amount']),
                            'why' => $this->explainDeduction($row, $pay, $employee, $tenantId),
                        ],
                        $this->chargedDeductions($pay['deductions']),
                    ),
                    'tax_info' => $this->slipTaxInfo($pay),
                    'notice' => $this->attendanceCutOffNotice($pay),
                    'gross' => $this->rupiah($pay['gross']),
                    'deduction' => $this->rupiah($pay['deduction']),
                    'net' => $this->rupiah($pay['net']),
                ];
            }
        }

        return [
            'employee' => $employee?->full_name ?? 'Contoh Karyawan',
            'employee_id' => $employee?->id,
            'earnings' => [
                ['k' => 'Gaji Pokok', 'v' => $this->rupiah(5_000_000)],
                ['k' => 'Tunjangan Jabatan', 'v' => $this->rupiah(1_000_000)],
                ['k' => 'Tunjangan Transport', 'v' => $this->rupiah(500_000)],
            ],
            'deductions' => [
                ['k' => 'Potongan Koperasi', 'v' => $this->rupiah(200_000)],
                ['k' => 'BPJS (Karyawan)', 'v' => $this->rupiah(150_000)],
            ],
            'gross' => $this->rupiah(6_500_000),
            'deduction' => $this->rupiah(350_000),
            'net' => $this->rupiah(6_150_000),
        ];
    }

    /**
     * The payslip an uploaded payroll states for this employee, or null when
     * the period was not uploaded.
     *
     * The stored snapshot IS the payslip for an imported run: the tenant
     * computed these figures elsewhere, and the engine has nothing to say about
     * them. Recomputing instead would quietly show master-gaji numbers on a
     * screen whose totals come from the file — two different payrolls on one
     * page, with nothing marking which is which.
     *
     * @return array<string, mixed>|null
     */
    private function importedSlip(int $tenantId, Employee $employee, ?PayrollRun $run): ?array
    {
        if ($run === null || $run->source !== PayrollRun::SOURCE_IMPORT) {
            return null;
        }

        $item = PayrollRunItem::forTenant($tenantId)
            ->where('payroll_run_id', $run->id)
            ->where('employee_id', $employee->id)
            ->orderByDesc('id')
            ->first();

        if ($item === null) {
            return null;
        }

        $snapshot = is_array($item->calculation_snapshot) ? $item->calculation_snapshot : [];

        /** @var array<int, array{name: string, amount: float}> $earnings */
        $earnings = $snapshot['earnings'] ?? [];
        /** @var array<int, array{name: string, amount: float}> $deductions */
        $deductions = $snapshot['deductions'] ?? [];

        return [
            'employee' => $employee->full_name,
            'employee_id' => $employee->id,
            'payslip_id' => $item->id,
            // Tells the panel not to caption itself as a live calculation.
            'source' => 'import',
            // Said on the slip itself, because the numbers here cannot be
            // traced back to any setting the way a computed slip's can.
            'notice' => 'Payroll periode ini diunggah, bukan dihitung sistem. Angka di bawah berasal dari berkas'
                .(is_string($snapshot['file'] ?? null) ? ' '.$snapshot['file'] : '')
                .' — PPh 21 dan BPJS adalah yang tertulis di berkas, bukan hasil perhitungan TER.',
            'earnings' => array_map(
                fn (array $row): array => ['k' => $row['name'], 'v' => $this->rupiah($row['amount'])],
                [...$earnings, ...$this->refundLines($deductions)],
            ),
            'deductions' => array_map(
                fn (array $row): array => ['k' => $row['name'], 'v' => $this->rupiah($row['amount'])],
                $this->chargedDeductions($deductions),
            ),
            'gross' => $this->rupiah($item->gross_salary),
            'deduction' => $this->rupiah($item->total_deduction),
            'net' => $this->rupiah($item->net_salary),
        ];
    }

    /**
     * One plain sentence saying where an earning line's number comes from —
     * so "setting ini darimana?" is answered on the slip itself instead of in
     * a support chat.
     *
     * @param  array{name: string, amount: float}  $row
     * @param  array<string, mixed>  $pay
     */
    private function explainEarning(array $row, array $pay): ?string
    {
        if (str_starts_with($row['name'], 'Pengembalian PPh 21')) {
            return $this->explainTaxRefund($row, $pay);
        }

        $onTime = collect($pay['on_time_allowances'] ?? [])->firstWhere('name', $row['name']);

        if ($onTime !== null) {
            $counted = ($onTime['counts_late'] ?? false) ? 'hari hadir (termasuk telat)' : 'hari tepat waktu';
            $counted .= ($onTime['requires_shift'] ?? true) ? ' berjadwal shift' : '';

            if ($onTime['min_days'] === null) {
                return sprintf('%d %s — belum mencapai jenjang pertama, jadi belum ada uang. Tabel: Payroll → Master Gaji.', $onTime['days'], $counted);
            }

            $band = sprintf('jenjang %d–%s hari', $onTime['min_days'], $onTime['max_days'] !== null ? (string) $onTime['max_days'] : 'seterusnya');

            return ($onTime['mode'] ?? PayrollComponent::TIER_RATE_PER_DAY) === PayrollComponent::TIER_RATE_PER_MONTH
                ? sprintf('%d %s masuk %s: Rp %s sebulan. Tabel: Payroll → Master Gaji.', $onTime['days'], $counted, $band, number_format((float) $onTime['rate'], 0, ',', '.'))
                : sprintf('%d %s × Rp %s (%s). Tabel: Payroll → Master Gaji.', $onTime['days'], $counted, number_format((float) $onTime['rate'], 0, ',', '.'), $band);
        }

        if ($row['name'] === 'Lembur') {
            $overtime = $pay['overtime_snapshot'] ?? null;

            if (is_array($overtime) && ($overtime['method'] ?? null) === SalaryMaster::OVERTIME_SALARY_BAND) {
                return sprintf(
                    'Tarif golongan gaji pokok Rp %s ke atas: Rp %s per jam × %s jam lembur disetujui. Tabel: Payroll → Setup Lembur.',
                    number_format((float) $overtime['band_min_basic'], 0, ',', '.'),
                    number_format((float) $overtime['hourly_rate'], 0, ',', '.'),
                    rtrim(rtrim(number_format((float) $overtime['hours'], 2, ',', '.'), '0'), ','),
                );
            }

            if (is_array($overtime) && ($overtime['hourly_rate'] ?? 0) > 0) {
                return sprintf(
                    'Upah sejam = basis Rp %s ÷ %d = Rp %s, × pengali jenis hari × %s jam lembur disetujui%s. Aturan: Payroll → Setup Lembur.',
                    number_format((float) $overtime['basis'], 0, ',', '.'),
                    (int) $overtime['divisor'],
                    number_format((float) $overtime['hourly_rate'], 0, ',', '.'),
                    rtrim(rtrim(number_format((float) $overtime['hours'], 2, ',', '.'), '0'), ','),
                    ($overtime['basis_floored'] ?? false) ? ' (basis dinaikkan ke 75% penghasilan bulanan sesuai PP 35/2021)' : '',
                );
            }

            return null;
        }

        $factor = (float) ($pay['proration_factor'] ?? 1);

        if ($factor < 1) {
            return sprintf(
                'Nominal dari Master Gaji, diprorata %s%% karena bergabung/berhenti di tengah periode.',
                rtrim(rtrim(number_format($factor * 100, 1, ',', '.'), '0'), ','),
            );
        }

        return 'Nominal dari Payroll → Master Gaji.';
    }

    /**
     * Why an annual over-withholding is being paid back on this slip.
     *
     * @param  array{name: string, amount: float}  $row
     * @param  array<string, mixed>  $pay
     */
    private function explainTaxRefund(array $row, array $pay): string
    {
        $tax = $pay['tax_snapshot'] ?? [];

        return sprintf(
            'Rekonsiliasi tahunan: PPh 21 setahun Rp %s lebih kecil dari yang sudah dipotong Rp %s, '
                .'jadi selisih Rp %s dikembalikan pada slip ini.',
            number_format((float) ($tax['annual_tax'] ?? 0), 0, ',', '.'),
            number_format((float) ($tax['ytd_withheld'] ?? 0), 0, ',', '.'),
            number_format((float) ($tax['tax_refund'] ?? abs($row['amount'])), 0, ',', '.'),
        );
    }

    /**
     * Why a per-day attendance allowance is missing from the slip: its cut-off
     * has not closed yet, so the line is generated by the run made after it.
     * Null when nothing was held back.
     *
     * @param  array<string, mixed>  $pay
     */
    private function attendanceCutOffNotice(array $pay): ?string
    {
        /** @var array<string, mixed> $cutOff */
        $cutOff = $pay['attendance_cut_off'] ?? [];
        /** @var list<string> $deferred */
        $deferred = $cutOff['deferred'] ?? [];

        if ($deferred === []) {
            return null;
        }

        $end = $cutOff['end'] ?? null;

        return implode(', ', $deferred).' belum dihitung: tunjangan per hari hadir baru '
            .'tergenerate setelah cut-off kehadiran'
            .($end !== null ? ' ('.Carbon::parse($end)->translatedFormat('d F Y').')' : '')
            .' lewat. Jalankan ulang payroll setelah tanggal itu.';
    }

    /**
     * The tax basis rows on the payslip: what the TER rate was applied to, and
     * which rate came out of the table.
     *
     * They are shown, not deducted — the withholding itself is the PPh 21 line
     * among the deductions. Their job is to make the number checkable against a
     * manual sheet without opening the run snapshot.
     *
     * @param  array<string, mixed>  $pay
     * @return list<array{k: string, v: string, why: ?string}>
     */
    private function slipTaxInfo(array $pay): array
    {
        /** @var array<string, mixed> $tax */
        $tax = $pay['tax_snapshot'] ?? [];

        if ($tax === []) {
            return [];
        }

        $taxableGross = (float) ($pay['taxable_gross'] ?? 0);
        $employerPremium = (float) ($pay['tax_employer_premium'] ?? 0);

        $rows = [[
            'k' => 'Bruto Pajak',
            'v' => $this->rupiah((float) ($tax['base'] ?? $tax['gross'] ?? $taxableGross)),
            'why' => sprintf(
                'Pendapatan yang ditandai Perhitungan Pajak = Ya Rp %s%s. '
                    .'Komponen yang tidak kena pajak diatur di Payroll → Master Komponen.',
                number_format(max(0.0, $taxableGross - $employerPremium), 0, ',', '.'),
                match (true) {
                    $employerPremium > 0 => sprintf(
                        ' + premi BPJS (JKK, JKM, Kesehatan) yang dibayar perusahaan Rp %s — premi itu penghasilan karyawan menurut PMK 168/2023',
                        number_format($employerPremium, 0, ',', '.'),
                    ),
                    (float) ($pay['bpjs_snapshot']['taxable_company'] ?? 0) > 0 => sprintf(
                        ' — premi BPJS perusahaan Rp %s tidak ikut dihitung, sesuai pengaturan di Payroll → BPJS & Pajak',
                        number_format((float) $pay['bpjs_snapshot']['taxable_company'], 0, ',', '.'),
                    ),
                    default => '',
                },
            ),
        ]];

        if (($tax['ter_rate'] ?? null) !== null) {
            $rows[] = [
                'k' => 'Tarif TER',
                'v' => sprintf(
                    '%s%% · Kategori %s',
                    rtrim(rtrim(number_format(((float) $tax['ter_rate']) * 100, 2, ',', '.'), '0'), ','),
                    $tax['ter_category'] ?? '—',
                ),
                'why' => sprintf(
                    'Status PTKP %s → Kategori %s (BPJS & Pajak → Profil Pajak), lalu bruto pajak dicocokkan ke bracket TER '
                        .'yang berlaku pada periode ini. Tabel: Payroll → Tarif TER PPh 21.',
                    $tax['ptkp_status'] ?? 'belum diisi',
                    $tax['ter_category'] ?? '—',
                ),
            ];
        }

        return $rows;
    }

    /**
     * The refund rows hiding among the deductions, as positive earnings.
     *
     * @param  array<int, array{name: string, amount: float}>  $deductions
     * @return array<int, array{name: string, amount: float}>
     */
    private function refundLines(array $deductions): array
    {
        return array_values(array_map(
            static fn (array $row): array => [...$row, 'amount' => abs((float) $row['amount'])],
            array_filter($deductions, static fn (array $row): bool => (float) $row['amount'] < 0),
        ));
    }

    /**
     * The deductions that really are deductions.
     *
     * @param  array<int, array{name: string, amount: float}>  $deductions
     * @return array<int, array{name: string, amount: float}>
     */
    private function chargedDeductions(array $deductions): array
    {
        return array_values(array_filter(
            $deductions,
            static fn (array $row): bool => (float) $row['amount'] >= 0,
        ));
    }

    /**
     * The matching explanation for a deduction line.
     *
     * @param  array{name: string, amount: float, loan_id?: int, bpjs_code?: string}  $row
     * @param  array<string, mixed>  $pay
     */
    private function explainDeduction(array $row, array $pay, Employee $employee, int $tenantId): ?string
    {
        // Part of the line the pay could not cover: say so, after the usual reason.
        if ((float) ($row['uncollected'] ?? 0) > 0) {
            $reason = $this->explainDeduction(array_diff_key($row, ['uncollected' => true]), $pay, $employee, $tenantId);

            return trim(($reason ?? '').' Rp '.number_format((float) $row['uncollected'], 0, ',', '.')
                .' tidak dipotong bulan ini karena gaji tidak mencukupi.');
        }

        if (str_starts_with($row['name'], 'Pengembalian PPh 21')) {
            return $this->explainTaxRefund($row, $pay);
        }

        if ($row['name'] === 'PPh 21') {
            $tax = $pay['tax_snapshot'] ?? [];
            $method = $tax['method'] ?? null;

            if ($method === 'ter_bulanan') {
                return sprintf(
                    'TER bulanan: bruto pajak Rp %s × tarif %s%% (kategori %s, status PTKP %s). Tabel: Payroll → Tarif TER PPh 21.',
                    number_format((float) ($tax['base'] ?? $tax['gross'] ?? 0), 0, ',', '.'),
                    rtrim(rtrim(number_format(((float) ($tax['ter_rate'] ?? 0)) * 100, 2, ',', '.'), '0'), ','),
                    $tax['ter_category'] ?? '—',
                    $tax['ptkp_status'] ?? 'TK/0 bawaan — profil pajak belum diisi',
                );
            }

            if ($method !== null) {
                return 'Rekonsiliasi tahunan tarif progresif Pasal 17 (masa pajak terakhir) terhadap PPh 21 yang sudah dipotong.';
            }

            return null;
        }

        if (isset($row['bpjs_code']) && $row['bpjs_code'] !== 'all') {
            $bpjs = $pay['bpjs_snapshot'] ?? [];
            $program = $bpjs['programs'][$row['bpjs_code']] ?? null;

            if ($program === null) {
                return null;
            }

            $base = (float) ($bpjs['base_wage'] ?? 0);
            $capped = (float) ($program['max_wage'] ?? 0) > 0
                ? min($base, (float) $program['max_wage'])
                : $base;

            return sprintf(
                '%s%% × upah dasar BPJS Rp %s%s. Persentase & batas upah: Payroll → BPJS & Pajak.',
                rtrim(rtrim(number_format(((float) ($program['employee_rate'] ?? 0)) * 100, 2, ',', '.'), '0'), ','),
                number_format($capped, 0, ',', '.'),
                $capped < $base
                    ? sprintf(' (dibatasi dari Rp %s oleh batas upah program)', number_format($base, 0, ',', '.'))
                    : '',
            );
        }

        if (str_starts_with($row['name'], 'BPJS')) {
            $bpjs = $pay['bpjs_snapshot'] ?? [];
            $programs = $bpjs['programs'] ?? [];

            if ($programs !== []) {
                $parts = collect($programs)
                    ->filter(fn (array $line): bool => ($line['employee'] ?? 0) > 0)
                    ->map(fn (array $line, string $code): string => strtoupper($code).' Rp '.number_format((float) $line['employee'], 0, ',', '.'))
                    ->values()
                    ->implode(' + ');

                return sprintf(
                    '%s — porsi karyawan dari upah dasar BPJS Rp %s. Persentase: Payroll → BPJS & Pajak.',
                    $parts,
                    number_format((float) ($bpjs['base_wage'] ?? 0), 0, ',', '.'),
                );
            }

            return null;
        }

        if (str_starts_with($row['name'], 'Potongan Alpa')) {
            $absence = $pay['absence'] ?? null;

            if ($absence === null) {
                return null;
            }

            return sprintf(
                '%d hari Alpa × gaji pokok harian Rp %s (gaji pokok ÷ %d %s). Data: Kehadiran → Absensi.',
                $absence['days'],
                number_format((float) $absence['daily_rate'], 0, ',', '.'),
                $absence['divisor'],
                $absence['divisor_source'] === 'master_gaji' ? 'hari, Jumlah Hari di Master Gaji' : 'hari kerja Senin–Jumat di periode',
            );
        }

        if (str_starts_with($row['name'], 'Denda Alpa')) {
            $fine = $pay['absence_fine'] ?? null;

            if ($fine === null) {
                return null;
            }

            $band = $fine['max_days'] === null
                ? "{$fine['min_days']} hari ke atas"
                : ($fine['min_days'] === $fine['max_days'] ? "{$fine['min_days']} hari" : "{$fine['min_days']}–{$fine['max_days']} hari");

            return ($fine['mode'] === AbsencePenaltyRule::MODE_PER_PERIOD
                ? sprintf('Alpa %d hari masuk aturan %s: denda Rp %s sekali per periode.', $fine['days'], $band, number_format((float) $fine['rate'], 0, ',', '.'))
                : sprintf('%d hari Alpa × Rp %s per hari (aturan %s).', $fine['days'], number_format((float) $fine['rate'], 0, ',', '.'), $band))
                .' Aturan: Kehadiran → Sanksi Absensi.';
        }

        $absentDayCut = collect($pay['absent_day_cuts'] ?? [])->firstWhere('name', $row['name']);

        if ($absentDayCut !== null) {
            return sprintf(
                '%d hari Alpa × Rp %s per hari (potongan tidak masuk yang ditetapkan untuk karyawan ini). Data: Kehadiran → Absensi.',
                $absentDayCut['days'],
                number_format((float) $absentDayCut['rate'], 0, ',', '.'),
            );
        }

        if ($row['name'] === 'Denda Absensi') {
            $window = $pay['payday_snapshot']['window'] ?? null;

            $fines = AttendancePenalty::forTenant($tenantId)
                ->where('employee_id', $employee->id)
                ->where('penalty_type', 'deduction')
                ->where('status', 'active')
                ->when(is_array($window), fn ($query) => $query->whereBetween('date', $window))
                ->orderBy('date')
                ->limit(4)
                ->get(['date', 'amount', 'notes']);

            if ($fines->isNotEmpty()) {
                $lines = $fines->take(3)
                    ->map(fn (AttendancePenalty $fine): string => sprintf(
                        '%s (Rp %s, %s)',
                        $fine->notes ?? 'Pelanggaran absensi',
                        number_format((float) $fine->amount, 0, ',', '.'),
                        Carbon::parse($fine->date)->translatedFormat('j M'),
                    ))
                    ->implode('; ');

                return $lines
                    .($fines->count() > 3 ? '; dan lainnya' : '')
                    .'. Aturan: Kehadiran → Sanksi Absensi.';
            }

            return null;
        }

        if (isset($row['loan_id'])) {
            return 'Cicilan otomatis pinjaman/kasbon aktif — berhenti sendiri saat lunas.';
        }

        return 'Nominal dari Payroll → Master Gaji.';
    }

    /**
     * Compute the earnings, deductions and totals for one employee in a period.
     *
     * Attendance-linked position components are scaled by the period's
     * attendance metric (present-day count, or overtime hours — 0 for now).
     * The per-day ones are held back until the attendance cut-off has closed.
     *
     * @return array{
     *     earnings: list<array{name: string, amount: float}>,
     *     deductions: list<array{name: string, amount: float}>,
     *     gross: float,
     *     deduction: float,
     *     net: float,
     *     present_days: int,
     *     absence: array{days: int, amount: float, daily_rate: float, divisor: int, divisor_source: string, skipped: string|null}|null,
     *     attendance_cut_off: array{start: string|null, end: string|null, settled: bool, deferred: list<string>},
     *     basic: float,
     * }
     */
    private function computeEmployeePay(Employee $employee, PayrollPeriod $period, int $tenantId): array
    {
        // Master Gaji (BPR reference) settings drive the attendance/overtime
        // windows, the day divisor and the overtime method for its employees.
        $effectiveMasterId = SalaryMasterAssignment::effectiveMasterId(
            $employee,
            $period->end_date ?? $period->pay_date,
        );
        $master = $effectiveMasterId !== null
            ? SalaryMaster::forTenant($tenantId)->find($effectiveMasterId)
            : null;

        // Mapping Payday, when the employee is in a group, states the cut-off the
        // attendance and overtime windows follow — it is the narrower, more
        // specific answer, so it wins over the Master Gaji window.
        $payday = $employee->payday_id !== null
            ? Payday::forTenant($tenantId)->find($employee->payday_id)
            : null;

        $presentDays = 0;
        $onTimeDays = 0;
        $absentDays = 0;
        $overtimeRecords = collect();
        $attendanceRange = null;

        $windows = PayrollAttendanceWindow::resolve($period, $master, $payday);

        if ($windows !== null) {
            $attendanceRange = $windows['attendance'];
            $overtimeRange = $windows['overtime'];

            // Late is still a worked day — the reports and the rekap have
            // always counted it as hadir, and the late fine is the intended
            // penalty. Counting only 'present' here silently took the day's
            // meal/transport money AND the fine from the same morning.
            $presentDays = Attendance::forTenant($tenantId)
                ->where('employee_id', $employee->id)
                ->whereBetween('date', $attendanceRange)
                ->whereIn('status', ['present', 'late'])
                ->distinct()
                ->count('date');

            // On time: clocked in within the shift's tolerance on a day a shift
            // was rostered. An unscheduled day had nothing to be on time for.
            $onTimeDays = Attendance::forTenant($tenantId)
                ->where('employee_id', $employee->id)
                ->whereBetween('date', $attendanceRange)
                ->where('status', 'present')
                ->whereNotNull('shift_id')
                ->distinct()
                ->count('date');

            $absentDays = Attendance::forTenant($tenantId)
                ->where('employee_id', $employee->id)
                ->whereBetween('date', $attendanceRange)
                ->where('status', 'absent')
                ->distinct()
                ->count('date');

            $overtimeRecords = OvertimeRequest::forTenant($tenantId)
                ->where('employee_id', $employee->id)
                ->where('status', 'approved')
                ->whereBetween('date', $overtimeRange)
                ->get();

            // An approval is a plan; attendance is the record. Pay the smaller
            // of the two, and keep the working on each request so the payslip
            // line can be explained. A re-run re-reads attendance, so an
            // attendance correction lands before the period is locked.
            $overtimeRecords = $this->overtimeHoursVerifier->verify($tenantId, $employee->id, $overtimeRecords);
        }

        // The days a Per Hari Tepat Waktu component counts, by its own rules:
        // whether a late day counts, and whether a day needs a rostered
        // shift. Each combination is read once per employee.
        $tierDayCounts = [];
        $countTierDays = function (bool $countsLate, bool $requiresShift) use (&$tierDayCounts, $tenantId, $employee, $attendanceRange): int {
            $key = ($countsLate ? 'L' : '-').($requiresShift ? 'S' : '-');

            return $tierDayCounts[$key] ??= $attendanceRange === null ? 0 : Attendance::forTenant($tenantId)
                ->where('employee_id', $employee->id)
                ->whereBetween('date', $attendanceRange)
                ->whereIn('status', $countsLate ? ['present', 'late'] : ['present'])
                ->when($requiresShift, fn ($query) => $query->whereNotNull('shift_id'))
                ->distinct()
                ->count('date');
        };

        $overtimeHours = $this->overtimeHoursVerifier->payableTotal($overtimeRecords);
        $overtimeAudit = $this->overtimeHoursVerifier->audit($overtimeRecords);

        // A per-day attendance allowance is earned day by day, so its month's
        // total only exists once the cut-off window has closed. Computing it
        // while the window is still open pays a full month's line for the days
        // worked so far — a figure that is wrong the next morning. Until the
        // cut-off passes these components sit out of the run entirely; the
        // recompute made after it puts them on the payslip.
        $attendanceCutOffEnd = $attendanceRange[1] ?? null;
        $attendanceCutOffPassed = $attendanceCutOffEnd === null
            || Carbon::parse($attendanceCutOffEnd)->endOfDay()->isPast();

        /** @var list<string> $deferredAttendance */
        $deferredAttendance = [];

        // Proration factor from the master's Jumlah Hari divisor + Perhitungan
        // Hari method — applied to that master's prorate-flagged components.
        $masterProrateFactor = $this->masterProrationFactor($master, $presentDays, $attendanceRange);

        // Perhitungan Overtime: "Reguler" pays statutory (Kepmenaker) overtime, so
        // flat per-hour overtime components are suppressed to avoid double pay;
        // "Flat" (or no master) keeps the per-hour component as the overtime line.
        $suppressFlatOvertime = $master?->overtime_calc_method === 'reguler';

        /** @var list<array{name: string, amount: float, proratable: bool}> $earnings */
        $earnings = [];
        /** @var list<array{name: string, amount: float}> $deductions */
        $deductions = [];
        $basic = 0.0;
        $basicFollowsAttendance = false;
        $overtimeBasis = 0.0;
        $bpjsBasis = 0.0;
        $hasBpjsBaseComponent = false;
        $hasCustomOvertime = false;

        // "Potongan tidak masuk" set per person (Per Hari Alpa): what it took
        // off, line by line, and whether the employee has a rate at all — a
        // rate replaces the proportional Potongan Alpa, a missing one keeps it.
        /** @var list<array{name: string, rate: float, days: int, amount: float}> $absentDayCuts */
        $absentDayCuts = [];

        // Per Hari Tepat Waktu lines: the band each one's day count fell in.
        /** @var list<array{name: string, days: int, rate: float, min_days: int|null, max_days: int|null, amount: float}> $onTimeAllowances */
        $onTimeAllowances = [];
        $hasAbsentDayRate = false;

        $salaryComponents = EmployeeSalaryComponent::forTenant($tenantId)
            ->where('employee_id', $employee->id)
            ->inForce()
            ->effectiveOn($period->end_date)
            ->with('component')
            ->get();

        $masterComponents = $master !== null
            ? SalaryMasterComponent::query()
                ->where('salary_master_id', $master->id)
                ->where('included', true)
                ->with(['component', 'tiers'])
                ->get()
            : collect();

        $tierMasterIds = $salaryComponents
            ->filter(fn (EmployeeSalaryComponent $row): bool => $row->component?->calc_basis === PayrollComponent::BASIS_PER_ON_TIME_DAY && $row->salary_master_id !== null)
            ->pluck('salary_master_id')
            ->map(fn ($id): int => (int) $id)
            ->reject(fn (int $id): bool => $master !== null && $id === (int) $master->id)
            ->unique()
            ->values();

        $extraTierRows = $tierMasterIds->isEmpty()
            ? collect()
            : SalaryMasterComponent::query()
                ->whereIn('salary_master_id', $tierMasterIds)
                ->where('included', true)
                ->with('tiers')
                ->get()
                ->keyBy(fn (SalaryMasterComponent $row): string => $row->salary_master_id.':'.$row->payroll_component_id);

        $masterTiersByComponent = $masterComponents->keyBy('payroll_component_id');

        $salarySources = $salaryComponents->map(fn (EmployeeSalaryComponent $row): array => [
            'id' => $row->id,
            'component_id' => $row->payroll_component_id,
            'component' => $row->component?->code,
            'amount' => (float) $row->amount,
            'salary_master_id' => $row->salary_master_id,
            'is_bpjs_exempt' => (bool) $row->is_bpjs_exempt,
            'effective_start_date' => $row->effective_start_date?->toDateString(),
            'effective_end_date' => $row->effective_end_date?->toDateString(),
            'change_set_id' => $row->salary_change_set_id,
        ])->values()->all();

        // Component ids already paid, so a Master Gaji checklist does not
        // double-count a component already sourced from salary/position rows.
        $handledComponentIds = [];

        foreach ($salaryComponents as $salaryComponent) {
            $component = $salaryComponent->component;

            if ($component === null) {
                continue;
            }

            // A component switched off in Master Komponen stops being paid —
            // otherwise "Nonaktifkan" changes nothing on a payslip.
            if (! $this->componentIsActive($component)) {
                continue;
            }

            if ($suppressFlatOvertime && $component->calc_basis === 'per_overtime_hour') {
                continue;
            }

            $handledComponentIds[$component->id] = true;

            if ($component->calc_basis === 'per_overtime_hour') {
                $hasCustomOvertime = true;
            }

            if (! $attendanceCutOffPassed && in_array($component->calc_basis, self::DAY_EARNED_BASES, true)) {
                $deferredAttendance[] = (string) $component->name;

                continue;
            }

            if (BasicWageComponent::matches($component->code) && $component->calc_basis === 'per_present_day') {
                $basicFollowsAttendance = true;
            }

            $rowMasterId = $salaryComponent->salary_master_id !== null ? (int) $salaryComponent->salary_master_id : null;
            $rowTiers = ($rowMasterId !== null && ($master === null || $rowMasterId !== (int) $master->id))
                ? ($extraTierRows->get($rowMasterId.':'.$component->id)?->tiers ?? collect())
                : ($masterTiersByComponent->get($component->id)?->tiers ?? collect());

            if ($component->basis_type !== null) {
                [$amount, $proratable] = $this->derivedComponentAmount($component, $employee, (float) $salaryComponent->amount, $presentDays, $overtimeHours, $tenantId, $period->end_date, $absentDays);
                $amount = $this->onTimeAllowance($component, $rowTiers, $countTierDays, $amount, $onTimeAllowances);
                $this->trackAbsentDayCut($component, (float) $salaryComponent->amount, $absentDays, $amount, $absentDayCuts, $hasAbsentDayRate);
                $this->collectComponent($component, $amount, $proratable, $earnings, $deductions, $basic, $overtimeBasis, $bpjsBasis, $hasBpjsBaseComponent, (bool) $salaryComponent->is_bpjs_exempt);
            } else {
                $amount = $this->amountForBasis(
                    (float) $salaryComponent->amount,
                    $component->calc_basis,
                    $presentDays,
                    $overtimeHours,
                    $this->percentageBase($component, $employee, $tenantId, $period->end_date),
                    $absentDays,
                );
                $amount = $this->onTimeAllowance($component, $rowTiers, $countTierDays, $amount, $onTimeAllowances);
                $this->trackAbsentDayCut($component, (float) $salaryComponent->amount, $absentDays, $amount, $absentDayCuts, $hasAbsentDayRate);
                $proratable = ! in_array($component->calc_basis, PayrollComponent::ATTENDANCE_BASES, true);

                $this->collectComponent($component, $amount, $proratable, $earnings, $deductions, $basic, $overtimeBasis, $bpjsBasis, $hasBpjsBaseComponent, (bool) $salaryComponent->is_bpjs_exempt);
            }
        }

        // Master Gaji (BPR manual 1.2.1): pay every component checked into the
        // employee's assigned salary template that a per-employee salary row has
        // not already overridden. Each component's amount is the template's own
        // nominal (falling back to its dasar perhitungan / Nilai Komponen
        // mapping); the template's prorate flag governs mid-period scaling.
        if ($master !== null) {
            foreach ($masterComponents as $masterComponent) {
                $component = $masterComponent->component;

                if ($component === null || isset($handledComponentIds[$component->id])) {
                    continue;
                }

                if ($suppressFlatOvertime && $component->calc_basis === 'per_overtime_hour') {
                    continue;
                }

                if (! $this->componentIsActive($component)) {
                    continue;
                }

                $handledComponentIds[$component->id] = true;

                if ($component->calc_basis === 'per_overtime_hour') {
                    $hasCustomOvertime = true;
                }

                if (! $attendanceCutOffPassed && in_array($component->calc_basis, self::DAY_EARNED_BASES, true)) {
                    $deferredAttendance[] = (string) $component->name;

                    continue;
                }

                if ($component->basis_type !== null) {
                    [$amount] = $this->derivedComponentAmount($component, $employee, (float) $masterComponent->amount, $presentDays, $overtimeHours, $tenantId, $period->end_date, $absentDays);
                } else {
                    // The template's nominal is the only source. There is no
                    // fallback: a component checked into a template with no
                    // figure is worth nothing, because the alternative — reading
                    // some other table — is payroll paying a number nobody
                    // assigned on this screen.
                    $base = (float) $masterComponent->amount;

                    $amount = $this->amountForBasis(
                        $base,
                        $component->calc_basis,
                        $presentDays,
                        $overtimeHours,
                        $this->percentageBase($component, $employee, $tenantId, $period->end_date),
                        $absentDays,
                    );
                }

                $amount = $this->onTimeAllowance($component, $masterComponent->tiers, $countTierDays, $amount, $onTimeAllowances);
                $this->trackAbsentDayCut($component, (float) $masterComponent->amount, $absentDays, $amount, $absentDayCuts, $hasAbsentDayRate);

                // is_prorate scales the amount now by the master's Jumlah Hari /
                // Perhitungan Hari factor; otherwise a fixed monthly component is
                // still prorated by the mid-period (join/resign) factor below, and
                // per-day/per-hour components are already scaled by their count.
                $attendanceBased = in_array($component->calc_basis, PayrollComponent::ATTENDANCE_BASES, true);
                $proratable = ! $masterComponent->is_prorate && ! $attendanceBased;

                if ($masterComponent->is_prorate && ! $attendanceBased && $masterProrateFactor !== null) {
                    $amount = round($amount * $masterProrateFactor);
                    $proratable = false;

                    // Prorated by the present-day count, the basic already
                    // leaves an Alpa day unpaid — docking it again would
                    // charge the same day twice.
                    if (BasicWageComponent::matches($component->code)
                        && ! in_array($this->masterDayRule($master)['basis'], ['hari_kalender', 'hari_kerja'], true)) {
                        $basicFollowsAttendance = true;
                    }
                }

                if (BasicWageComponent::matches($component->code) && $component->calc_basis === 'per_present_day') {
                    $basicFollowsAttendance = true;
                }

                $this->collectComponent($component, $amount, $proratable, $earnings, $deductions, $basic, $overtimeBasis, $bpjsBasis, $hasBpjsBaseComponent, (bool) $masterComponent->is_bpjs_exempt, ! ($masterComponent->is_prorate && $masterProrateFactor !== null));
            }
        }

        // Approved manual pay corrections (Koreksi Gaji) dated in this period —
        // added as flat, non-prorated earning/deduction lines.
        if ($period->start_date !== null && $period->end_date !== null) {
            $corrections = PayrollCorrection::forTenant($tenantId)
                ->where('employee_id', $employee->id)
                ->where('status', 'approved')
                ->whereBetween('correction_date', [$period->start_date->toDateString(), $period->end_date->toDateString()])
                ->get();

            foreach ($corrections as $correction) {
                $name = 'Koreksi: '.$correction->reason;
                $amount = (float) $correction->amount;

                if ($correction->type === 'deduction') {
                    $deductions[] = ['name' => $name, 'amount' => $amount];
                } else {
                    $earnings[] = ['name' => $name, 'amount' => $amount, 'proratable' => false, 'taxable' => false];
                }
            }
        }

        // Rapel (retroactive salary adjustment): the monthly (new − old) nominal
        // difference back-paid for every whole month elapsed since it took effect
        // (UAT: selisih gaji masa lalu = komponen adjustment periode berjalan).
        // Posted once, in the period whose window contains its posting date, and
        // taxable as salary; a negative difference lands as a deduction.
        if ($period->start_date !== null && $period->end_date !== null) {
            $rapels = SalaryRapel::forTenant($tenantId)
                ->where('employee_id', $employee->id)
                ->where('status', 'approved')
                ->whereBetween('posting_date', [$period->start_date->toDateString(), $period->end_date->toDateString()])
                ->with('component:id,name')
                ->get();

            foreach ($rapels as $rapel) {
                $effectiveStart = $rapel->effective_from?->copy()->startOfMonth();
                $periodStart = $period->start_date->copy()->startOfMonth();

                // Whole months of back-pay owed before the current period.
                $months = $effectiveStart !== null && $effectiveStart->lt($periodStart)
                    ? $effectiveStart->diffInMonths($periodStart)
                    : 0;

                if ($months <= 0) {
                    continue;
                }

                $total = round(((float) $rapel->new_amount - (float) $rapel->old_amount) * $months);

                if ($total === 0.0) {
                    continue;
                }

                $label = 'Rapel: '.($rapel->component?->name ?? $rapel->label ?? 'Gaji');

                if ($total < 0) {
                    $deductions[] = ['name' => $label, 'amount' => abs($total)];
                } else {
                    $earnings[] = ['name' => $label, 'amount' => $total, 'proratable' => false, 'taxable' => true];
                }
            }
        }

        // Insentif: only rows an approver signed off for this period, one line
        // per scheme. The unique key on (scheme, employee, period) is what keeps
        // a re-run from paying the same incentive twice — the rows are read,
        // never created, here. Its payslip name follows the scheme's component
        // so the taxable/BPJS treatment is the component's, not a guess.
        $incentives = IncentiveCalculation::forTenant($tenantId)
            ->where('employee_id', $employee->id)
            ->where('payroll_period_id', $period->id)
            ->payable()
            ->with('scheme.component:id,name,is_taxable,is_bpjs_base')
            ->get();

        foreach ($incentives as $incentive) {
            $amount = (float) $incentive->amount;

            if ($amount <= 0.0) {
                continue;
            }

            $component = $incentive->scheme?->component;
            $label = $component?->name ?? ('Insentif: '.($incentive->scheme?->name ?? 'Lainnya'));

            $earnings[] = [
                'name' => $label,
                'amount' => $amount,
                // An incentive is earned for the period as a whole; a mid-period
                // joiner is prorated by the scheme itself, not again here.
                'proratable' => false,
                'taxable' => $component === null || (bool) $component->is_taxable,
            ];

            if ($component !== null && (bool) $component->is_bpjs_base) {
                $hasBpjsBaseComponent = true;
                $bpjsBasis += $amount;
            }
        }

        $incentiveSnapshot = $incentives
            ->map(fn (IncentiveCalculation $row): array => [
                'incentive_calculation_id' => $row->id,
                'scheme' => $row->scheme?->code,
                'amount' => (float) $row->amount,
                'status' => $row->status,
                'measured_value' => (float) $row->measured_value,
            ])
            ->values()
            ->all();

        // Capture the full monthly figures before proration: the overtime rate is
        // built from a whole month's wage even when the month itself is partial.
        $fullBasic = $basic;
        $fullEarnings = (float) array_sum(array_column($earnings, 'amount'));

        // Prorate fixed earnings for mid-period joiners/leavers so a resigning
        // employee is still paid — proportionally — for their final month.
        $factor = $this->prorationFactor($employee, $period);

        if ($factor < 1.0) {
            foreach ($earnings as $index => $row) {
                if ($row['proratable']) {
                    $earnings[$index]['amount'] = round($row['amount'] * $factor);
                }
            }

            $basic = round($basic * $factor);
            // The contribution follows the wage actually paid, as the basic
            // wage already did before the base became configurable.
            $bpjsBasis = round($bpjsBasis * $factor);
        }

        // BPJS is a monthly contribution on a monthly wage, whatever the cycle.
        $bpjsBasic = $basic;

        // A weekly or biweekly period pays its share of the month's fixed
        // money: the calendar days it covers in each month, over that month's
        // length. The periods that tile a month add up to exactly one month.
        $cycleShare = $this->cycleShare($period);

        if ($cycleShare < 1.0) {
            foreach ($earnings as $index => $row) {
                if ($row['per_month'] ?? false) {
                    $earnings[$index]['amount'] = round($row['amount'] * $cycleShare);
                }
            }

            foreach ($deductions as $index => $row) {
                if ($row['per_month'] ?? false) {
                    $deductions[$index]['amount'] = round($row['amount'] * $cycleShare);
                }
            }

            $basic = (float) array_sum(array_map(
                static fn (array $row): float => ($row['is_basic'] ?? false) ? (float) $row['amount'] : 0.0,
                $earnings,
            ));
        }

        // Monthly obligations — BPJS and loan instalments — are charged once a
        // month, in the period that opens it (the one holding the 1st).
        $chargesMonthlyObligations = $this->opensItsMonth($period);

        // Statutory overtime pay (PP 35/2021): the basis is Gaji Pokok plus the
        // allowances checked into "Komponen Overtime", floored at 75% of monthly
        // earnings, divided by 173 for an hourly wage and multiplied per the
        // tenant's rate table. Skipped when the tenant already models overtime as
        // a position component.
        $overtimeSnapshot = null;

        // "Tabel golongan gaji" on the Master Gaji: a flat rupiah per payable
        // hour, chosen by the employee's full basic wage. A wage below the
        // table's first row has no band and falls back to the statutory
        // method, so nobody is paid less than the law's floor by omission.
        $overtimeBand = ! $hasCustomOvertime
            && $overtimeRecords->isNotEmpty()
            && $master?->overtime_calc_method === SalaryMaster::OVERTIME_SALARY_BAND
                ? OvertimeSalaryBand::forBasic($tenantId, $fullBasic)
                : null;

        if ($overtimeBand !== null) {
            $hourlyRate = (float) $overtimeBand->hourly_rate;
            $overtimePay = round($hourlyRate * $overtimeHours);

            if ($overtimePay > 0) {
                $earnings[] = ['name' => 'Lembur', 'amount' => $overtimePay, 'proratable' => false, 'taxable' => true];

                $overtimeSnapshot = [
                    'method' => SalaryMaster::OVERTIME_SALARY_BAND,
                    'basis' => round($fullBasic),
                    'band_min_basic' => (float) $overtimeBand->min_basic,
                    'hourly_rate' => $hourlyRate,
                    'hours' => $overtimeHours,
                    'requested_hours' => (float) $overtimeRecords->sum('hours'),
                ];
            }
        } elseif (! $hasCustomOvertime && $overtimeRecords->isNotEmpty()) {
            $policy = OvertimeRules::policyFor($tenantId);

            // No component is flagged as overtime basis yet: fall back to the
            // basic wage rather than paying nothing.
            $configuredBasis = $overtimeBasis > 0.0 ? $overtimeBasis : $fullBasic;

            $resolved = OvertimeRules::basisFor(
                $configuredBasis,
                $fullEarnings,
                (float) $policy->fixed_basis_min_ratio,
            );

            $divisor = max(1, (int) $policy->hours_divisor);
            $rates = OvertimeRules::ratesFor($tenantId);
            $overtimePay = $this->computeOvertimePay($resolved['basis'], $overtimeRecords, $rates, $divisor);

            if ($overtimePay > 0) {
                $earnings[] = ['name' => 'Lembur', 'amount' => $overtimePay, 'proratable' => false, 'taxable' => true];

                $overtimeSnapshot = [
                    'basis' => round($resolved['basis']),
                    'basis_floored' => $resolved['floored'],
                    'hourly_rate' => round($resolved['basis'] / $divisor),
                    'divisor' => $divisor,
                    'hours' => $overtimeHours,
                    'requested_hours' => (float) $overtimeRecords->sum('hours'),
                ];
            }
        }

        $gross = (float) array_sum(array_column($earnings, 'amount'));

        // Taxable base = only earnings flagged taxable (manual "Perhitungan Pajak").
        $taxableGross = (float) array_sum(array_map(
            static fn (array $row): float => ($row['taxable'] ?? true) ? (float) $row['amount'] : 0.0,
            $earnings,
        ));

        // Denda Alpa: the tenant's own fine for the period's Alpa days (Sanksi
        // Absensi). A band set to stand in for the proportional cut replaces
        // Potongan Alpa below, so the same day is never charged twice.
        $absenceFine = $this->absenceFineFor($employee, $tenantId, $absentDays);

        // Potongan Alpa: only applied when an active Denda Alpa rule covers
        // the employee's Alpa count (either in proportional mode, or a fine
        // band that keeps proration alongside the fine).
        $absence = $this->absenceDeduction(
            $employee,
            $tenantId,
            $attendanceRange,
            $master,
            $fullBasic,
            $basic,
            $basicFollowsAttendance,
            $hasAbsentDayRate,
            $absenceFine,
        );

        if ($absence !== null && $absence['amount'] > 0) {
            $deductions[] = [
                'name' => "Potongan Alpa ({$absence['days']} hari)",
                'amount' => $absence['amount'],
            ];

            $taxableGross = max(0.0, $taxableGross - $absence['amount']);
        }

        // The per-person cut stands in for Potongan Alpa, so it is treated the
        // same way: pay never earned, off the PPh 21 base too.
        $absentDayCutTotal = (float) array_sum(array_column($absentDayCuts, 'amount'));

        if ($absentDayCutTotal > 0) {
            $taxableGross = max(0.0, $taxableGross - $absentDayCutTotal);
        }

        // Recurring loan installments deducted from take-home pay.
        [$recurring, $loanIds] = $chargesMonthlyObligations
            ? $this->recurringDeductions($employee, $tenantId)
            : [[], []];

        foreach ($recurring as $line) {
            $deductions[] = $line;
        }

        // Attendance fines the tenant's own penalty tiers produced, read over
        // the same window the attendance itself was counted in — a fine dated
        // outside this month's cut-off belongs to another payslip.
        $fine = $this->attendanceFineFor($employee, $tenantId, $attendanceRange);

        if ($fine['amount'] > 0) {
            $deductions[] = [
                'name' => 'Denda Absensi'.($fine['count'] > 1 ? " ({$fine['count']}x)" : ''),
                'amount' => $fine['amount'],
            ];
        }

        // A fine is a charge on pay earned, not pay never earned: unlike
        // Potongan Alpa it leaves the PPh 21 base where it was.
        if ($absenceFine !== null && $absenceFine['amount'] > 0) {
            $deductions[] = [
                'name' => "Denda Alpa ({$absenceFine['days']} hari)",
                'amount' => $absenceFine['amount'],
            ];
        }

        // Statutory deductions computed from internal config (no external API).
        // Ahead of the tax, not after it: the company's JKK/JKM/Kesehatan
        // premiums are the employee's income, so PPh 21 cannot be worked out
        // until they are known.
        // The contribution base: the components flagged "ikut basis BPJS", or
        // the basic wage when nothing is flagged. An employee's separately
        // reported wage still overrides both, inside computeBpjs().
        $bpjs = $chargesMonthlyObligations ? $this->computeBpjs(
            $employee,
            $tenantId,
            match (true) {
                $bpjsBasis > 0 => $bpjsBasis,
                $hasBpjsBaseComponent => 0.0,
                $bpjsBasic > 0 => $bpjsBasic,
                default => $gross,
            },
            $period->end_date,
        ) : [
            'employee' => 0.0,
            'company' => 0.0,
            'taxable_company' => 0.0,
            'deductible_employee' => 0.0,
            'snapshot' => ['charged_in_month_opening_period' => true],
        ];

        // PMK 168/2023 counts the company's JKK/JKM/Kesehatan premium as the
        // employee's income, so it joins the TER base. A tenant whose payroll
        // desk withholds on the salary alone switches it off in BPJS & Pajak;
        // the premium is then reported but not taxed monthly.
        $employerPremiumIsTaxable = $this->employerPremiumIsTaxable($tenantId);
        $employerPremium = $employerPremiumIsTaxable
            ? (float) ($bpjs['taxable_company'] ?? 0.0)
            : 0.0;

        $taxableGross += $employerPremium;

        // December (or the employee's final tax month) reconciles the year against
        // the progressive Pasal 17 tariff — but only for subjects that withhold
        // monthly via TER (pegawai tetap / PNS). Every other subject (komisaris,
        // pegawai tidak tetap, bukan pegawai, peserta, mantan pegawai) is taxed
        // per masa pajak with no annual reconciliation.
        $pph21 = ($this->isFinalTaxMonth($employee, $period)
            && Pph21Calculator::needsAnnualReconciliation($this->taxSubjectOf($employee, $tenantId)))
            ? $this->computeAnnualPph21($employee, $tenantId, $period, $taxableGross, (float) ($bpjs['deductible_employee'] ?? 0.0))
            : $this->computePph21($employee, $tenantId, $taxableGross, $period);

        foreach ($this->bpjsEmployeeLines($bpjs) as $bpjsLine) {
            $deductions[] = $bpjsLine + ['statutory' => true];
        }

        if ($pph21['amount'] > 0) {
            $deductions[] = ['name' => 'PPh 21', 'amount' => $pph21['amount'], 'statutory' => true];
        } elseif ($pph21['amount'] < 0) {
            // A negative balance is over-withholding handed back: a deduction
            // line with a negative amount, so the payslip shows the refund
            // where the tax normally sits and the net rises by it.
            $deductions[] = [
                'name' => 'Pengembalian PPh 21 (lebih potong)',
                'amount' => $pph21['amount'],
                'statutory' => true,
            ];
        }

        ['deductions' => $deductions, 'loan_ids' => $loanIds, 'uncollected' => $uncollected]
            = $this->capDeductionsAtGross($deductions, $gross, $loanIds);

        $deduction = (float) array_sum(array_column($deductions, 'amount'));

        return [
            'earnings' => array_map(
                static fn (array $row): array => ['name' => $row['name'], 'amount' => $row['amount']],
                $earnings,
            ),
            'deductions' => array_map(
                static function (array $row): array {
                    unset($row['per_month'], $row['statutory']);

                    return $row;
                },
                $deductions,
            ),
            // Deductions the pay could not cover this month, by line.
            'uncollected_deductions' => $uncollected,
            'gross' => $gross,
            'deduction' => $deduction,
            'net' => $gross - $deduction,
            'present_days' => $presentDays,
            // Alpa days in the window and what they cost, or why nothing was
            // docked for them — null when there were none.
            'absence' => $absence,
            // The Denda Alpa band that priced the period's Alpa days, or null.
            'absence_fine' => $absenceFine,
            // The per-person Per Hari Alpa lines and the days behind each.
            'absent_day_cuts' => $absentDayCuts,
            // Per Hari Tepat Waktu: the days counted and the band each line used.
            'on_time_days' => $onTimeDays,
            'on_time_allowances' => $onTimeAllowances,
            // Which cut-off the per-day attendance allowance waits for, whether
            // it has closed, and the component lines held back while it has not.
            'attendance_cut_off' => [
                'start' => $attendanceRange[0] ?? null,
                'end' => $attendanceCutOffEnd,
                'settled' => $attendanceCutOffPassed,
                'deferred' => array_values(array_unique($deferredAttendance)),
            ],
            'overtime_hours' => $overtimeHours,
            'overtime_snapshot' => $overtimeSnapshot,
            // Requested vs actual vs payable for every approved request in the
            // window — the audit trail behind the overtime line.
            'overtime_records' => $overtimeAudit,
            // Which approved incentives were paid into this payslip.
            'incentives' => $incentiveSnapshot,
            // Which cut-off and pay date the employee's Mapping Payday group
            // produced, so the configuration is legible from the payslip.
            'payday_snapshot' => $payday !== null ? [
                'name' => $payday->name,
                'pay_label' => $payday->payLabel(),
                // A weekly group is paid on its period's own pay date.
                'pay_date' => $period->end_date !== null && ! $payday->isPaidByPeriod()
                    ? $payday->payDateFor($period->end_date->copy())->toDateString()
                    : null,
                'cut_off' => $payday->cutOffLabel(),
                'window' => $attendanceRange,
            ] : null,
            'salary_sources' => $salarySources,
            'salary_master_id' => $effectiveMasterId,
            'proration_factor' => $factor,
            // The share of a month's fixed money a weekly or biweekly period
            // pays (1 for a monthly one).
            'cycle_share' => round($cycleShare, 6),
            'loan_ids' => $loanIds,
            'basic' => $basic,
            'bpjs_employee' => $bpjs['employee'],
            'bpjs_company' => $bpjs['company'],
            'bpjs_snapshot' => $bpjs['snapshot'],
            'pph21' => $pph21['amount'],
            'tax_snapshot' => $pph21['snapshot'],
            // Kept per month so December can add up the same measure it charged
            // on all year, rather than re-deriving it from the payslip gross.
            'taxable_gross' => $taxableGross,
            // The slice of the company's premium that entered the TER base —
            // zero when the tenant taxes the salary alone.
            'tax_employer_premium' => $employerPremium,
            'tax_deductible_premium' => (float) ($bpjs['deductible_employee'] ?? 0.0),
        ];
    }

    /** The cycle a period pays: monthly unless it says otherwise. */
    private function periodCycle(PayrollPeriod $period): string
    {
        return $period->cycle ?? Payday::CYCLE_MONTHLY;
    }

    /**
     * The share of a month's fixed money a period pays: 1 for a monthly
     * period, otherwise the calendar days it covers in each month over that
     * month's length — 7/31 for a week of March, 2/31 + 5/30 for 30 March to
     * 5 April. The periods that tile a month add up to exactly 1.
     */
    private function cycleShare(PayrollPeriod $period): float
    {
        if ($this->periodCycle($period) === Payday::CYCLE_MONTHLY
            || $period->start_date === null
            || $period->end_date === null) {
            return 1.0;
        }

        $share = 0.0;
        $cursor = $period->start_date->copy()->startOfDay();
        $end = $period->end_date->copy()->startOfDay();

        while ($cursor->lte($end)) {
            $monthEnd = $cursor->copy()->endOfMonth()->startOfDay();
            $sliceEnd = $monthEnd->lt($end) ? $monthEnd : $end;
            $share += ($cursor->diffInDays($sliceEnd) + 1) / $cursor->daysInMonth;
            $cursor = $sliceEnd->copy()->addDay();
        }

        // Unrounded: 7/31 of 3.100.000 must come out as 700.000, not a
        // rupiah short because the share was cut to six places.
        return $share;
    }

    /**
     * Whether the period charges the month's BPJS and loan instalments: every
     * monthly period, and the weekly or biweekly one holding the 1st of the
     * month its end date falls in — fixed by the dates alone, so it does not
     * depend on which weeks have been created yet.
     */
    private function opensItsMonth(PayrollPeriod $period): bool
    {
        if ($this->periodCycle($period) === Payday::CYCLE_MONTHLY
            || $period->start_date === null
            || $period->end_date === null) {
            return true;
        }

        return $period->start_date->lte($period->end_date->copy()->startOfMonth());
    }

    /**
     * Employees whose pay should be computed for the period: everyone active,
     * plus anyone whose resignation falls inside the period (final-month pay).
     * Excludes those who joined after the period or left before it started.
     *
     * @return \Illuminate\Database\Eloquent\Collection<int, Employee>
     */
    /**
     * Keep the take-home pay from going below zero.
     *
     * A month with little or no pay (unpaid leave, a late join, no salary set
     * up yet) can carry more deductions than earnings: a late fine on a zero
     * salary left a payslip of minus Rp20.000, which no bank transfer can pay.
     * The shortfall is taken off the deductions that can wait, latest first:
     * fines, then recurring and component cuts. A loan instalment is never
     * split, so it is skipped whole and its loan stays unadvanced — the
     * instalment falls due again next month. BPJS and PPh 21 are never
     * reduced: they are reported and remitted on their own totals.
     *
     * @param  list<array<string, mixed>>  $deductions
     * @param  list<int>  $loanIds
     * @return array{deductions: list<array<string, mixed>>, loan_ids: list<int>, uncollected: list<array{name: string, amount: float}>}
     */
    private function capDeductionsAtGross(array $deductions, float $gross, array $loanIds): array
    {
        $shortfall = round((float) array_sum(array_column($deductions, 'amount')) - $gross, 2);

        if ($shortfall <= 0) {
            return ['deductions' => $deductions, 'loan_ids' => $loanIds, 'uncollected' => []];
        }

        $uncollected = [];

        for ($index = count($deductions) - 1; $index >= 0 && $shortfall > 0; $index--) {
            $line = $deductions[$index];
            $amount = (float) $line['amount'];

            if (($line['statutory'] ?? false) || $amount <= 0) {
                continue;
            }

            $loanId = $line['loan_id'] ?? null;
            $forgone = $loanId !== null ? $amount : min($amount, $shortfall);

            if ($loanId !== null) {
                $loanIds = array_values(array_filter($loanIds, fn (int $id): bool => $id !== (int) $loanId));
            }

            $deductions[$index]['amount'] = round($amount - $forgone, 2);
            $deductions[$index]['uncollected'] = $forgone;
            $uncollected[] = ['name' => (string) $line['name'], 'amount' => $forgone];
            $shortfall = round($shortfall - $forgone, 2);
        }

        $deductions = array_values(array_filter(
            $deductions,
            static fn (array $line): bool => (float) $line['amount'] !== 0.0 || ! isset($line['uncollected']),
        ));

        return ['deductions' => $deductions, 'loan_ids' => $loanIds, 'uncollected' => array_reverse($uncollected)];
    }

    private function payableEmployees(int $tenantId, PayrollPeriod $period): \Illuminate\Database\Eloquent\Collection
    {
        $start = $period->start_date?->toDateString();
        $end = $period->end_date?->toDateString();

        if ($start === null || $end === null) {
            return Employee::forTenant($tenantId)->where('status', 'active')->onPayrollCycle($this->periodCycle($period))->get();
        }

        return Employee::forTenant($tenantId)
            // Only the employees paid on this period's cycle: a weekly crew is
            // not in the monthly run, and office staff are not in a weekly one.
            ->onPayrollCycle($this->periodCycle($period))
            // Joined on or before the period ends.
            ->where(fn ($query) => $query->whereNull('join_date')->orWhere('join_date', '<=', $end))
            // Did not leave before the period starts (so the final month is paid).
            ->where(fn ($query) => $query->whereNull('resign_date')->orWhere('resign_date', '>=', $start))
            // Still active, or a leaver whose resignation is dated (covers those
            // already flipped to inactive once their last working day passed).
            ->where(fn ($query) => $query->where('status', 'active')->orWhereNotNull('resign_date'))
            ->get();
    }

    /**
     * Fraction of the period an employee actually worked (1.0 = whole period),
     * based on the overlap of their join/resign dates with the period window.
     */
    private function prorationFactor(Employee $employee, PayrollPeriod $period): float
    {
        if ($period->start_date === null || $period->end_date === null) {
            return 1.0;
        }

        $periodStart = $period->start_date->copy()->startOfDay();
        $periodEnd = $period->end_date->copy()->startOfDay();

        $workStart = $employee->join_date !== null && $employee->join_date->gt($periodStart)
            ? $employee->join_date->copy()->startOfDay()
            : $periodStart;

        $workEnd = $employee->resign_date !== null && $employee->resign_date->lt($periodEnd)
            ? $employee->resign_date->copy()->startOfDay()
            : $periodEnd;

        if ($workEnd->lt($workStart)) {
            return 0.0;
        }

        $calendarDays = $periodStart->diffInDays($periodEnd) + 1;
        $workedDays = $workStart->diffInDays($workEnd) + 1;

        if ($calendarDays <= 0) {
            return 1.0;
        }

        return min(1.0, $workedDays / $calendarDays);
    }

    /**
     * Compute statutory overtime pay (PP 35/2021) across the approved records.
     *
     * Each record is paid on its own — the multiplier resets at the start of
     * every overtime stretch — and against the band its day type selects, so a
     * Sunday is not paid at workday rates.
     *
     * @param  Collection<int, OvertimeRequest>  $records
     * @param  array<string, list<array{from: int, to: int|null, multiplier: float}>>  $rates
     */
    private function computeOvertimePay(float $monthlyWage, Collection $records, array $rates, int $divisor): float
    {
        if ($monthlyWage <= 0) {
            return 0.0;
        }

        // Rounded to whole rupiah before the multipliers are applied: wages are
        // paid in rupiah, and the setup documentation works its example the
        // same way (12.350.000 ÷ 173 = 71.387, then × the multiplier).
        $hourlyRate = round($monthlyWage / max(1, $divisor));
        $total = 0.0;

        foreach ($records as $record) {
            // Payable, not requested: attendance has already capped this.
            $hours = (float) ($record->payable_hours ?? 0);

            if ($hours <= 0) {
                continue;
            }

            $dayType = OvertimeRules::normaliseDayType($record->day_type);
            $total += $hourlyRate * OvertimeRules::multiplierFor($rates, $dayType, $hours);
        }

        return round($total);
    }

    /**
     * Build recurring loan deduction lines for the employee and the source loan
     * ids so the finalize step can advance their installments.
     *
     * Cash advances are deliberately absent: they are an operational float
     * accounted for with receipts through a settlement, never docked from pay.
     *
     * @return array{0: list<array{name: string, amount: float, loan_id: int}>, 1: list<int>}
     */
    private function recurringDeductions(Employee $employee, int $tenantId): array
    {
        $lines = [];
        $loanIds = [];

        $loans = Loan::forTenant($tenantId)
            ->where('employee_id', $employee->id)
            ->where('status', 'approved')
            ->get();

        foreach ($loans as $loan) {
            $remaining = (int) $loan->tenor_months - (int) $loan->paid_installments;

            if ($remaining > 0 && (float) $loan->monthly_installment > 0) {
                $lines[] = ['name' => 'Cicilan Pinjaman', 'amount' => (float) $loan->monthly_installment, 'loan_id' => $loan->id];
                $loanIds[] = $loan->id;
            }
        }

        return [$lines, $loanIds];
    }

    /**
     * Sum an employee's full monthly fixed wage (earnings only, no proration and
     * no attendance-variable components) — the basis for THR and severance.
     */
    private function monthlyBaseWage(Employee $employee, int $tenantId, CarbonInterface|string|null $on = null): float
    {
        $total = 0.0;
        $handledComponentIds = [];

        $salaryComponents = EmployeeSalaryComponent::forTenant($tenantId)
            ->where('employee_id', $employee->id)
            ->inForce()
            ->effectiveOn($on)
            ->with('component')
            ->get();

        foreach ($salaryComponents as $salaryComponent) {
            $component = $salaryComponent->component;

            if ($component !== null
                && $component->type !== 'deduction'
                && ! in_array($component->calc_basis, PayrollComponent::ATTENDANCE_BASES, true)) {
                $handledComponentIds[$component->id] = true;
                $total += (float) $salaryComponent->amount;
            }
        }

        $effectiveMasterId = SalaryMasterAssignment::effectiveMasterId($employee, $on);

        if ($effectiveMasterId !== null) {
            $masterComponents = SalaryMasterComponent::query()
                ->where('salary_master_id', $effectiveMasterId)
                ->where('included', true)
                ->with('component')
                ->get();

            foreach ($masterComponents as $masterComponent) {
                $component = $masterComponent->component;

                if ($component !== null
                    && ! isset($handledComponentIds[$component->id])
                    && $component->type !== 'deduction'
                    && ! in_array($component->calc_basis, PayrollComponent::ATTENDANCE_BASES, true)) {
                    $total += (float) $masterComponent->amount;
                }
            }
        }

        return $total;
    }

    /**
     * Resolve a position component amount for its attendance calculation basis.
     *
     * For a "Persentase" component the amount is a percentage, not rupiah, so
     * it only means something against the component it is a percentage of —
     * `$percentBase`, which the caller resolves for the employee.
     */
    private function amountForBasis(float $amount, ?string $calcBasis, int $presentDays, float $overtimeHours = 0.0, float $percentBase = 0.0, int $absentDays = 0): float
    {
        return match ($calcBasis) {
            PayrollComponent::BASIS_PER_PRESENT_DAY => $amount * $presentDays,
            PayrollComponent::BASIS_PER_OVERTIME_HOUR => $amount * $overtimeHours,
            PayrollComponent::BASIS_PER_ABSENT_DAY => $amount * $absentDays,
            'percentage' => round($amount / 100 * $percentBase),
            default => $amount,
        };
    }

    /**
     * A Per Hari Tepat Waktu component's line. The days are counted by the
     * component's own rules (late days, rostered shift), the band is the one
     * that count falls in, and its figure is paid per day or as the month's
     * sum. Other components keep the amount they were given. A count below the
     * first band (or no table at all) pays nothing.
     *
     * @param  Collection<int, SalaryMasterComponentTier>  $tiers
     * @param  Closure(bool, bool): int  $countDays
     * @param  list<array{name: string, days: int, rate: float, min_days: int|null, max_days: int|null, amount: float, mode: string, counts_late: bool, requires_shift: bool}>  $lines
     */
    private function onTimeAllowance(PayrollComponent $component, Collection $tiers, Closure $countDays, float $amount, array &$lines): float
    {
        if ($component->calc_basis !== PayrollComponent::BASIS_PER_ON_TIME_DAY) {
            return $amount;
        }

        $countsLate = (bool) $component->tier_counts_late;
        $requiresShift = $component->tier_requires_shift ?? true;
        $mode = $component->tier_rate_mode ?? PayrollComponent::TIER_RATE_PER_DAY;
        $days = $countDays($countsLate, (bool) $requiresShift);

        $tier = $tiers->first(fn (SalaryMasterComponentTier $band): bool => $band->covers($days));
        $rate = $tier !== null ? (float) $tier->amount : 0.0;
        $total = $mode === PayrollComponent::TIER_RATE_PER_MONTH ? round($rate) : round($rate * $days);

        $lines[] = [
            'name' => (string) $component->name,
            'days' => $days,
            'rate' => $rate,
            'min_days' => $tier?->min_days,
            'max_days' => $tier?->max_days,
            'amount' => $total,
            'mode' => $mode,
            'counts_late' => $countsLate,
            'requires_shift' => (bool) $requiresShift,
        ];

        return $total;
    }

    /**
     * Note a Per Hari Alpa component's cut: the line it produced, and whether
     * the employee has a rate at all. A rate of nothing (a person the company
     * has not priced yet) keeps the proportional Potongan Alpa in force.
     *
     * @param  list<array{name: string, rate: float, days: int, amount: float}>  $cuts
     */
    private function trackAbsentDayCut(PayrollComponent $component, float $rate, int $absentDays, float $amount, array &$cuts, bool &$hasRate): void
    {
        if ($component->calc_basis !== PayrollComponent::BASIS_PER_ABSENT_DAY || $rate <= 0) {
            return;
        }

        $hasRate = true;

        if ($amount > 0) {
            $cuts[] = ['name' => (string) $component->name, 'rate' => $rate, 'days' => $absentDays, 'amount' => $amount];
        }
    }

    /**
     * What a "Persentase" component takes its percentage of: the component it
     * points at, or Gaji Pokok when it points at nothing — the default the
     * setup documentation assumes ("Tunjangan Kinerja — % dari Gaji Pokok").
     *
     * Resolved through the same operand lookup a formula uses, so a percentage
     * reads the employee's own figure, then their Master Gaji template, then
     * the component's fixed nominal.
     */
    private function percentageBase(PayrollComponent $component, Employee $employee, int $tenantId, CarbonInterface|string|null $on = null): float
    {
        if ($component->calc_basis !== 'percentage') {
            return 0.0;
        }

        $reference = $component->percentage_of_component_id !== null
            ? PayrollComponent::forTenant($tenantId)->find($component->percentage_of_component_id)
            : BasicWageComponent::for($tenantId);

        return $this->componentOperandValue($reference, $employee, $tenantId, $on);
    }

    /**
     * Proration factor from a Master Gaji's Jumlah Hari divisor and Perhitungan
     * Hari method: worked days (present count, working days or calendar days in
     * the window) over the divisor, capped at 1. Null when no master/divisor.
     */
    private function masterProrationFactor(?SalaryMaster $master, int $presentDays, ?array $range): ?float
    {
        if ($master === null) {
            return null;
        }

        ['basis' => $basis, 'divisor' => $divisor] = $this->masterDayRule($master);

        if (! $divisor) {
            return null;
        }

        $worked = match ($basis) {
            'hari_kalender' => $range !== null ? Carbon::parse($range[0])->diffInDays(Carbon::parse($range[1])) + 1 : $presentDays,
            'hari_kerja' => $range !== null ? $this->weekdaysBetween($range[0], $range[1]) : $presentDays,
            default => $presentDays, // 'absen', 'formula' or unset
        };

        return min(1.0, $worked / $divisor);
    }

    /**
     * The Master Gaji's Perhitungan Hari basis and Jumlah Hari divisor.
     *
     * A referenced "Perhitungan Hari" method (Setting Komponen master) wins
     * over the master's inline day_calc_method/day_divisor when assigned.
     *
     * @return array{basis: string|null, divisor: int|null}
     */
    private function masterDayRule(SalaryMaster $master): array
    {
        $method = $master->day_calc_method_id !== null
            ? DayCalcMethod::forTenant($master->tenant_id)->find($master->day_calc_method_id)
            : null;

        $divisor = $method?->divisor ?? $master->day_divisor;

        return [
            'basis' => $method->basis ?? $master->day_calc_method,
            'divisor' => $divisor ? (int) $divisor : null,
        ];
    }

    /**
     * Potongan Alpa: the basic wage for each day marked Alpa in the window —
     * applied only when the tenant has configured an active Denda Alpa rule
     * that covers the employee's Alpa count (proportional mode, or a fine band
     * with replaces_proration = false).
     *
     * @param  array{0: string, 1: string}|null  $range
     * @param  array{rule_id: int, days: int, mode: string, rate: float, amount: float, min_days: int, max_days: int|null, replaces_proration: bool}|null  $absenceFine
     * @return array{days: int, amount: float, daily_rate: float, divisor: int, divisor_source: string, skipped: string|null}|null
     */
    private function absenceDeduction(Employee $employee, int $tenantId, ?array $range, ?SalaryMaster $master, float $fullBasic, float $paidBasic, bool $basicFollowsAttendance, bool $hasAbsentDayRate = false, ?array $absenceFine = null): ?array
    {
        if ($range === null) {
            return null;
        }

        $days = Attendance::forTenant($tenantId)
            ->where('employee_id', $employee->id)
            ->whereBetween('date', $range)
            ->where('status', 'absent')
            ->distinct()
            ->count('date');

        if ($days === 0) {
            return null;
        }

        $masterDivisor = $master !== null ? $this->masterDayRule($master)['divisor'] : null;
        $divisor = $masterDivisor ?? $this->weekdaysBetween($range[0], $range[1]);
        $source = $masterDivisor !== null ? 'master_gaji' : 'hari_kerja';

        $replacedByFine = $absenceFine !== null
            && $absenceFine['mode'] !== AbsencePenaltyRule::MODE_PROPORTIONAL
            && $absenceFine['replaces_proration'];

        $skipped = match (true) {
            // The company set its own per-day cut for this person: charging
            // the proportional one as well would take the same day twice.
            $hasAbsentDayRate => 'potongan_per_hari_alpa',
            // No active Denda Alpa band covers this employee's Alpa count.
            $absenceFine === null => 'aturan_denda_alpa_belum_diatur',
            // A Denda Alpa band the company set to replace the proportional cut.
            $replacedByFine => 'denda_alpa',
            $basicFollowsAttendance => 'gaji_pokok_mengikuti_kehadiran',
            $fullBasic <= 0.0 => 'tanpa_gaji_pokok',
            $divisor <= 0 => 'tanpa_pembagi',
            default => null,
        };

        $dailyRate = $divisor > 0 ? round($fullBasic / $divisor, 2) : 0.0;
        $amount = $skipped === null ? min($paidBasic, round($dailyRate * $days)) : 0.0;

        return [
            'days' => $days,
            'amount' => max(0.0, $amount),
            'daily_rate' => $dailyRate,
            'divisor' => $divisor,
            'divisor_source' => $source,
            'skipped' => $skipped,
        ];
    }

    /**
     * Denda Alpa: the Sanksi Absensi band that covers the employee's Alpa days
     * in the period, and what it charges — per Alpa day, or once for the
     * period. Null when there was no Alpa or no band covers the count.
     *
     * @return array{rule_id: int, days: int, mode: string, rate: float, amount: float, min_days: int, max_days: int|null, replaces_proration: bool}|null
     */
    private function absenceFineFor(Employee $employee, int $tenantId, int $absentDays): ?array
    {
        if ($absentDays < 1) {
            return null;
        }

        $band = AbsencePenaltyRule::match(AbsencePenaltyRule::bandsFor($tenantId, $employee->id), $absentDays);

        if ($band === null) {
            return null;
        }

        return [
            'rule_id' => $band->id,
            'days' => $absentDays,
            'mode' => $band->mode,
            'rate' => (float) $band->amount,
            'amount' => $band->fineFor($absentDays),
            'min_days' => $band->min_days,
            'max_days' => $band->max_days,
            'replaces_proration' => $band->replaces_proration,
        ];
    }

    /**
     * Count Mon–Fri days in an inclusive date range.
     */
    private function weekdaysBetween(string $start, string $end): int
    {
        $cursor = Carbon::parse($start);
        $last = Carbon::parse($end);
        $count = 0;

        while ($cursor->lte($last)) {
            if (! $cursor->isWeekend()) {
                $count++;
            }

            $cursor = $cursor->addDay();
        }

        return $count;
    }

    /**
     * Resolve a component amount from its "Dasar Perhitungan" (BPR manual 1.2.2)
     * when a basis_type is configured. Returns [amount, proratable].
     *
     *   - fixed   : the employee's own nominal — their salary row, or the
     *               Master Gaji template it was copied from — x attendance
     *               calc_basis. Master Komponen holds no rupiah figure: two
     *               places to type a nominal means payroll can pay a number
     *               nobody assigned, which is exactly what it used to do when
     *               this read `basis_value`. A Persentase component is the one
     *               exception: its number is a percent, not rupiah, so it stays
     *               on the component.
     *   - tabel   : the Nilai Komponen mapping value (fallback to the attachment
     *               amount) x attendance calc_basis
     *   - formula : the evaluated Master Formula (already a full value; not
     *               re-multiplied by the attendance basis, not outer-prorated)
     *
     * @return array{0: float, 1: bool}
     */
    private function derivedComponentAmount(PayrollComponent $component, Employee $employee, float $attachmentAmount, int $presentDays, float $overtimeHours, int $tenantId, CarbonInterface|string|null $on = null, int $absentDays = 0): array
    {
        $attendanceBasis = PayrollComponent::ATTENDANCE_BASES;
        $percentBase = $this->percentageBase($component, $employee, $tenantId, $on);

        switch ($component->basis_type) {
            case 'fixed':
                $base = $component->calc_basis === 'percentage'
                    ? (float) $component->basis_value
                    : $attachmentAmount;

                $amount = $this->amountForBasis($base, $component->calc_basis, $presentDays, $overtimeHours, $percentBase, $absentDays);

                return [$amount, ! in_array($component->calc_basis, $attendanceBasis, true)];

            case 'tabel':
                // Kept as a basis type for old data only: its figure now comes
                // from the same place as everything else, the employee's salary
                // or the Master Gaji it was copied from.
                $base = $attachmentAmount;
                $amount = $this->amountForBasis($base, $component->calc_basis, $presentDays, $overtimeHours, $percentBase, $absentDays);

                return [$amount, ! in_array($component->calc_basis, $attendanceBasis, true)];

            case 'formula':
                return [$this->evaluateComponentFormula($component, $employee, $tenantId, $on), false];

            default:
                $amount = $this->amountForBasis($attachmentAmount, $component->calc_basis, $presentDays, $overtimeHours, $percentBase, $absentDays);

                return [$amount, ! in_array($component->calc_basis, $attendanceBasis, true)];
        }
    }

    /**
     * Evaluate a component's Master Formula (BPR manual kombinasi komponen): each
     * item contributes operand x nilai, summed, then clamped to the component's
     * min/max. The operand is the referenced component's mapped/attachment value,
     * or the employee's monthly base wage for a UMR item.
     */
    private function evaluateComponentFormula(PayrollComponent $component, Employee $employee, int $tenantId, CarbonInterface|string|null $on = null): float
    {
        $formula = $component->relationLoaded('formula') && $component->formula !== null
            ? $component->formula->loadMissing('items.component')
            : $component->formula()->with('items.component')->first();

        if ($formula === null) {
            return 0.0;
        }

        $total = 0.0;

        foreach ($formula->items as $item) {
            $operand = $item->tipe === 'umr'
                ? $this->resolveUmr($employee, $tenantId, $on)
                : $this->componentOperandValue($item->component, $employee, $tenantId, $on);

            $total += $operand * (float) $item->nilai;
        }

        if ($component->basis_min !== null) {
            $total = max((float) $component->basis_min, $total);
        }

        if ($component->basis_max !== null) {
            $total = min((float) $component->basis_max, $total);
        }

        return round($total);
    }

    /**
     * Resolve a formula operand component's value for an employee without
     * recursing into its own basis: its Nilai Komponen mapping, then its
     * position/salary attachment amount, then a fixed basis value.
     */
    private function componentOperandValue(?PayrollComponent $component, Employee $employee, int $tenantId, CarbonInterface|string|null $on = null): float
    {
        if ($component === null) {
            return 0.0;
        }

        $salaryAmount = EmployeeSalaryComponent::forTenant($tenantId)
            ->where('employee_id', $employee->id)
            ->inForce()
            ->effectiveOn($on)
            ->where('payroll_component_id', $component->id)
            ->value('amount');

        if ($salaryAmount !== null) {
            return (float) $salaryAmount;
        }

        $effectiveMasterId = SalaryMasterAssignment::effectiveMasterId($employee, $on);

        if ($effectiveMasterId !== null) {
            $masterAmount = SalaryMasterComponent::query()
                ->where('salary_master_id', $effectiveMasterId)
                ->where('payroll_component_id', $component->id)
                ->where('included', true)
                ->value('amount');

            if ($masterAmount !== null && (float) $masterAmount > 0.0) {
                return (float) $masterAmount;
            }
        }

        // No fallback to the component's own figure: a rupiah nominal lives in
        // Master Gaji or on the employee's salary, nowhere else.
        return 0.0;
    }

    /**
     * Resolve the UMR (regional minimum wage) for an employee: the newest rate
     * up to the current year for the employee's branch, then the tenant-wide
     * default (null branch). Falls back to the full monthly wage when no UMR is
     * configured, so a `umr` formula item still yields a value.
     */
    private function resolveUmr(Employee $employee, int $tenantId, CarbonInterface|string|null $on = null): float
    {
        $date = $on instanceof CarbonInterface ? $on : Carbon::parse($on ?? now());
        $rate = UmrRate::forTenant($tenantId)
            ->where('year', '<=', (int) $date->year)
            ->where(fn ($q) => $q->where('branch_id', $employee->branch_id)->orWhereNull('branch_id'))
            ->orderByRaw('branch_id IS NULL') // branch-specific rate wins over the default
            ->orderByDesc('year')
            ->value('amount');

        return $rate !== null ? (float) $rate : $this->monthlyBaseWage($employee, $tenantId, $date);
    }

    /**
     * Compute the BPJS employee/company contribution from active internal rates.
     *
     * @return array{employee: float, company: float, snapshot: array<string, mixed>}
     */
    private function computeBpjs(Employee $employee, int $tenantId, float $fallbackWage, ?CarbonInterface $on = null): array
    {
        $date = ($on ?? now())->toDateString();
        $profile = EmployeeBpjsProfile::where('tenant_id', $tenantId)
            ->where('employee_id', $employee->id)
            ->where(fn ($query) => $query->whereNull('effective_start_date')->orWhereDate('effective_start_date', '<=', $date))
            ->where(fn ($query) => $query->whereNull('effective_end_date')->orWhereDate('effective_end_date', '>=', $date))
            ->orderByDesc('effective_start_date')
            ->first();

        // BPJS only applies to enrolled employees (those with a profile).
        if ($profile === null) {
            return [
                'employee' => 0.0,
                'company' => 0.0,
                'taxable_company' => 0.0,
                'deductible_employee' => 0.0,
                'snapshot' => [],
            ];
        }

        if ($profile->participation_status === 'not_participant') {
            return [
                'employee' => 0.0,
                'company' => 0.0,
                'taxable_company' => 0.0,
                'deductible_employee' => 0.0,
                'snapshot' => [],
            ];
        }

        $base = (float) $profile->registered_wage > 0
            ? (float) $profile->registered_wage
            : $fallbackWage;

        $enabledMap = [
            'kesehatan' => 'kesehatan_enabled',
            'jht' => 'jht_enabled',
            'jp' => 'jp_enabled',
            'jkk' => 'jkk_enabled',
            'jkm' => 'jkm_enabled',
        ];

        // A Master Gaji can narrow BPJS participation per program. Masters
        // created before this setting existed have no rows and retain the
        // previous employee-profile behavior.
        $masterProgramIds = null;
        $effectiveMasterId = SalaryMasterAssignment::effectiveMasterId($employee, $on);

        if ($effectiveMasterId !== null) {
            $masterProgramSelection = SalaryMasterBpjsProgram::query()
                ->where('tenant_id', $tenantId)
                ->where('salary_master_id', $effectiveMasterId)
                ->get(['bpjs_program_id', 'included']);

            if ($masterProgramSelection->isNotEmpty()) {
                $masterProgramIds = $masterProgramSelection
                    ->where('included', true)
                    ->pluck('bpjs_program_id');
            }
        }

        $employeeTotal = 0.0;
        $companyTotal = 0.0;
        $taxableCompany = 0.0;
        $deductibleEmployee = 0.0;
        $lines = [];
        $jpEnabled = (bool) (Tenant::find($tenantId)?->bpjs_jp_enabled ?? true);

        $enrollmentQuery = EmployeeBpjsProgram::forTenant($tenantId)
            ->where('employee_id', $employee->id);
        $hasExplicitEnrollment = $enrollmentQuery->exists();
        $enrolledProgramIds = $hasExplicitEnrollment
            ? $enrollmentQuery
                ->where('is_active', true)
                ->where(fn ($query) => $query->whereNull('effective_start_date')->orWhereDate('effective_start_date', '<=', $date))
                ->where(fn ($query) => $query->whereNull('effective_end_date')->orWhereDate('effective_end_date', '>=', $date))
                ->pluck('program_id')
            : collect();

        $programs = BpjsProgram::forTenant($tenantId)
            ->where('is_active', true)
            ->when($hasExplicitEnrollment, fn ($query) => $query->whereIn('id', $enrolledProgramIds))
            ->when($masterProgramIds !== null, fn ($query) => $query->whereIn('id', $masterProgramIds))
            ->with(['rates' => fn ($query) => $query
                ->where('is_active', true)
                ->where(fn ($q) => $q->whereNull('effective_start_date')->orWhereDate('effective_start_date', '<=', $date))
                ->where(fn ($q) => $q->whereNull('effective_end_date')->orWhereDate('effective_end_date', '>=', $date))
                ->orderByDesc('effective_start_date')])
            ->get();

        foreach ($programs as $program) {
            $code = strtolower((string) $program->code);

            if (! $hasExplicitEnrollment && isset($enabledMap[$code]) && ! $profile->{$enabledMap[$code]}) {
                continue;
            }

            if ($code === 'jp' && ! $jpEnabled) {
                continue;
            }

            $rate = $program->rates->first();

            if ($rate === null) {
                continue;
            }

            $capped = (float) $rate->max_wage > 0 ? min($base, (float) $rate->max_wage) : $base;
            $employeePortion = round((float) $rate->employee_rate * $capped);
            $companyPortion = round((float) $rate->company_rate * $capped);

            $employeeTotal += $employeePortion;
            $companyTotal += $companyPortion;

            if (in_array($code, self::TAXABLE_COMPANY_PREMIUMS, true)) {
                $taxableCompany += $companyPortion;
            }

            if (in_array($code, self::DEDUCTIBLE_EMPLOYEE_PREMIUMS, true)) {
                $deductibleEmployee += $employeePortion;
            }

            $lines[$code] = [
                'rate_id' => $rate->id,
                'effective_start_date' => $rate->effective_start_date?->toDateString(),
                'effective_end_date' => $rate->effective_end_date?->toDateString(),
                'employee_rate' => (float) $rate->employee_rate,
                'company_rate' => (float) $rate->company_rate,
                'max_wage' => (float) $rate->max_wage,
                'employee' => $employeePortion,
                'company' => $companyPortion,
            ];
        }

        return [
            'employee' => $employeeTotal,
            'company' => $companyTotal,
            // What the tax engine needs out of this: the slice of the company's
            // premium that counts as the employee's income, and the slice of
            // the employee's own that comes off gross at year end.
            'taxable_company' => $taxableCompany,
            'deductible_employee' => $deductibleEmployee,
            'snapshot' => [
                'base_wage' => $base,
                'programs' => $lines,
                'taxable_company' => $taxableCompany,
                'deductible_employee' => $deductibleEmployee,
            ],
        ];
    }

    /**
     * Whether the company-paid BPJS premium counts as the employee's income
     * for the month's TER base (PMK 168/2023), or is reported but not taxed
     * monthly because the tenant withholds on the salary alone.
     */
    private function employerPremiumIsTaxable(int $tenantId): bool
    {
        return (bool) (Tenant::find($tenantId)?->tax_includes_employer_bpjs ?? true);
    }

    /**
     * The employee's BPJS premium split into one deduction line per programme.
     *
     * Falls back to a single combined line whenever the per-programme figures
     * are missing or do not add up to the computed total — a payslip must never
     * deduct a different amount than the run recorded.
     *
     * @param  array{employee: float, snapshot: array<string, mixed>}  $bpjs
     * @return list<array{name: string, amount: float, bpjs_code: string}>
     */
    private function bpjsEmployeeLines(array $bpjs): array
    {
        $total = (float) ($bpjs['employee'] ?? 0.0);

        if ($total <= 0) {
            return [];
        }

        /** @var array<string, array<string, mixed>> $programs */
        $programs = $bpjs['snapshot']['programs'] ?? [];
        $lines = [];

        foreach ($programs as $code => $program) {
            $amount = (float) ($program['employee'] ?? 0.0);

            if ($amount <= 0) {
                continue;
            }

            $lines[] = [
                'name' => self::BPJS_EMPLOYEE_LABELS[$code] ?? strtoupper((string) $code).' (Karyawan)',
                'amount' => $amount,
                'bpjs_code' => (string) $code,
            ];
        }

        if ($lines === [] || round(array_sum(array_column($lines, 'amount'))) !== round($total)) {
            return [['name' => 'BPJS (Karyawan)', 'amount' => $total, 'bpjs_code' => 'all']];
        }

        return $lines;
    }

    /**
     * Compute the monthly PPh 21 withholding using the TER scheme (PP 58/2023 &
     * PMK 168/2023): a flat effective rate — looked up by the employee's TER
     * category (from PTKP status) and monthly taxable gross — applied to that
     * gross. December / final-month reconciliation against the progressive
     * Pasal 17 tariff is handled separately by computeAnnualPph21().
     *
     * @return array{amount: float, snapshot: array<string, mixed>}
     */
    /**
     * PPh 21 on a THR payment.
     *
     * THR is penghasilan tidak teratur: under PMK 168 it joins the month's
     * regular bruto and the TER rate is looked up on the total, which usually
     * lands a bracket or two higher than the salary alone. The withholding on
     * the THR itself is therefore what the combined amount costs minus what the
     * salary alone would have — not a rate applied to the THR in isolation.
     *
     * Only the subjects that withhold monthly via TER get this treatment;
     * nobody else receives a THR under Permenaker 6/2016 anyway.
     *
     * @return array{amount: float, snapshot: array<string, mixed>}
     */
    private function computeThrPph21(Employee $employee, int $tenantId, float $thr, float $regularGross, ?PayrollPeriod $period = null): array
    {
        $profile = TaxProfile::where('tenant_id', $tenantId)
            ->where('employee_id', $employee->id)
            ->first();

        $subject = $profile?->tax_subject ?? 'pegawai_tetap';

        if ((bool) $profile?->is_pph21_exempt) {
            return $this->exemptPph21($profile, $thr);
        }

        if ($thr <= 0 || ! in_array($subject, ['pegawai_tetap', 'pns', 'komisaris'], true)) {
            return ['amount' => 0.0, 'snapshot' => []];
        }

        // The TER table in force for the period the THR is paid in.
        $on = ($period?->end_date ?? now())->toDateString();

        $category = Pph21Ter::categoryOrFail($profile?->ptkp_status, $on);
        $combined = $regularGross + $thr;

        $taxOnCombined = $combined * Pph21Ter::monthlyRate($category, $combined, $on);
        $taxOnRegular = $regularGross * Pph21Ter::monthlyRate($category, $regularGross, $on);

        $amount = max(0.0, round($taxOnCombined - $taxOnRegular));

        return [
            'amount' => $amount,
            'snapshot' => [
                'method' => 'ter_bulanan_thr',
                'subject' => $subject,
                'ptkp_status' => $profile?->ptkp_status,
                'ter_category' => $category,
                'regular_gross' => round($regularGross),
                'thr' => round($thr),
                'combined_gross' => round($combined),
                'ter_rate_combined' => Pph21Ter::monthlyRate($category, $combined, $on),
                'ter_rate_regular' => Pph21Ter::monthlyRate($category, $regularGross, $on),
                'pph21_amount' => $amount,
            ],
        ];
    }

    private function computePph21(Employee $employee, int $tenantId, float $gross, ?PayrollPeriod $period = null): array
    {
        $profile = TaxProfile::where('tenant_id', $tenantId)
            ->where('employee_id', $employee->id)
            ->first();

        if ((bool) $profile?->is_pph21_exempt) {
            return $this->exemptPph21($profile, $gross);
        }

        // The period's own date, so a re-run of an old month resolves the TER
        // table and the PKP brackets that were in force then.
        $on = $period?->end_date ?? now();
        $year = (int) $on->year;

        $subject = $profile?->tax_subject ?? 'pegawai_tetap';
        $wageBasis = $profile?->wage_basis ?? 'monthly';

        // TER Bulanan is a rate on the calendar month's bruto, so a weekly or
        // biweekly run cannot be taxed on its own slice: each run within the
        // month is charged on the month to date and credited with what the
        // month's earlier finalised runs already withheld. Monthly cycles, a
        // daily wage and the Pasal 17 subjects are taxed per masa pajak as
        // before.
        $aggregatesMonth = $period !== null
            && ($period->cycle ?? 'monthly') !== 'monthly'
            && Pph21Calculator::usesMonthlyTer($subject, $wageBasis);

        $monthToDate = $aggregatesMonth
            ? $this->withheldHistory($tenantId, $employee, $period, true)
            : null;

        $priorGross = $monthToDate !== null ? (float) $monthToDate->sum('taxable_gross') : 0.0;
        $priorWithheld = $monthToDate !== null ? (float) $monthToDate->sum('pph21_total') : 0.0;

        $result = Pph21Calculator::compute(
            $subject,
            $profile?->ptkp_status,
            $gross + $priorGross,
            [
                'wage_basis' => $wageBasis,
                'daily_wage' => $profile?->daily_wage !== null ? (float) $profile->daily_wage : null,
                'effective_on' => $on->toDateString(),
            ],
            fn (float $base): float => $this->progressiveTax($base, $tenantId, $year),
        );

        $amount = round($result['amount'] - $priorWithheld);

        return [
            'amount' => $amount,
            'snapshot' => [
                'method' => $result['method'],
                'subject' => $result['subject'],
                'ptkp_status' => $result['ptkp_status'],
                'ter_category' => $result['ter_category'],
                'ter_rate' => $result['ter_rate'],
                'base' => $result['base'],
                'gross' => $result['gross'],
                'pph21_amount' => $amount,
                ...($aggregatesMonth ? [
                    'cycle' => $period?->cycle,
                    'month_gross' => round($gross + $priorGross),
                    'month_withheld_before' => round($priorWithheld),
                    'period_gross' => round($gross),
                ] : []),
            ],
        ];
    }

    /**
     * Active attendance fines for the employee inside the payroll window.
     *
     * Only penalties recorded as a deduction count; a warning is a note on the
     * record, not money. Manually issued fines land here too, which is what an
     * HR desk expects after typing one in.
     *
     * @param  array{0: string, 1: string}|null  $window
     * @return array{amount: float, count: int}
     */
    private function attendanceFineFor(Employee $employee, int $tenantId, ?array $window): array
    {
        if ($window === null) {
            return ['amount' => 0.0, 'count' => 0];
        }

        // The tenant's late-fine table applies to everyone by itself: the run
        // generates the missing penalty rows for this employee's window before
        // reading them, so HR never has to press "Buat dari Absensi" for a
        // period. Idempotent — rows already generated (or made by hand) stand.
        AttendanceFines::generate($tenantId, $window[0], $window[1], $employee->id);

        $fines = AttendancePenalty::forTenant($tenantId)
            ->where('employee_id', $employee->id)
            ->where('penalty_type', 'deduction')
            ->where('status', 'active')
            ->whereBetween('date', $window)
            ->get(['amount']);

        return [
            'amount' => round((float) $fines->sum('amount'), 2),
            'count' => $fines->count(),
        ];
    }

    /**
     * The nil result for an employee the tenant does not withhold PPh 21 for.
     *
     * The snapshot still records why nothing was deducted, so a payslip that
     * shows no tax line can be explained months later without guessing.
     *
     * @return array{amount: float, snapshot: array<string, mixed>}
     */
    private function exemptPph21(?TaxProfile $profile, float $gross): array
    {
        return [
            'amount' => 0.0,
            'snapshot' => [
                'method' => 'exempt',
                'subject' => $profile?->tax_subject ?? 'pegawai_tetap',
                'ptkp_status' => $profile?->ptkp_status,
                'gross' => round($gross),
                'exempt_reason' => $profile?->pph21_exempt_reason,
                'pph21_amount' => 0.0,
            ],
        ];
    }

    /**
     * Whether the employee is marked as not subject to PPh 21 withholding.
     */
    private function isPph21Exempt(Employee $employee, int $tenantId): bool
    {
        return (bool) TaxProfile::where('tenant_id', $tenantId)
            ->where('employee_id', $employee->id)
            ->value('is_pph21_exempt');
    }

    /**
     * The PPh 21 subject category configured for an employee (defaults to
     * pegawai tetap when no tax profile exists).
     */
    private function taxSubjectOf(Employee $employee, int $tenantId): string
    {
        return TaxProfile::where('tenant_id', $tenantId)
            ->where('employee_id', $employee->id)
            ->value('tax_subject') ?? 'pegawai_tetap';
    }

    /**
     * Whether this period is the employee's last taxable month of the year —
     * December, or the month their resignation falls in — and thus needs an
     * annual reconciliation rather than a flat monthly TER deduction.
     */
    private function isFinalTaxMonth(Employee $employee, PayrollPeriod $period): bool
    {
        if ($period->end_date === null) {
            return false;
        }

        if ($employee->resign_date !== null
            && $period->start_date !== null
            && $employee->resign_date->between($period->start_date, $period->end_date)) {
            return true;
        }

        if ((int) $period->end_date->month !== 12) {
            return false;
        }

        // A weekly or biweekly cycle has four or five periods ending in
        // December, and only the last of them is the masa pajak terakhir —
        // reconciling on each of them would charge the annual tax over and
        // over. The one that covers 31 December is the final one; failing that
        // (a cut-off ending mid-December), the one with no later period behind
        // it in the same year.
        if ((int) $period->end_date->day === 31) {
            return true;
        }

        return ! PayrollPeriod::forTenant($period->tenant_id)
            ->where('id', '!=', $period->id)
            ->whereYear('end_date', (int) $period->end_date->year)
            ->whereDate('end_date', '>', $period->end_date->toDateString())
            ->exists();
    }

    /**
     * Earlier payslips of this employee that count as tax already withheld.
     *
     * Only approved and locked runs count: a draft or a recalculated run holds
     * figures that still change, and treating them as withheld would credit the
     * employee for tax nobody has paid. A period that was re-run keeps more
     * than one item, so only the newest run's item per period is taken —
     * otherwise a rerun doubles the year-to-date.
     *
     * @return Collection<int, PayrollRunItem>
     */
    private function withheldHistory(int $tenantId, Employee $employee, PayrollPeriod $period, bool $sameMonthOnly): Collection
    {
        $anchor = $period->end_date ?? $period->start_date ?? now();
        $year = (int) $anchor->year;
        $month = (int) $anchor->month;

        return PayrollRunItem::forTenant($tenantId)
            ->where('employee_id', $employee->id)
            ->where('payroll_period_id', '!=', $period->id)
            ->whereHas('run', fn ($query) => $query->whereIn('status', [
                PayrollRun::STATUS_APPROVED,
                PayrollRun::STATUS_LOCKED,
            ]))
            ->whereHas('period', function ($query) use ($year, $month, $sameMonthOnly): void {
                $query->whereYear('end_date', $year);

                if ($sameMonthOnly) {
                    $query->whereMonth('end_date', $month);
                }
            })
            ->orderBy('payroll_period_id')
            ->orderByDesc('payroll_run_id')
            ->get(['payroll_period_id', 'payroll_run_id', 'taxable_gross', 'tax_deductible_premium', 'pph21_total'])
            ->unique('payroll_period_id')
            ->values();
    }

    /**
     * Reconcile the annual PPh 21 (progressive Pasal 17 tariff on year-to-date
     * income less biaya jabatan and PTKP) against tax already withheld this year.
     * The final-month deduction is the remaining balance.
     *
     * @return array{amount: float, snapshot: array<string, mixed>}
     */
    private function computeAnnualPph21(
        Employee $employee,
        int $tenantId,
        PayrollPeriod $period,
        float $currentGross,
        float $currentDeductiblePremium = 0.0,
    ): array {
        $profile = TaxProfile::where('tenant_id', $tenantId)
            ->where('employee_id', $employee->id)
            ->first();

        if ((bool) $profile?->is_pph21_exempt) {
            return $this->exemptPph21($profile, $currentGross);
        }

        $year = (int) ($period->start_date?->year ?? now()->year);

        // Year-to-date figures from every earlier *finalised* payslip this
        // calendar year — see withheldHistory() for why a draft run and a
        // re-run must not count.
        $prior = $this->withheldHistory($tenantId, $employee, $period, false);

        $ytdGross = (float) $prior->sum('taxable_gross');
        $ytdWithheld = (float) $prior->sum('pph21_total');
        $ytdPremium = (float) $prior->sum('tax_deductible_premium');

        $annualGross = $ytdGross + $currentGross;
        $biayaJabatan = min($annualGross * 0.05, 6_000_000);
        $ptkp = $this->ptkpFor($profile?->ptkp_status, $tenantId, $year);
        // The employee's own JHT and JP for the year come off gross here — the
        // monthly TER never allowed for them, because TER is charged on bruto.
        $pensionPremium = $ytdPremium + $currentDeductiblePremium;

        $pkp = max(0.0, $annualGross - $biayaJabatan - $pensionPremium - $ptkp);
        $pkp = floor($pkp / 1000) * 1000; // taxable income is floored to thousands

        $annualTax = $this->progressiveTax($pkp, $tenantId, $year);

        // The balance, signed. Withholding more than the year owes is normal —
        // TER charges on bruto and knows nothing of biaya jabatan, PTKP or the
        // employee's own JHT/JP — and the excess is the employee's money: it is
        // paid back on this payslip (PMK 168/2023 Pasal 21), not written off to
        // zero.
        $amount = round($annualTax - $ytdWithheld);
        $refund = $amount < 0 ? abs($amount) : 0.0;

        return [
            'amount' => $amount,
            'snapshot' => [
                'method' => 'annual_reconciliation',
                'ptkp_status' => $profile?->ptkp_status,
                'annual_gross' => round($annualGross),
                'biaya_jabatan' => round($biayaJabatan),
                'pension_premium' => round($pensionPremium),
                'ptkp' => $ptkp,
                'pkp' => $pkp,
                'annual_tax' => $annualTax,
                'ytd_withheld' => round($ytdWithheld),
                'pph21_amount' => $amount,
                // Positive when the year over-withheld: what goes back to the
                // employee on this payslip.
                'tax_refund' => $refund,
            ],
        ];
    }

    /**
     * Resolve the annual PTKP allowance for a status code (TK/0, K/3, ...).
     * Reads the tenant's configurable Tarif PTKP table, falling back to the
     * statutory computation (base 54jt, +4,5jt married, +4,5jt per dependant).
     */
    private function ptkpFor(?string $status, int $tenantId, int $year): float
    {
        $status = $status !== null && $status !== '' ? strtoupper(trim($status)) : 'TK/0';

        $configured = PtkpRate::forTenant($tenantId)
            ->where('ptkp_status', $status)
            ->where('year', $year)
            ->value('amount');

        if ($configured !== null) {
            return (float) $configured;
        }

        $base = 54_000_000.0;
        $married = str_starts_with($status, 'K');
        $dependents = preg_match('/(\d+)/', $status, $matches) ? min((int) $matches[1], 3) : 0;

        return $base + ($married ? 4_500_000 : 0) + 4_500_000 * $dependents;
    }

    /**
     * Progressive annual income tax on taxable income (PKP). Reads the tenant's
     * configurable Tarif PKP brackets, falling back to the UU HPP Pasal 17
     * brackets (5/15/25/30/35%).
     */
    private function progressiveTax(float $pkp, int $tenantId, int $year): float
    {
        $configured = PkpRate::forTenant($tenantId)
            ->where('year', $year)
            ->orderBy('sort_order')
            ->orderBy('up_to')
            ->get(['up_to', 'rate']);

        // [cumulative upper bound (null = infinity), rate].
        $brackets = $configured->isNotEmpty()
            ? $configured->map(fn (PkpRate $r): array => [
                $r->up_to !== null ? (float) $r->up_to : null,
                (float) $r->rate,
            ])->all()
            : [
                [60_000_000.0, 0.05],
                [250_000_000.0, 0.15],
                [500_000_000.0, 0.25],
                [5_000_000_000.0, 0.30],
                [null, 0.35],
            ];

        $tax = 0.0;
        $lower = 0.0;

        foreach ($brackets as [$upper, $rate]) {
            if ($pkp <= $lower) {
                break;
            }

            $ceiling = $upper ?? $pkp;
            $slice = min($pkp, $ceiling) - $lower;

            if ($slice > 0) {
                $tax += $slice * $rate;
            }

            $lower = $ceiling;
        }

        return round($tax);
    }

    /**
     * Push a component's resolved amount into the earnings or deductions bucket.
     * Earnings are tagged proratable so mid-period joiners/leavers can be scaled.
     *
     * @param  list<array{name: string, amount: float, proratable: bool}>  $earnings
     * @param  list<array{name: string, amount: float}>  $deductions
     * @param  float  $overtimeBasis  running total of the earnings marked "Tetap"
     * @param  float  $bpjsBasis  running total of the earnings flagged "ikut basis BPJS"
     * @param  bool  $hasBpjsBaseComponent  whether any earning is configured as a BPJS basis
     */
    private function collectComponent(
        PayrollComponent $component,
        float $amount,
        bool $proratable,
        array &$earnings,
        array &$deductions,
        float &$basic,
        float &$overtimeBasis,
        float &$bpjsBasis,
        bool &$hasBpjsBaseComponent,
        bool $isBpjsExempt = false,
        bool $perMonth = true,
    ): void {
        $isDeduction = $component->type === 'deduction' || $component->component_group === 'potongan';

        // A month's money, as opposed to one counted from attendance or
        // already scaled by the master's day rule: a weekly period pays its
        // share of it.
        $perMonth = $perMonth && ! in_array($component->calc_basis, PayrollComponent::ATTENDANCE_BASES, true);

        if ($isDeduction) {
            $deductions[] = ['name' => (string) $component->name, 'amount' => $amount, 'per_month' => $perMonth];

            return;
        }

        // The `is_taxable` flag mirrors the manual's "Perhitungan Pajak Ya/Tidak":
        // only taxable earnings enter the PPh 21 base.
        $earnings[] = [
            'name' => (string) $component->name,
            'amount' => $amount,
            'proratable' => $proratable,
            'taxable' => (bool) $component->is_taxable,
            'per_month' => $perMonth,
            'is_basic' => BasicWageComponent::matches($component->code),
        ];

        if (BasicWageComponent::matches($component->code)) {
            $basic += $amount;
        }

        // "Tetap" on the Master Komponen, surfaced as the basis checklist on
        // Setup Lembur: PP 35/2021 Pasal 30 builds the overtime rate from Gaji
        // Pokok plus the fixed allowances, not the basic wage alone.
        if ($component->is_fixed) {
            $overtimeBasis += $amount;
        }

        // "Ikut basis BPJS" on the Master Komponen: which earnings the
        // contribution is computed from, when the employee has no separately
        // reported wage.
        if ($component->is_bpjs_base) {
            $hasBpjsBaseComponent = true;

            if (! $isBpjsExempt) {
                $bpjsBasis += $amount;
            }
        }
    }

    /**
     * Whether a component is switched on in Master Komponen.
     *
     * The column has carried both `active` and null over its life, and a row
     * that never had a status set was always paid — so only an explicit
     * non-active value takes a component out of the run.
     */
    private function componentIsActive(PayrollComponent $component): bool
    {
        $status = $component->status;

        return $status === null || $status === '' || $status === 'active';
    }

    /**
     * Format a numeric value as an Indonesian rupiah string.
     */
    private function rupiah(int|float|string $value): string
    {
        return 'Rp '.number_format((float) $value, 0, ',', '.');
    }
}
