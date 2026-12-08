<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One band of the rate table a Master Gaji sets for a "Per Hari Tepat Waktu"
 * component: an employee who reached between `min_days` and `max_days` on-time
 * days (no upper end when null) is paid `amount` for each of them. The
 * component itself only keeps the counting rules; the rupiah lives here.
 */
final class SalaryMasterComponentTier extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'min_days' => 'integer',
            'max_days' => 'integer',
            'amount' => 'decimal:2',
        ];
    }

    public function scopeForTenant(Builder $query, int|string $tenantId): Builder
    {
        return $query->where('tenant_id', $tenantId);
    }

    /** Whether a count of on-time days falls in this band. */
    public function covers(int $days): bool
    {
        return $days >= $this->min_days && ($this->max_days === null || $days <= $this->max_days);
    }

    public function masterComponent(): BelongsTo
    {
        return $this->belongsTo(SalaryMasterComponent::class, 'salary_master_component_id');
    }
}
