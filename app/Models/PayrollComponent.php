<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

final class PayrollComponent extends Model
{
    use SoftDeletes;

    /** The stored amount is paid for each day the employee was present. */
    public const BASIS_PER_PRESENT_DAY = 'per_present_day';

    /** The stored amount is paid for each payable overtime hour. */
    public const BASIS_PER_OVERTIME_HOUR = 'per_overtime_hour';

    /**
     * The stored amount is deducted for each day marked Alpa — a company that
     * sets a fixed "potongan tidak masuk" per person instead of docking the
     * basic wage proportionally.
     */
    public const BASIS_PER_ABSENT_DAY = 'per_absent_day';

    /**
     * Paid for each day the employee clocked in on time for a rostered shift,
     * at the rate of the band (on the component's tier table) their count of
     * such days falls in — a meal allowance that rises with punctuality.
     */
    public const BASIS_PER_ON_TIME_DAY = 'per_on_time_day';

    /** A band's figure is paid for each counted day. */
    public const TIER_RATE_PER_DAY = 'per_day';

    /** A band's figure is the month's sum, whatever the count inside the band. */
    public const TIER_RATE_PER_MONTH = 'per_month';

    /** @var list<string> */
    public const TIER_RATE_MODES = [self::TIER_RATE_PER_DAY, self::TIER_RATE_PER_MONTH];

    /**
     * Bases whose stored amount is a rate multiplied by a count from the
     * attendance record, not a month's money. They are never prorated, never
     * part of a fixed monthly wage, and never pre-filled for a month.
     *
     * @var list<string>
     */
    public const ATTENDANCE_BASES = [
        self::BASIS_PER_PRESENT_DAY,
        self::BASIS_PER_OVERTIME_HOUR,
        self::BASIS_PER_ABSENT_DAY,
        self::BASIS_PER_ON_TIME_DAY,
    ];

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'is_taxable' => 'boolean',
            'is_fixed' => 'boolean',
            'show_on_slip' => 'boolean',
            'basis_value' => 'decimal:2',
            'basis_min' => 'decimal:2',
            'basis_max' => 'decimal:2',
            'basis_cut_off_day' => 'integer',
            'tier_counts_late' => 'boolean',
            'tier_requires_shift' => 'boolean',
        ];
    }

    public function scopeForTenant(Builder $query, int|string $tenantId): Builder
    {
        return $query->where('tenant_id', $tenantId);
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    /** The rate bands of a Per Hari Tepat Waktu component, lowest first. */
    public function tiers(): HasMany
    {
        return $this->hasMany(PayrollComponentTier::class)->orderBy('min_days');
    }

    public function salaryComponents(): HasMany
    {
        return $this->hasMany(EmployeeSalaryComponent::class);
    }

    public function positionComponents(): HasMany
    {
        return $this->hasMany(PositionPayrollComponent::class);
    }

    public function formula(): BelongsTo
    {
        return $this->belongsTo(PayrollFormula::class, 'payroll_formula_id');
    }

    /**
     * The component a "Persentase" component is a percentage of. Null means
     * Gaji Pokok, which is what the setup documentation assumes.
     */
    public function percentageOf(): BelongsTo
    {
        return $this->belongsTo(self::class, 'percentage_of_component_id');
    }

    public function componentValues(): HasMany
    {
        return $this->hasMany(PayrollComponentValue::class);
    }
}
