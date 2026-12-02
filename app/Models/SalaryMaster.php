<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class SalaryMaster extends Model
{
    /** Perhitungan Overtime: statutory PP 35/2021, 1/173 × the day's multiplier. */
    public const OVERTIME_REGULAR = 'reguler';

    /** A flat per-hour component on the employee's salary is the overtime line. */
    public const OVERTIME_FLAT = 'flat';

    /** A flat rate per hour looked up from the basic wage on the Setup Lembur table. */
    public const OVERTIME_SALARY_BAND = 'tabel_gaji';

    /** @var list<string> */
    public const OVERTIME_METHODS = [self::OVERTIME_REGULAR, self::OVERTIME_FLAT, self::OVERTIME_SALARY_BAND];

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'period_day' => 'integer',
            'period_start_day' => 'integer',
            'period_end_day' => 'integer',
            'cut_off_day' => 'integer',
            'day_divisor' => 'integer',
            'overtime_start_day' => 'integer',
            'overtime_end_day' => 'integer',
            'attendance_start_day' => 'integer',
            'attendance_end_day' => 'integer',
            'probation_months' => 'integer',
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

    public function components(): HasMany
    {
        return $this->hasMany(SalaryMasterComponent::class);
    }

    public function bpjsPrograms(): HasMany
    {
        return $this->hasMany(SalaryMasterBpjsProgram::class);
    }

    public function employees(): HasMany
    {
        return $this->hasMany(Employee::class);
    }
}
