<?php

namespace App\Http\Controllers\Avana;

use App\Concerns\AuthorizesCompanySetup;
use App\Http\Controllers\Controller;
use App\Models\Attendance;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Department;
use App\Models\FaceScanLog;
use App\Models\JobLevel;
use App\Models\Position;
use App\Models\Shift;
use App\Models\WorkLocation;
use App\Models\WorkLocationWifi;
use App\Support\TenantQuota;
use App\Support\TenantTime;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Generic CRUD controller for the AvanaHR "Perusahaan" (company setup) module.
 *
 * A single controller drives every org-structure master entity (branches,
 * departments, positions, job levels, work locations, shifts) through a
 * whitelist keyed by URL slug. Every action is tenant-scoped and guarded.
 */
class CompanySetupController extends Controller
{
    use AuthorizesCompanySetup;

    /** How far back clock-ins are read for office IP suggestions. */
    private const IP_SUGGESTION_DAYS = 30;

    /**
     * Whitelist mapping each entity slug to its model and mass-assignable
     * columns. Validation rules are resolved separately because they depend on
     * the current tenant and (for updates) the record being ignored.
     *
     * @var array<string, array{model: class-string<Model>, fillable: array<int, string>}>
     */
    private const ENTITIES = [
        'branches' => [
            'model' => Branch::class,
            'fillable' => ['code', 'name', 'phone', 'address', 'timezone', 'status'],
        ],
        'departments' => [
            'model' => Department::class,
            'fillable' => ['code', 'name', 'parent_id', 'status'],
        ],
        'positions' => [
            'model' => Position::class,
            'fillable' => ['code', 'name', 'department_id', 'status'],
        ],
        'job-levels' => [
            'model' => JobLevel::class,
            'fillable' => ['code', 'name', 'level_order', 'status'],
        ],
        'work-locations' => [
            'model' => WorkLocation::class,
            'fillable' => ['code', 'name', 'branch_id', 'latitude', 'longitude', 'radius_meter', 'address', 'status'],
        ],
        'shifts' => [
            'model' => Shift::class,
            'fillable' => ['code', 'name', 'start_time', 'end_time', 'late_tolerance_minutes', 'work_days', 'status'],
        ],
    ];

    /**
     * Render the company setup screen with every org-structure collection,
     * tenant-scoped and ordered by name, plus FK option lists.
     */
    public function index(Request $request): Response
    {
        $this->ensureCanManageCompany($request);

        $tenantId = $request->user()->tenant_id;
        $company = Company::forTenant($tenantId)->first();

        return Inertia::render('avana/perusahaan/index', [
            'timezones' => collect(TenantTime::ZONES)
                ->map(fn (string $label, string $value): array => ['value' => $value, 'label' => $label])
                ->values()
                ->all(),
            'company' => [
                'timezone' => $request->user()->tenant?->timezone ?? config('app.timezone'),
                'name' => $company?->name ?? $request->user()->tenant?->company_name ?? '',
                'legal_name' => $company?->legal_name,
                'npwp' => $company?->npwp,
                'email' => $company?->email,
                'phone' => $company?->phone,
                'address' => $company?->address,
            ],
            'branches' => Branch::forTenant($tenantId)
                ->orderBy('name')
                ->get(['id', 'company_id', 'code', 'name', 'phone', 'address', 'timezone', 'status']),
            'departments' => Department::forTenant($tenantId)
                ->orderBy('name')
                ->get(['id', 'code', 'name', 'parent_id', 'status']),
            'positions' => Position::forTenant($tenantId)
                ->with('department:id,name')
                ->orderBy('name')
                ->get(['id', 'department_id', 'code', 'name', 'status'])
                ->map(fn (Position $position): array => [
                    'id' => $position->id,
                    'code' => $position->code,
                    'name' => $position->name,
                    'department_id' => $position->department_id,
                    'department_name' => $position->department?->name,
                    'status' => $position->status,
                ]),
            'jobLevels' => JobLevel::forTenant($tenantId)
                ->orderBy('name')
                ->get(['id', 'code', 'name', 'level_order', 'status']),
            'workLocations' => WorkLocation::forTenant($tenantId)
                ->with(['branch:id,name', 'wifis' => fn ($query) => $query->orderBy('ssid')])
                ->orderBy('name')
                ->get(['id', 'branch_id', 'code', 'name', 'latitude', 'longitude', 'radius_meter', 'address', 'status'])
                ->map(fn (WorkLocation $location): array => [
                    'id' => $location->id,
                    'code' => $location->code,
                    'name' => $location->name,
                    'branch_id' => $location->branch_id,
                    'branch_name' => $location->branch?->name,
                    'latitude' => $location->latitude,
                    'longitude' => $location->longitude,
                    'radius_meter' => $location->radius_meter,
                    'address' => $location->address,
                    'status' => $location->status,
                    'wifis' => $location->wifis
                        ->map(fn (WorkLocationWifi $wifi): array => [
                            'id' => $wifi->id,
                            'ssid' => $wifi->ssid,
                            'bssid' => $wifi->bssid,
                            'public_ip' => $wifi->public_ip,
                            'status' => $wifi->status,
                        ])
                        ->values()
                        ->all(),
                ]),
            'network' => [
                // The address this admin is browsing from, offered as the
                // office IP when they open the form while on the office WiFi.
                'current_ip' => $request->ip(),
                'ip_suggestions' => $this->officeIpSuggestions($tenantId),
                'bssid_suggestions' => $this->officeBssidSuggestions($tenantId),
            ],
            'shifts' => Shift::forTenant($tenantId)
                ->orderBy('name')
                ->get(['id', 'code', 'name', 'start_time', 'end_time', 'late_tolerance_minutes', 'work_days', 'status']),
            'options' => [
                'departments' => Department::forTenant($tenantId)
                    ->orderBy('name')
                    ->get(['id', 'name']),
                'branches' => Branch::forTenant($tenantId)
                    ->orderBy('name')
                    ->get(['id', 'name']),
            ],
        ]);
    }

    /**
     * Public IPs employees most often clocked in from while standing inside a
     * work location's radius over the last 30 days, per location. A shared
     * office connection shows up as one IP used by many people; a phone on
     * mobile data rarely repeats. Already registered IPs are left out.
     *
     * @return array<int, array<int, array{ip: string, punches: int, employees: int}>>
     */
    private function officeIpSuggestions(int $tenantId): array
    {
        $registered = WorkLocationWifi::forTenant($tenantId)
            ->whereNotNull('public_ip')
            ->get(['work_location_id', 'public_ip'])
            ->groupBy('work_location_id')
            ->map(fn ($wifis) => $wifis->pluck('public_ip')->all());

        return Attendance::query()
            ->where('tenant_id', $tenantId)
            ->whereNotNull('work_location_id')
            ->whereNotNull('clock_in_ip')
            ->whereIn('location_verified_by', ['radius', 'radius_wifi'])
            ->where('clock_in_at', '>=', now()->subDays(self::IP_SUGGESTION_DAYS))
            ->selectRaw('work_location_id, clock_in_ip, count(*) as punches, count(distinct employee_id) as employees')
            ->groupBy('work_location_id', 'clock_in_ip')
            ->orderByDesc('punches')
            ->get()
            ->reject(fn (Attendance $row): bool => in_array(
                $row->clock_in_ip,
                $registered->get($row->work_location_id, []),
                true,
            ))
            ->groupBy('work_location_id')
            ->map(fn ($rows) => $rows->take(5)->map(fn (Attendance $row): array => [
                'ip' => $row->clock_in_ip,
                'punches' => (int) $row->getAttribute('punches'),
                'employees' => (int) $row->getAttribute('employees'),
            ])->values()->all())
            ->all();
    }

    /**
     * Router BSSIDs employees' phones reported at each work location over the
     * last 30 days, from punches that went through (on a WiFi-verified or
     * in-radius clock-in) and from punches refused for not being on the
     * office WiFi. The BSSID is the dependable way to recognise an office
     * network, and the phone is the only place it can be read — this hands it
     * to HR instead of asking them to find it. Already registered BSSIDs are
     * left out.
     *
     * @return array<int, list<array{bssid: string|null, ssid: string|null, employees: int, seen: int}>>
     */
    private function officeBssidSuggestions(int $tenantId): array
    {
        $since = now()->subDays(self::IP_SUGGESTION_DAYS);

        $registeredRows = WorkLocationWifi::forTenant($tenantId)
            ->get(['work_location_id', 'bssid', 'ssid'])
            ->groupBy('work_location_id');

        $registeredBssids = $registeredRows
            ->map(fn ($wifis) => $wifis->pluck('bssid')->filter()->all());

        $registeredSsids = $registeredRows
            ->map(fn ($wifis) => $wifis->pluck('ssid')
                ->map(fn (?string $ssid): ?string => WorkLocationWifi::normaliseSsid($ssid))
                ->filter()
                ->all());

        $punched = Attendance::query()
            ->where('tenant_id', $tenantId)
            ->whereNotNull('work_location_id')
            ->where(fn ($query) => $query
                ->whereNotNull('clock_in_wifi_bssid')
                ->orWhereNotNull('clock_in_wifi_ssid'))
            ->where('clock_in_at', '>=', $since)
            ->get(['work_location_id', 'employee_id', 'clock_in_wifi_bssid', 'clock_in_wifi_ssid'])
            ->map(fn (Attendance $row): array => [
                'location' => (int) $row->work_location_id,
                'employee' => (int) $row->employee_id,
                'bssid' => WorkLocationWifi::normaliseBssid($row->clock_in_wifi_bssid),
                'ssid' => $row->clock_in_wifi_ssid !== null ? trim($row->clock_in_wifi_ssid, " \t\n\r\0\x0B\"") : null,
                'normalised_ssid' => WorkLocationWifi::normaliseSsid($row->clock_in_wifi_ssid),
            ]);

        $refused = FaceScanLog::forTenant($tenantId)
            ->where('reason', FaceScanLog::REASON_NOT_ON_OFFICE_WIFI)
            ->where('created_at', '>=', $since)
            ->get(['employee_id', 'metrics'])
            ->map(fn (FaceScanLog $log): array => [
                'location' => (int) ($log->metrics['work_location_id'] ?? 0),
                'employee' => (int) $log->employee_id,
                'bssid' => WorkLocationWifi::normaliseBssid($log->metrics['wifi_bssid'] ?? null),
                'ssid' => isset($log->metrics['wifi_ssid']) ? trim((string) $log->metrics['wifi_ssid'], " \t\n\r\0\x0B\"") : null,
                'normalised_ssid' => WorkLocationWifi::normaliseSsid($log->metrics['wifi_ssid'] ?? null),
            ]);

        return $punched->concat($refused)
            ->filter(fn (array $row): bool => $row['location'] > 0 && ($row['bssid'] !== null || $row['normalised_ssid'] !== null))
            ->reject(fn (array $row): bool => ($row['bssid'] !== null && in_array($row['bssid'], $registeredBssids->get($row['location'], []), true))
                || ($row['normalised_ssid'] !== null && in_array($row['normalised_ssid'], $registeredSsids->get($row['location'], []), true)))
            ->groupBy('location')
            ->map(fn ($rows) => $rows->groupBy(fn (array $row): string => $row['bssid'] ?? 'ssid:'.$row['normalised_ssid'])
                ->map(fn ($seen): array => [
                    'bssid' => $seen->pluck('bssid')->filter()->last(),
                    'ssid' => $seen->pluck('ssid')->filter(fn (?string $s): bool => WorkLocationWifi::normaliseSsid($s) !== null)->last(),
                    'employees' => $seen->pluck('employee')->unique()->count(),
                    'seen' => $seen->count(),
                ])
                ->sortByDesc('employees')
                ->take(5)
                ->values()
                ->all())
            ->all();
    }

    /**
     * Update the tenant's company profile (legal identity + contact details).
     * The logo is managed separately on the appearance page.
     */
    public function updateProfile(Request $request): RedirectResponse
    {
        $this->ensureCanManageCompany($request);

        $tenantId = $request->user()->tenant_id;

        $data = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'legal_name' => ['nullable', 'string', 'max:150'],
            'npwp' => ['nullable', 'string', 'max:40'],
            'email' => ['nullable', 'email', 'max:150'],
            'phone' => ['nullable', 'string', 'max:40'],
            'address' => ['nullable', 'string', 'max:500'],
            'timezone' => ['nullable', 'string', Rule::in(array_keys(TenantTime::ZONES))],
        ]);

        $company = Company::forTenant($tenantId)->first() ?? new Company(['tenant_id' => $tenantId]);
        $company->tenant_id = $tenantId;
        $company->fill(Arr::except($data, 'timezone'))->save();

        // Keep the tenant's display name (topbar / white-label) in step, and
        // the wall clock the whole tenant reads times on.
        $request->user()->tenant?->update(array_filter([
            'company_name' => $data['name'],
            'timezone' => $data['timezone'] ?? null,
        ]));

        TenantTime::forget();

        return back()->with('success', 'Profil perusahaan disimpan');
    }

    /**
     * Validate and create a new record for the given entity under the tenant.
     */
    public function store(Request $request, string $entity): RedirectResponse
    {
        $this->ensureCanManageCompany($request);

        $config = $this->resolveEntity($entity);
        $tenantId = $request->user()->tenant_id;

        $this->normaliseWorkDays($request);
        $this->normaliseBranchTimezone($request);

        $data = $request->validate($this->rulesFor($entity, $tenantId), $this->messages());

        // Only branches are sold by the package; the rest of the org structure is
        // uncapped.
        if ($entity === 'branches') {
            TenantQuota::assertRoom($request->user()->tenant, 'branches', 1, 'name');
        }

        $model = $config['model'];
        $model::create(array_merge(
            Arr::only($data, $config['fillable']),
            ['tenant_id' => $tenantId],
        ));

        return back()->with('success', 'Data disimpan');
    }

    /**
     * Validate and update an existing record belonging to the tenant.
     */
    public function update(Request $request, string $entity, int $record): RedirectResponse
    {
        $this->ensureCanManageCompany($request);

        $config = $this->resolveEntity($entity);
        $tenantId = $request->user()->tenant_id;

        $model = $config['model'];
        $instance = $model::forTenant($tenantId)->findOrFail($record);

        $this->normaliseWorkDays($request);
        $this->normaliseBranchTimezone($request);

        $data = $request->validate(
            $this->rulesFor($entity, $tenantId, (int) $instance->getKey()),
            $this->messages(),
        );

        $instance->update(Arr::only($data, $config['fillable']));

        return back()->with('success', 'Data diperbarui');
    }

    /**
     * Soft delete a record belonging to the tenant.
     */
    public function destroy(Request $request, string $entity, int $record): RedirectResponse
    {
        $this->ensureCanManageCompany($request);

        $config = $this->resolveEntity($entity);
        $tenantId = $request->user()->tenant_id;

        $model = $config['model'];
        $instance = $model::forTenant($tenantId)->findOrFail($record);
        $instance->delete();

        return back()->with('success', 'Data dihapus');
    }

    /**
     * Resolve the entity configuration or abort with a 404.
     *
     * @return array{model: class-string<Model>, fillable: array<int, string>}
     */
    private function resolveEntity(string $entity): array
    {
        return self::ENTITIES[$entity] ?? abort(404);
    }

    /**
     * Build the tenant-scoped validation rules for the given entity.
     *
     * @return array<string, array<int, mixed>>
     */
    private function rulesFor(string $entity, int $tenantId, ?int $recordId = null): array
    {
        return match ($entity) {
            'branches' => [
                'code' => $this->codeRule('branches', $tenantId, $recordId),
                'name' => ['required', 'string', 'max:255'],
                'phone' => ['nullable', 'string', 'max:255'],
                'address' => ['nullable', 'string', 'max:1000'],
                'timezone' => ['nullable', 'string', Rule::in(array_keys(TenantTime::ZONES))],
                'status' => $this->statusRule(),
            ],
            'departments' => [
                'code' => $this->codeRule('departments', $tenantId, $recordId),
                'name' => ['required', 'string', 'max:255'],
                'parent_id' => ['nullable', Rule::exists('departments', 'id')->where('tenant_id', $tenantId)],
                'status' => $this->statusRule(),
            ],
            'positions' => [
                'code' => $this->codeRule('positions', $tenantId, $recordId),
                'name' => ['required', 'string', 'max:255'],
                'department_id' => ['nullable', Rule::exists('departments', 'id')->where('tenant_id', $tenantId)],
                'status' => $this->statusRule(),
            ],
            'job-levels' => [
                'code' => $this->codeRule('job_levels', $tenantId, $recordId),
                'name' => ['required', 'string', 'max:255'],
                'level_order' => ['nullable', 'integer', 'min:0'],
                'status' => $this->statusRule(),
            ],
            'work-locations' => [
                'code' => ['nullable', 'string', 'max:255'],
                'name' => ['required', 'string', 'max:255'],
                'branch_id' => ['nullable', Rule::exists('branches', 'id')->where('tenant_id', $tenantId)],
                'latitude' => ['nullable', 'numeric', 'between:-90,90'],
                'longitude' => ['nullable', 'numeric', 'between:-180,180'],
                'radius_meter' => ['nullable', 'integer', 'min:0'],
                'address' => ['nullable', 'string', 'max:1000'],
                'status' => $this->statusRule(),
            ],
            'shifts' => [
                'code' => ['nullable', 'string', 'max:255'],
                'name' => ['required', 'string', 'max:255'],
                'start_time' => ['nullable', 'date_format:H:i'],
                'end_time' => ['nullable', 'date_format:H:i'],
                'late_tolerance_minutes' => ['nullable', 'integer', 'min:0'],
                'work_days' => ['nullable', 'array'],
                'work_days.*' => ['integer', 'between:0,6'],
                'status' => $this->statusRule(),
            ],
            default => abort(404),
        };
    }

    /**
     * Accept the shift's work days as the day-picker sends them.
     *
     * The setup modal carries every field as a flat string, so the picker
     * submits "1,2,3,4,5". An array from the API or a test is left alone, and
     * an empty value stays null — a shift that names no days runs every day.
     */
    /**
     * A branch that names no zone follows the company, so an empty pick is
     * stored as null rather than an empty string.
     */
    private function normaliseBranchTimezone(Request $request): void
    {
        if ($request->has('timezone') && trim((string) $request->input('timezone')) === '') {
            $request->merge(['timezone' => null]);
        }
    }

    private function normaliseWorkDays(Request $request): void
    {
        if (! $request->has('work_days') || is_array($request->input('work_days'))) {
            return;
        }

        $raw = trim((string) $request->input('work_days'));

        $request->merge([
            'work_days' => $raw === ''
                ? null
                : array_values(array_filter(
                    array_map('intval', explode(',', $raw)),
                    fn (int $day): bool => $day >= 0 && $day <= 6,
                )),
        ]);
    }

    /**
     * A required, tenant-unique code rule that ignores the edited record.
     *
     * @return array<int, mixed>
     */
    private function codeRule(string $table, int $tenantId, ?int $recordId): array
    {
        $unique = Rule::unique($table, 'code')->where('tenant_id', $tenantId);

        if ($recordId !== null) {
            $unique->ignore($recordId);
        }

        return ['required', 'string', 'max:255', $unique];
    }

    /**
     * The shared active/inactive status rule.
     *
     * @return array<int, mixed>
     */
    private function statusRule(): array
    {
        return ['required', Rule::in(['active', 'inactive'])];
    }

    /**
     * Indonesian validation messages shared across every entity.
     *
     * @return array<string, string>
     */
    private function messages(): array
    {
        return [
            'code.required' => 'Kode wajib diisi.',
            'code.unique' => 'Kode sudah digunakan.',
            'name.required' => 'Nama wajib diisi.',
            'status.required' => 'Status wajib dipilih.',
            'status.in' => 'Status tidak valid.',
            'parent_id.exists' => 'Departemen induk yang dipilih tidak valid.',
            'department_id.exists' => 'Departemen yang dipilih tidak valid.',
            'branch_id.exists' => 'Cabang yang dipilih tidak valid.',
            'level_order.integer' => 'Urutan jenjang harus berupa angka.',
            'latitude.numeric' => 'Latitude harus berupa angka.',
            'latitude.between' => 'Latitude harus di antara -90 dan 90.',
            'longitude.numeric' => 'Longitude harus berupa angka.',
            'longitude.between' => 'Longitude harus di antara -180 dan 180.',
            'radius_meter.integer' => 'Radius harus berupa angka.',
            'start_time.date_format' => 'Jam masuk tidak valid.',
            'end_time.date_format' => 'Jam keluar tidak valid.',
            'late_tolerance_minutes.integer' => 'Toleransi keterlambatan harus berupa angka.',
        ];
    }
}
