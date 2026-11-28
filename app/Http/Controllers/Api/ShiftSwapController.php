<?php

namespace App\Http\Controllers\Api;

use App\Concerns\ResolvesApiEmployee;
use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\ShiftSchedule;
use App\Models\ShiftSwap;
use App\Services\ShiftSwapApproval;
use App\Support\Notifier;
use App\Support\Roster;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/**
 * Employee self-service shift swaps with a colleague.
 *
 * The colleague answers first (`accept` / `decline`); only an accepted swap
 * reaches an approver, through the tenant's "Tukar Shift" workflow or the
 * requester's manager. The requester may `cancel` while it is still open.
 */
class ShiftSwapController extends Controller
{
    use ResolvesApiEmployee;

    public function index(Request $request): JsonResponse
    {
        $employee = $this->currentEmployee($request);

        $data = ShiftSwap::forTenant($employee->tenant_id)
            ->where(fn ($query) => $query
                ->where('requester_id', $employee->id)
                ->orWhere('target_id', $employee->id))
            ->with([
                'requester:id,full_name',
                'target:id,full_name',
                'requesterShift:id,name,start_time,end_time',
                'targetShift:id,name,start_time,end_time',
            ])
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->get()
            ->map(fn (ShiftSwap $swap): array => $this->shape($swap, $employee));

        return response()->json(['data' => $data]);
    }

    public function store(Request $request): JsonResponse
    {
        $employee = $this->currentEmployee($request);

        $data = $request->validate([
            'target_id' => [
                'required',
                Rule::exists('employees', 'id')->where('tenant_id', $employee->tenant_id),
                Rule::notIn([$employee->id]),
            ],
            'date' => ['required', 'date', 'after_or_equal:today'],
            'reason' => ['nullable', 'string', 'max:1000'],
        ], [
            'target_id.not_in' => 'Tidak bisa tukar shift dengan diri sendiri.',
            'date.after_or_equal' => 'Tidak bisa menukar shift yang sudah lewat.',
        ]);

        $tenantId = (int) $employee->tenant_id;
        $targetId = (int) $data['target_id'];

        // Trading a day nobody is rostered on trades nothing: an approval would
        // report success and leave both schedules exactly as they were.
        $requesterSchedule = Roster::scheduleFor($tenantId, (int) $employee->id, $data['date']);
        $targetSchedule = Roster::scheduleFor($tenantId, $targetId, $data['date']);

        if ($requesterSchedule === null && $targetSchedule === null) {
            return response()->json([
                'message' => 'Belum ada jadwal untuk tanggal itu, jadi tidak ada yang bisa ditukar.',
            ], 422);
        }

        $duplicate = ShiftSwap::forTenant($tenantId)
            ->whereIn('status', ShiftSwap::OPEN_STATUSES)
            ->whereDate('date', $data['date'])
            ->where(fn ($query) => $query
                ->where(fn ($pair) => $pair->where('requester_id', $employee->id)->where('target_id', $targetId))
                ->orWhere(fn ($pair) => $pair->where('requester_id', $targetId)->where('target_id', $employee->id)))
            ->exists();

        if ($duplicate) {
            return response()->json([
                'message' => 'Sudah ada pengajuan tukar shift yang menunggu untuk tanggal itu.',
            ], 422);
        }

        // The shifts are recorded now so the colleague and the approver see
        // what was asked for, even if the roster is edited afterwards.
        $swap = ShiftSwap::create([
            'tenant_id' => $tenantId,
            'requester_id' => $employee->id,
            'target_id' => $targetId,
            'date' => $data['date'],
            'requester_shift_id' => $requesterSchedule?->shift_id,
            'target_shift_id' => $targetSchedule?->shift_id,
            'reason' => $data['reason'] ?? null,
            'status' => ShiftSwap::STATUS_AWAITING_PARTNER,
        ]);

        Notifier::shiftSwapRequested($swap);

        return response()->json([
            'message' => 'Permintaan tukar shift terkirim, menunggu persetujuan rekan',
            'data' => ['id' => $swap->id],
        ], 201);
    }

    /** The colleague agrees; the swap moves on to the approver. */
    public function accept(Request $request, ShiftSwap $swap): JsonResponse
    {
        $employee = $this->currentEmployee($request);
        $this->ensurePartnerCanAnswer($swap, $employee);

        ShiftSwapApproval::partnerAccepted($swap, (int) $request->user()->id);
        $swap->refresh();

        return response()->json([
            'message' => $swap->status === ShiftSwap::STATUS_APPROVED
                ? 'Tukar shift disetujui, jadwal sudah ditukar'
                : 'Tukar shift diterima, menunggu persetujuan atasan',
            'data' => $this->shape($swap->load(['requester:id,full_name', 'target:id,full_name', 'requesterShift', 'targetShift']), $employee),
        ]);
    }

    /** The colleague says no; the swap ends here. */
    public function decline(Request $request, ShiftSwap $swap): JsonResponse
    {
        $employee = $this->currentEmployee($request);
        $this->ensurePartnerCanAnswer($swap, $employee);

        $data = $request->validate(['reason' => ['nullable', 'string', 'max:500']]);

        ShiftSwapApproval::partnerDeclined($swap, $data['reason'] ?? null);

        return response()->json(['message' => 'Permintaan tukar shift ditolak']);
    }

    /** The requester withdraws a swap that is still open. */
    public function cancel(Request $request, ShiftSwap $swap): JsonResponse
    {
        $employee = $this->currentEmployee($request);

        abort_unless(
            (int) $swap->tenant_id === (int) $employee->tenant_id && (int) $swap->requester_id === (int) $employee->id,
            404,
        );
        abort_unless(in_array($swap->status, ShiftSwap::OPEN_STATUSES, true), 422, 'Pengajuan ini sudah diproses.');

        ShiftSwapApproval::cancel($swap);

        return response()->json(['message' => 'Pengajuan tukar shift dibatalkan']);
    }

    /**
     * What the two would trade on a date, so the form can show it before the
     * request is sent.
     */
    public function preview(Request $request): JsonResponse
    {
        $employee = $this->currentEmployee($request);

        $data = $request->validate([
            'target_id' => ['required', Rule::exists('employees', 'id')->where('tenant_id', $employee->tenant_id)],
            'date' => ['required', 'date'],
        ]);

        $tenantId = (int) $employee->tenant_id;
        $mine = Roster::scheduleFor($tenantId, (int) $employee->id, $data['date']);
        $theirs = Roster::scheduleFor($tenantId, (int) $data['target_id'], $data['date']);

        return response()->json([
            'data' => [
                'date' => Carbon::parse($data['date'])->toDateString(),
                'mine' => $this->shapeSchedule($mine),
                'theirs' => $this->shapeSchedule($theirs),
                'can_swap' => $mine !== null || $theirs !== null,
            ],
        ]);
    }

    /**
     * Colleagues the employee can request a swap with (same tenant).
     */
    public function colleagues(Request $request): JsonResponse
    {
        $employee = $this->currentEmployee($request);

        $data = Employee::forTenant($employee->tenant_id)
            ->where('id', '!=', $employee->id)
            ->where('status', 'active')
            ->orderBy('full_name')
            ->get(['id', 'full_name', 'employee_number'])
            ->map(fn (Employee $colleague): array => [
                'id' => $colleague->id,
                'name' => $colleague->full_name,
                'employee_number' => $colleague->employee_number,
            ]);

        return response()->json(['data' => $data]);
    }

    /**
     * Only the colleague named in the swap answers it, and only while it is
     * still waiting on them and the day has not passed.
     */
    private function ensurePartnerCanAnswer(ShiftSwap $swap, Employee $employee): void
    {
        abort_unless(
            (int) $swap->tenant_id === (int) $employee->tenant_id && (int) $swap->target_id === (int) $employee->id,
            404,
        );
        abort_unless($swap->status === ShiftSwap::STATUS_AWAITING_PARTNER, 422, 'Pengajuan ini sudah diproses.');
        abort_if($swap->date?->lt(Carbon::today()), 422, 'Tanggal tukar shift sudah lewat.');
    }

    /**
     * @return array<string, mixed>
     */
    private function shape(ShiftSwap $swap, Employee $viewer): array
    {
        $outgoing = (int) $swap->requester_id === (int) $viewer->id;
        $open = in_array($swap->status, ShiftSwap::OPEN_STATUSES, true);

        return [
            'id' => $swap->id,
            'date' => $swap->date?->toDateString(),
            'requester' => $swap->requester?->full_name,
            'target' => $swap->target?->full_name,
            'direction' => $outgoing ? 'outgoing' : 'incoming',
            'requester_shift' => $swap->requesterShift->name ?? 'Libur',
            'target_shift' => $swap->targetShift->name ?? 'Libur',
            'reason' => $swap->reason,
            'status' => $swap->status,
            'status_label' => $swap->statusLabel(),
            'rejection_reason' => $swap->rejection_reason,
            'can_respond' => ! $outgoing
                && $swap->status === ShiftSwap::STATUS_AWAITING_PARTNER
                && ! ($swap->date?->lt(Carbon::today()) ?? false),
            'can_cancel' => $outgoing && $open,
        ];
    }

    /**
     * @return array{shift: string, start: ?string, end: ?string}|null
     */
    private function shapeSchedule(?ShiftSchedule $schedule): ?array
    {
        if ($schedule === null) {
            return null;
        }

        $shift = Roster::shiftFor((int) $schedule->tenant_id, (int) $schedule->employee_id, $schedule->date);

        return [
            'shift' => $shift->name ?? 'Libur',
            'start' => $shift?->start_time !== null ? substr((string) $shift->start_time, 0, 5) : null,
            'end' => $shift?->end_time !== null ? substr((string) $shift->end_time, 0, 5) : null,
        ];
    }
}
