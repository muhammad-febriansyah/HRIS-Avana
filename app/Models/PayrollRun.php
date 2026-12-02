<?php

namespace App\Models;

use App\Casts\EncryptedDecimal;
use App\Casts\EncryptedJson;
use App\Concerns\Auditable;
use App\Concerns\HasEncryptedFigures;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class PayrollRun extends Model
{
    use Auditable, HasEncryptedFigures;

    /**
     * A queued job is computing the figures. Nothing may approve, lock,
     * import over or re-run it until the job finishes or is given up on.
     */
    public const STATUS_CALCULATING = 'calculating';

    /** The queued job died; `failure_message` says why. A re-run starts over. */
    public const STATUS_FAILED = 'failed';

    /** Figures are still being computed; a re-run replaces all of them. */
    public const STATUS_CALCULATED = 'calculated';

    /** Reviewed and signed off, but not yet final — a re-run resets approval. */
    public const STATUS_APPROVED = 'approved';

    /** Final: nothing recomputes, so this is what the employee is paid. */
    public const STATUS_LOCKED = 'locked';

    /** Figures produced by the salary engine from the data in the system. */
    public const SOURCE_ENGINE = 'engine';

    /** Figures uploaded from a file; they never passed through the engine. */
    public const SOURCE_IMPORT = 'import';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'total_gross' => EncryptedDecimal::class,
            'total_deduction' => EncryptedDecimal::class,
            'total_tax' => EncryptedDecimal::class,
            'total_net' => EncryptedDecimal::class,
            'employee_count' => 'integer',
            'approved_at' => 'datetime',
            'reconciliation' => EncryptedJson::class,
            'revision' => 'integer',
            'superseded_at' => 'datetime',
            'computed_at' => 'datetime',
            'rejected_at' => 'datetime',
            'progress_total' => 'integer',
            'progress_done' => 'integer',
            'calculation_started_at' => 'datetime',
        ];
    }

    public function scopeForTenant(Builder $query, int|string $tenantId): Builder
    {
        return $query->where('tenant_id', $tenantId);
    }

    /**
     * The revision still in play. A superseded run is history: its figures are
     * what a past payslip stated, and nothing recomputes into it.
     */
    public function scopeCurrent(Builder $query): Builder
    {
        return $query->whereNull('superseded_at');
    }

    /**
     * Whether a job is still computing this run. One marked calculating for
     * longer than the stale window belongs to a worker that died; it no
     * longer blocks a fresh run.
     */
    public function isCalculating(): bool
    {
        if ($this->status !== self::STATUS_CALCULATING) {
            return false;
        }

        $startedAt = $this->calculation_started_at;

        return $startedAt === null
            || $startedAt->greaterThan(now()->subMinutes((int) config('payroll.stale_after_minutes', 30)));
    }

    /** Whether this run has been closed off by a later revision. */
    public function isSuperseded(): bool
    {
        return $this->superseded_at !== null;
    }

    /**
     * @param  array<int, int|string>  $branchIds
     */
    public function scopeForBranches(Builder $query, array $branchIds): Builder
    {
        return $query->whereIn('branch_id', $branchIds);
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function period(): BelongsTo
    {
        return $this->belongsTo(PayrollPeriod::class, 'payroll_period_id');
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(PayrollRunItem::class);
    }
}
