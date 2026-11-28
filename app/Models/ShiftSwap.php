<?php

namespace App\Models;

use Database\Factories\ShiftSwapFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One employee asking a colleague to trade their rostered shifts on a date.
 *
 * Lifecycle: `awaiting_partner` (the colleague has to agree) → `pending` (on
 * the approver's desk) → `approved` (roster swapped) or `rejected`. The
 * colleague may `declined` instead, and the requester may `cancelled` while
 * it is still open.
 *
 * @property Carbon|null $date
 * @property Carbon|null $partner_responded_at
 * @property Carbon|null $decided_at
 */
final class ShiftSwap extends Model
{
    /** @use HasFactory<ShiftSwapFactory> */
    use HasFactory;

    public const STATUS_AWAITING_PARTNER = 'awaiting_partner';

    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_DECLINED = 'declined';

    public const STATUS_CANCELLED = 'cancelled';

    /**
     * Statuses a swap can still move out of.
     *
     * @var array<int, string>
     */
    public const OPEN_STATUSES = [self::STATUS_AWAITING_PARTNER, self::STATUS_PENDING];

    /**
     * Indonesian labels for every status.
     *
     * @var array<string, string>
     */
    public const STATUS_LABELS = [
        self::STATUS_AWAITING_PARTNER => 'Menunggu Rekan',
        self::STATUS_PENDING => 'Menunggu Persetujuan',
        self::STATUS_APPROVED => 'Disetujui',
        self::STATUS_REJECTED => 'Ditolak',
        self::STATUS_DECLINED => 'Ditolak Rekan',
        self::STATUS_CANCELLED => 'Dibatalkan',
    ];

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'date' => 'date',
            'partner_responded_at' => 'datetime',
            'decided_at' => 'datetime',
        ];
    }

    /**
     * Keep `employee_id` equal to `requester_id`: the approval engine, the MSS
     * queue and the notifier find a request's owner through `employee_id`.
     */
    protected static function booted(): void
    {
        self::saving(function (ShiftSwap $swap): void {
            $swap->employee_id = $swap->requester_id;
        });
    }

    /**
     * @param  Builder<ShiftSwap>  $query
     * @return Builder<ShiftSwap>
     */
    public function scopeForTenant(Builder $query, int|string $tenantId): Builder
    {
        return $query->where('tenant_id', $tenantId);
    }

    public function statusLabel(): string
    {
        return self::STATUS_LABELS[$this->status] ?? (string) $this->status;
    }

    /** @return BelongsTo<Tenant, $this> */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    /** @return BelongsTo<Employee, $this> */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'requester_id');
    }

    /**
     * The requester under the name every approvable request uses for its owner.
     *
     * @return BelongsTo<Employee, $this>
     */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'requester_id');
    }

    /** @return BelongsTo<Employee, $this> */
    public function target(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'target_id');
    }

    /** @return BelongsTo<Shift, $this> */
    public function requesterShift(): BelongsTo
    {
        return $this->belongsTo(Shift::class, 'requester_shift_id');
    }

    /** @return BelongsTo<Shift, $this> */
    public function targetShift(): BelongsTo
    {
        return $this->belongsTo(Shift::class, 'target_shift_id');
    }
}
