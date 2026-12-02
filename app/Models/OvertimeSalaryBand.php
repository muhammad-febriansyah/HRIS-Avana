<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One row of the "tabel golongan gaji" overtime table: from a basic wage of
 * `min_basic` upward, overtime pays a flat `hourly_rate` per payable hour,
 * until the next row's `min_basic` takes over.
 */
final class OvertimeSalaryBand extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'min_basic' => 'decimal:2',
            'hourly_rate' => 'decimal:2',
        ];
    }

    public function scopeForTenant(Builder $query, int|string $tenantId): Builder
    {
        return $query->where('tenant_id', $tenantId);
    }

    /**
     * The band a basic wage falls in: the highest row starting at or below
     * it. A wage between two rows takes the lower one; a wage below the first
     * row has no band.
     */
    public static function forBasic(int $tenantId, float $basic): ?self
    {
        return self::forTenant($tenantId)
            ->where('min_basic', '<=', $basic)
            ->orderByDesc('min_basic')
            ->first();
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}
