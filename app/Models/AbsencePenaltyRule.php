<?php

namespace App\Models;

use Database\Factories\AbsencePenaltyRuleFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Collection;

/**
 * One band of a tenant's Alpa fine table (Sanksi Absensi → Denda Alpa):
 * "Alpa 3 hari ke atas dalam satu periode: Rp300.000". The band is matched
 * against the Alpa days in an employee's payroll attendance window, so the
 * fine is a payroll-period figure rather than a per-date penalty row.
 *
 * A band with chosen employees applies to them only; one without applies to
 * everyone. An employee who has bands of their own is judged by those alone —
 * the company wrote them because the general table does not fit that person.
 */
final class AbsencePenaltyRule extends Model
{
    /** @use HasFactory<AbsencePenaltyRuleFactory> */
    use HasFactory;

    /** The amount is charged for every Alpa day in the period. */
    public const MODE_PER_DAY = 'per_day';

    /** The amount is charged once when the period's Alpa days fall in the band. */
    public const MODE_PER_PERIOD = 'per_period';

    /** Deducts basic wage proportionally (basic / day divisor * Alpa days). */
    public const MODE_PROPORTIONAL = 'proportional';

    /** @var array<int, string> */
    public const MODES = [self::MODE_PER_DAY, self::MODE_PER_PERIOD, self::MODE_PROPORTIONAL];

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'min_days' => 'integer',
            'max_days' => 'integer',
            'amount' => 'decimal:2',
            'replaces_proration' => 'boolean',
            'is_active' => 'boolean',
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

    /**
     * The employees this band is narrowed to; none means everyone.
     *
     * @return BelongsToMany<Employee, $this>
     */
    public function employees(): BelongsToMany
    {
        return $this->belongsToMany(Employee::class, 'absence_penalty_rule_employee');
    }

    /**
     * The active bands that judge one employee: their own when the company
     * wrote any, otherwise the ones that apply to everyone.
     *
     * @return Collection<int, AbsencePenaltyRule>
     */
    public static function bandsFor(int $tenantId, int $employeeId): Collection
    {
        $active = self::query()
            ->forTenant($tenantId)
            ->where('is_active', true)
            ->with('employees:id')
            ->get();

        $own = $active->filter(
            fn (self $rule): bool => $rule->employees->contains('id', $employeeId),
        );

        return ($own->isNotEmpty() ? $own : $active->filter(
            fn (self $rule): bool => $rule->employees->isEmpty(),
        ))->values();
    }

    /**
     * The band covering a number of Alpa days, narrowest first so "3–5 hari"
     * wins over an open-ended "1 hari ke atas" when both match.
     *
     * @param  Collection<int, AbsencePenaltyRule>  $bands
     */
    public static function match(Collection $bands, int $days): ?self
    {
        if ($days < 1) {
            return null;
        }

        return $bands
            ->filter(fn (self $rule): bool => $days >= $rule->min_days
                && ($rule->max_days === null || $days <= $rule->max_days))
            ->sortBy(fn (self $rule): int => ($rule->max_days ?? PHP_INT_MAX) - $rule->min_days)
            ->first();
    }

    /**
     * What the band charges for a period with the given Alpa days.
     */
    public function fineFor(int $days): float
    {
        if ($this->mode === self::MODE_PROPORTIONAL) {
            return 0.0;
        }

        $amount = (float) $this->amount;

        return round($this->mode === self::MODE_PER_PERIOD ? $amount : $amount * $days, 2);
    }

    /**
     * Alpa day counts below the table's last band that no band covers, as
     * inclusive ranges — "2 hari" between a 1-day band and a 3-day one.
     *
     * @param  Collection<int, AbsencePenaltyRule>  $bands
     * @return list<array{from: int, to: int}>
     */
    public static function gaps(Collection $bands): array
    {
        if ($bands->isEmpty()) {
            return [];
        }

        $ceiling = (int) $bands->max(fn (self $rule): int => $rule->max_days ?? $rule->min_days);
        $gaps = [];
        $start = null;

        for ($day = 1; $day <= $ceiling; $day++) {
            $covered = self::match($bands, $day) !== null;

            if (! $covered && $start === null) {
                $start = $day;
            }

            if ($covered && $start !== null) {
                $gaps[] = ['from' => $start, 'to' => $day - 1];
                $start = null;
            }
        }

        if ($start !== null) {
            $gaps[] = ['from' => $start, 'to' => $ceiling];
        }

        return $gaps;
    }
}
