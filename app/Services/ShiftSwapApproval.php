<?php

namespace App\Services;

use App\Models\ApprovalRequest;
use App\Models\Employee;
use App\Models\ShiftSwap;
use App\Support\Notifier;
use App\Support\Roster;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Every move a shift swap can make, in one place, so a swap decided on a
 * workflow's last step, from the web approval centre, from the MSS queue on a
 * phone, or from the shift-swap screen itself lands in exactly the same state.
 *
 * The colleague answers first. Only once they agree does the swap reach an
 * approver — through the tenant's "Tukar Shift" workflow when one exists,
 * otherwise the requester's manager.
 */
final class ShiftSwapApproval
{
    /**
     * The colleague agreed: hand the swap to whoever approves it.
     *
     * A requester at the top of the approval chain has nobody above them, so
     * their swap is approved on the spot, as their other requests are.
     */
    public static function partnerAccepted(ShiftSwap $swap, ?int $actorUserId): void
    {
        $requester = Employee::forTenant((int) $swap->tenant_id)->find((int) $swap->requester_id);

        $swap->update([
            'status' => ShiftSwap::STATUS_PENDING,
            'partner_responded_at' => Carbon::now(),
            'current_approver_id' => $requester?->manager_id,
        ]);

        if ($requester === null) {
            return;
        }

        if ($requester->is_top_approver) {
            self::finalize($swap, $actorUserId);

            return;
        }

        if (! ApprovalEngine::start($swap, $requester)) {
            // No workflow for this tenant: the engine announces nothing, so
            // the manager the swap is now routed to is told here.
            Notifier::requestAwaitingApproval($swap, array_filter([(int) $requester->manager_id]));
        }
    }

    /** The colleague said no; the swap ends without reaching an approver. */
    public static function partnerDeclined(ShiftSwap $swap, ?string $reason = null): void
    {
        $swap->update([
            'status' => ShiftSwap::STATUS_DECLINED,
            'partner_responded_at' => Carbon::now(),
            'rejection_reason' => $reason,
            'current_approver_id' => null,
        ]);

        Notifier::shiftSwapPartnerDeclined($swap);
    }

    /** The requester withdrew the swap while it was still open. */
    public static function cancel(ShiftSwap $swap): void
    {
        DB::transaction(function () use ($swap): void {
            $swap->update([
                'status' => ShiftSwap::STATUS_CANCELLED,
                'current_approver_id' => null,
            ]);

            // A workflow instance left pending would keep the swap in an
            // approver's group queue after it stopped existing for anyone.
            ApprovalRequest::query()
                ->where('approvable_type', ShiftSwap::class)
                ->where('approvable_id', $swap->getKey())
                ->where('status', 'pending')
                ->update(['status' => 'cancelled']);
        });
    }

    /**
     * Approve the swap and trade the two rosters.
     *
     * The shifts are read from the roster rather than the request, so an
     * approval that lands after someone edited the roster swaps what is
     * actually there. A day with no row is a day off and swaps as one — that
     * is what the requester saw when they asked.
     */
    public static function finalize(ShiftSwap $swap, ?int $actorUserId): void
    {
        $tenantId = (int) $swap->tenant_id;
        $date = $swap->date;

        // A row with no shift is a day off HR set, and trades as one; only a
        // missing row falls back to what was asked for.
        $requesterSchedule = Roster::scheduleFor($tenantId, (int) $swap->requester_id, $date);
        $targetSchedule = Roster::scheduleFor($tenantId, (int) $swap->target_id, $date);
        $requesterShift = $requesterSchedule !== null ? $requesterSchedule->shift_id : $swap->requester_shift_id;
        $targetShift = $targetSchedule !== null ? $targetSchedule->shift_id : $swap->target_shift_id;

        DB::transaction(function () use ($swap, $tenantId, $date, $requesterShift, $targetShift, $actorUserId): void {
            Roster::assign($tenantId, (int) $swap->requester_id, $date, $targetShift);
            Roster::assign($tenantId, (int) $swap->target_id, $date, $requesterShift);

            // current_approver_id stays: the manager's MSS history finds the
            // swaps they decided through it.
            $swap->update([
                'status' => ShiftSwap::STATUS_APPROVED,
                'decided_by' => $actorUserId,
                'decided_at' => Carbon::now(),
                'rejection_reason' => null,
            ]);
        });
    }

    /** Turn the swap down; both rosters stay as they are. */
    public static function reject(ShiftSwap $swap, ?int $actorUserId, ?string $reason = null): void
    {
        $swap->update([
            'status' => ShiftSwap::STATUS_REJECTED,
            'decided_by' => $actorUserId,
            'decided_at' => Carbon::now(),
            'rejection_reason' => $reason,
        ]);
    }
}
