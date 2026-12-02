<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One band of a "Per Hari Tepat Waktu" component: an employee who reached
 * between `min_days` and `max_days` on-time days (no upper end when null) is
 * paid `amount` for each of them.
 */
final class PayrollComponentTier extends Model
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

    public function component(): BelongsTo
    {
        return $this->belongsTo(PayrollComponent::class, 'payroll_component_id');
    }
}
