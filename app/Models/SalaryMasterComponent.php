<?php

namespace App\Models;

use App\Casts\EncryptedDecimal;
use App\Concerns\HasEncryptedFigures;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class SalaryMasterComponent extends Model
{
    use HasEncryptedFigures;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'included' => 'boolean',
            'is_bpjs_exempt' => 'boolean',
            'amount' => EncryptedDecimal::class,
            'is_prorate' => 'boolean',
            'is_kompensasi' => 'boolean',
        ];
    }

    public function salaryMaster(): BelongsTo
    {
        return $this->belongsTo(SalaryMaster::class);
    }

    /** The rate bands this template sets for a Per Hari Tepat Waktu component. */
    public function tiers(): HasMany
    {
        return $this->hasMany(SalaryMasterComponentTier::class, 'salary_master_component_id')->orderBy('min_days');
    }

    public function component(): BelongsTo
    {
        return $this->belongsTo(PayrollComponent::class, 'payroll_component_id');
    }
}
