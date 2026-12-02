<?php

namespace App\Models;

use App\Casts\EncryptedString;
use App\Concerns\Auditable;
use App\Concerns\HasPublicId;
use App\Support\Pii;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

final class Employee extends Model
{
    use Auditable, HasPublicId, SoftDeletes;

    /**
     * Sentinel the Atasan Langsung pickers post for "Tidak ada — Approver
     * Puncak". A deliberate choice, unlike an empty value which only means the
     * field was left untouched.
     */
    public const NO_MANAGER = 'none';

    /**
     * Sentinel for "belum ditentukan": nobody is recorded above this person
     * *yet*, which is not the same as declaring them the top of the chain.
     *
     * Without it the very first employee of a new tenant could only be saved as
     * an approver puncak — the picker had no colleagues to offer, so the sole
     * selectable entry was NO_MANAGER, and a rank-and-file hire silently gained
     * self-approving leave, overtime and reimbursement.
     */
    public const UNASSIGNED_MANAGER = 'unassigned';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'birth_date' => 'date',
            'join_date' => 'date',
            'resign_date' => 'date',
            'custom_data' => 'array',
            'is_top_approver' => 'boolean',
            'attendance_exempt' => 'boolean',
            'nik' => EncryptedString::class,
            'anonymized_at' => 'datetime',
        ];
    }

    /**
     * Keep `nik_hash` in step with the encrypted NIK.
     *
     * The ciphertext differs on every write, so nothing can be found by
     * searching it. The hash is the only way a duplicate NIK can still be
     * caught, and it has to be maintained wherever the column is written —
     * the admin form, the bulk import, ESS and the mobile profile all write it.
     */
    protected static function booted(): void
    {
        self::saving(static function (self $employee): void {
            // Recomputed unconditionally rather than only when the NIK changed:
            // the model is unguarded, so a request that named `nik_hash`
            // directly would otherwise leave the lookup pointing at a number
            // the row does not hold, and a duplicate NIK would slip past.
            // Assigning an unchanged value marks nothing dirty, so this costs
            // one hash and no extra column in the update.
            $employee->nik_hash = Pii::hash($employee->nik);
        });
    }

    /** The payroll cycle this employee is paid on: their payday group's, or monthly. */
    public function payrollCycle(): string
    {
        return $this->payday?->cycle ?? Payday::CYCLE_MONTHLY;
    }

    /**
     * Employees paid on a payroll cycle. An employee outside any payday group,
     * or in one that never chose a cycle, is paid monthly.
     */
    public function scopeOnPayrollCycle(Builder $query, string $cycle): Builder
    {
        if ($cycle === Payday::CYCLE_MONTHLY) {
            return $query->where(fn (Builder $inner) => $inner
                ->whereNull('payday_id')
                ->orWhereHas('payday', fn (Builder $payday) => $payday
                    ->whereNull('cycle')
                    ->orWhere('cycle', Payday::CYCLE_MONTHLY)));
        }

        return $query->whereHas('payday', fn (Builder $payday) => $payday->where('cycle', $cycle));
    }

    public function scopeForTenant(Builder $query, int|string $tenantId): Builder
    {
        return $query->where('tenant_id', $tenantId);
    }

    /**
     * @param  array<int, int>  $branchIds
     */
    public function scopeForBranches(Builder $query, array $branchIds): Builder
    {
        return $query->whereIn('branch_id', $branchIds);
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function workLocation(): BelongsTo
    {
        return $this->belongsTo(WorkLocation::class);
    }

    /**
     * The attendance scope actually in force for this employee: their own
     * override when set, otherwise the tenant policy's default.
     */
    public function effectiveAttendanceScope(AttendancePolicy $policy): string
    {
        $scope = $this->attendance_scope ?? $policy->attendance_scope ?? AttendancePolicy::SCOPE_ASSIGNED;

        // An unrecognised value must never silently loosen the geofence.
        return in_array($scope, AttendancePolicy::SCOPES, true)
            ? $scope
            : AttendancePolicy::SCOPE_ASSIGNED;
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function position(): BelongsTo
    {
        return $this->belongsTo(Position::class);
    }

    public function salaryMaster(): BelongsTo
    {
        return $this->belongsTo(SalaryMaster::class);
    }

    public function jobLevel(): BelongsTo
    {
        return $this->belongsTo(JobLevel::class);
    }

    public function salaryGrade(): BelongsTo
    {
        return $this->belongsTo(SalaryGrade::class);
    }

    public function payday(): BelongsTo
    {
        return $this->belongsTo(Payday::class);
    }

    public function manager(): BelongsTo
    {
        return $this->belongsTo(self::class, 'manager_id');
    }

    public function subordinates(): HasMany
    {
        return $this->hasMany(self::class, 'manager_id');
    }

    public function contracts(): HasMany
    {
        return $this->hasMany(EmployeeContract::class);
    }

    public function documents(): HasMany
    {
        return $this->hasMany(EmployeeDocument::class);
    }

    public function bankAccounts(): HasMany
    {
        return $this->hasMany(EmployeeBankAccount::class);
    }

    /**
     * The account payroll pays into: the one flagged primary, else the oldest.
     *
     * Reads the loaded collection rather than querying, so the transfer file
     * does not run one statement per employee.
     */
    public function primaryBankAccount(): ?EmployeeBankAccount
    {
        return $this->bankAccounts->firstWhere('is_primary', true)
            ?? $this->bankAccounts->first();
    }

    public function emergencyContacts(): HasMany
    {
        return $this->hasMany(EmployeeEmergencyContact::class);
    }

    public function dependents(): HasMany
    {
        return $this->hasMany(EmployeeDependent::class);
    }

    public function careerHistories(): HasMany
    {
        return $this->hasMany(EmployeeCareerHistory::class);
    }

    public function assetAssignments(): HasMany
    {
        return $this->hasMany(AssetAssignment::class);
    }

    public function leaveRequests(): HasMany
    {
        return $this->hasMany(LeaveRequest::class);
    }

    /**
     * Payslip lines produced for this employee, one per payroll run.
     */
    public function payrollItems(): HasMany
    {
        return $this->hasMany(PayrollRunItem::class);
    }

    public function taxProfile(): HasOne
    {
        return $this->hasOne(TaxProfile::class);
    }

    public function bpjsProfile(): HasOne
    {
        return $this->hasOne(EmployeeBpjsProfile::class);
    }

    public function bpjsPrograms(): HasMany
    {
        return $this->hasMany(EmployeeBpjsProgram::class);
    }

    /**
     * Likes this employee has given, used to mark the feed without a query per
     * post.
     */
    public function socialLikes(): HasMany
    {
        return $this->hasMany(SocialPostLike::class);
    }
}
