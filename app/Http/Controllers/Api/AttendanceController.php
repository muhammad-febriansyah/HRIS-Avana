<?php

namespace App\Http\Controllers\Api;

use App\Concerns\ResolvesApiEmployee;
use App\Http\Controllers\Controller;
use App\Models\Attendance;
use App\Models\AttendanceChallenge;
use App\Models\AttendancePolicy;
use App\Models\AttendanceSelfie;
use App\Models\Employee;
use App\Models\EmployeeFaceEmbedding;
use App\Models\FaceScanLog;
use App\Models\WorkLocation;
use App\Models\WorkLocationWifi;
use App\Services\FaceRecognitionException;
use App\Services\FaceRecognitionService;
use App\Services\FaceScanLogger;
use App\Services\LeaveAttendanceMarker;
use App\Services\TrackingService;
use App\Support\DeviceIntegrity;
use App\Support\Notifier;
use App\Support\PrivateFile;
use App\Support\Roster;
use App\Support\TenantTime;
use Carbon\CarbonInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Employee self-service attendance: today status, monthly history, and a single
 * clock endpoint (type = in|out) with GPS + optional selfie.
 */
class AttendanceController extends Controller
{
    use ResolvesApiEmployee;

    /** How long a clock-in stays "today's" when it is still unclosed. */
    private const OPEN_SHIFT_WINDOW_HOURS = 16;

    /** A clock-in this soon after a clock-out is a double tap, not a new day. */
    private const CLOCK_IN_AFTER_OUT_GAP_MINUTES = 30;

    /**
     * How long before a rostered shift starts its day takes over: from then on
     * a forgotten clock-out from an earlier shift is left as it is (the day
     * still counts, with only a clock-in) instead of being offered again.
     */
    private const SHIFT_TAKEOVER_HOURS = 3;

    /**
     * How long after a night shift ends a clock-in is still read as that
     * night, not as the start of a new day.
     */
    private const NIGHT_SHIFT_TAIL_HOURS = 3;

    /**
     * One wording whether the phone is on another network or the office has no
     * WiFi registered: the employee can only act on the first. A missing
     * registration is told to HR on the Kebijakan Absensi screen instead, and
     * the last sentence leads there for whoever is already on the office WiFi.
     */
    private const NOT_ON_OFFICE_WIFI = 'Anda tidak bisa absen karena tidak menggunakan WiFi kantor. Sambungkan HP ke WiFi kantor, lalu coba lagi. Jika sudah tersambung, hubungi HR.';

    public function __construct(
        private readonly FaceScanLogger $scanLogger,
        private readonly FaceRecognitionService $faceRecognition,
        private readonly TrackingService $trackingService,
    ) {}

    public function today(Request $request): JsonResponse
    {
        $employee = $this->currentEmployee($request);
        $zone = TenantTime::zoneForBranch($employee->tenant_id, $employee->branch_id);
        $record = $this->todayRecord($employee->tenant_id, $employee->id, $zone);
        $policy = AttendancePolicy::resolve($employee->tenant_id);
        $enrolledFace = EmployeeFaceEmbedding::where('employee_id', $employee->id)->first();

        return response()->json([
            'data' => $this->todayShape($record, $zone),
            // Lets the app decide up front whether to force face enrollment or
            // fetch a liveness challenge before showing the clock button.
            'requirements' => [
                // recognition | detection | off — drives the app's face flow.
                'face_mode' => $policy->face_mode ?? AttendancePolicy::FACE_MODE_RECOGNITION,
                // block | flag — whether a face the scanner never captured (or
                // that fails to match) refuses the punch or merely marks it.
                // Without this the app enforces "block" for every tenant, which
                // strands an employee at a camera their own policy would have
                // let them walk past.
                'face_enforcement' => $policy->face_enforcement ?? 'block',
                'device_binding_enabled' => (bool) ($policy->device_binding_enabled ?? true),
                'require_face_enrollment' => (bool) $policy->require_face_enrollment,
                'require_liveness_challenge' => (bool) $policy->require_liveness_challenge,
                // radius | wifi | radius_or_wifi | radius_and_wifi — tells the
                // app whether to read the connected WiFi before clocking.
                'location_mode' => $policy->locationMode(),
                'face_enrolled' => $enrolledFace?->isCompatibleWith(
                    $this->faceRecognition->expectedModelVersion(),
                ) ?? false,
                // Whether "home" is a legal choice today, so the app can offer
                // the mode selector instead of letting the user earn a 422.
                'wfh_approved_today' => LeaveAttendanceMarker::wfhCovers(
                    $employee->tenant_id,
                    $employee->id,
                    Carbon::now($zone)->toDateString(),
                ),
                // Set when a clock-in would be refused for want of a shift, so
                // the app says so before the camera opens instead of after
                // the face scan.
                'clock_in_blocked_reason' => $record?->clock_in_at === null
                    ? $this->noShiftReason(
                        $employee,
                        Roster::workDateFor((int) $employee->tenant_id, (int) $employee->id, Carbon::now($zone)),
                    ) ?? $this->nightShiftTailReason($employee, Carbon::now($zone))
                    : null,
                // So the app labels times with the clock they were taken on.
                'timezone' => $zone,
                'timezone_label' => TenantTime::shortLabel($zone),
            ],
        ]);
    }

    /**
     * Issue a single-use, short-lived liveness challenge. The client must echo
     * the returned nonce with its next clock action, so a captured payload
     * cannot be replayed.
     */
    public function challenge(Request $request): JsonResponse
    {
        $employee = $this->currentEmployee($request);

        AttendanceChallenge::where('employee_id', $employee->id)
            ->where('expires_at', '<', now())
            ->delete();

        $challenge = AttendanceChallenge::create([
            'tenant_id' => $employee->tenant_id,
            'employee_id' => $employee->id,
            'nonce' => (string) Str::uuid().Str::random(12),
            'purpose' => 'clock',
            'expires_at' => now()->addMinutes(2),
        ]);

        return response()->json(['data' => [
            'nonce' => $challenge->nonce,
            'expires_at' => $challenge->expires_at->toIso8601String(),
        ]]);
    }

    /**
     * The employee's allowed work locations (with geofence radius) so the app
     * can auto-detect whether the user is inside an office area.
     *
     * `scope` travels with them: without it the app would keep reporting "di
     * luar area" for a WFA employee whose clock-in the server accepts anyway.
     */
    public function workLocations(Request $request): JsonResponse
    {
        $employee = $this->currentEmployee($request);
        $scope = $employee->effectiveAttendanceScope(AttendancePolicy::resolve($employee->tenant_id));

        // Under WFA there is no office to be measured against, but the offices
        // are still worth sending so the app can name the nearest one.
        $locations = $scope === AttendancePolicy::SCOPE_ANYWHERE
            ? $this->allowedWorkLocations($employee, AttendancePolicy::SCOPE_ANY_BRANCH)
            : $this->allowedWorkLocations($employee, $scope);

        $data = $locations
            ->map(fn (WorkLocation $w): array => [
                'id' => $w->id,
                'name' => $w->name,
                'latitude' => $w->latitude !== null ? (float) $w->latitude : null,
                'longitude' => $w->longitude !== null ? (float) $w->longitude : null,
                'radius' => (int) ($w->radius_meter ?? 0),
            ])
            ->values();

        return response()->json(['data' => $data, 'scope' => $scope]);
    }

    public function history(Request $request): JsonResponse
    {
        $employee = $this->currentEmployee($request);
        $month = $request->query('month', now()->format('Y-m'));
        $start = Carbon::parse($month.'-01')->startOfMonth();

        $records = Attendance::forTenant($employee->tenant_id)
            ->where('employee_id', $employee->id)
            ->whereBetween('date', [$start->toDateString(), $start->copy()->endOfMonth()->toDateString()])
            ->orderByDesc('date')
            ->get()
            ->map(fn (Attendance $a): array => [
                'id' => $a->id,
                'date' => $a->date instanceof Carbon ? $a->date->toDateString() : $a->date,
                'clock_in' => $a->clock_in_at?->format('H:i'),
                'clock_out' => $a->clock_out_at?->format('H:i'),
                'status' => $a->status,
                'work_minutes' => (int) $a->work_minutes,
            ]);

        return response()->json(['data' => $records, 'meta' => ['month' => $month]]);
    }

    public function clock(Request $request): JsonResponse
    {
        $employee = $this->currentEmployee($request);

        $data = $request->validate([
            'type' => ['required', 'in:in,out'],
            'work_mode' => ['nullable', 'in:office,home'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'face_confidence' => ['nullable', 'numeric'],
            'is_mock_location' => ['nullable', 'boolean'],
            'is_rooted' => ['nullable', 'boolean'],
            'is_emulator' => ['nullable', 'boolean'],
            'is_dev_mode' => ['nullable', 'boolean'],
            'integrity_token' => ['nullable', 'string', 'max:8192'],
            'device_id' => ['nullable', 'string', 'max:191'],
            // Recorded on the face log so a punch's verdict can be traced to
            // the phone that produced it.
            'platform' => ['nullable', 'string', 'max:20'],
            'os_version' => ['nullable', 'string', 'max:60'],
            'device_model' => ['nullable', 'string', 'max:120'],
            'app_version' => ['nullable', 'string', 'max:30'],
            'nonce' => ['nullable', 'string', 'max:64'],
            // Original clock time for entries queued offline and synced later,
            // bounded to the same day. Past-day fixes go through the attendance
            // correction flow (manager-approved) so they leave an audit trail.
            // The bound itself is checked below, against the roster day.
            'clocked_at' => ['nullable', 'date'],
            // A punch queued offline may carry no coordinates at all, or ones
            // captured when the queue finally reached the network rather than
            // when the employee actually clocked. Either way the fix cannot be
            // judged against a radius; see locationCheck().
            'location_deferred' => ['nullable', 'boolean'],
            // The office WiFi the phone is on, when the app can read it. Only
            // the BSSID is matched; the SSID is kept for HR to read.
            'wifi_ssid' => ['nullable', 'string', 'max:64'],
            'wifi_bssid' => ['nullable', 'string', 'max:32'],
            'selfie' => ['nullable', 'image', 'max:4096'],
        ]);

        // Only a queued punch may defer its location: a live one always has a
        // fix to send, so the flag on its own must never open the geofence.
        $data['location_deferred'] = $request->filled('clocked_at')
            && $request->boolean('location_deferred');

        // Resolve the effective clock time; never allow a future timestamp.
        $zone = TenantTime::zoneForBranch($employee->tenant_id, $employee->branch_id);
        $clockedAt = (isset($data['clocked_at']) ? Carbon::parse($data['clocked_at']) : now())
            ->setTimezone($zone);

        if ($clockedAt->isFuture()) {
            $clockedAt = Carbon::now($zone);
        }

        // Same day means the roster day, on the office's own clock: a night
        // worker's 23:50 punch synced at 00:10 still belongs to tonight's
        // shift, and must not be refused as yesterday's.
        $now = Carbon::now($zone);
        $earliest = Carbon::parse(Roster::workDateFor((int) $employee->tenant_id, (int) $employee->id, $now), $zone)->startOfDay();

        if ($clockedAt->lessThan($earliest)) {
            throw ValidationException::withMessages([
                'clocked_at' => 'Absen offline dari hari sebelumnya tidak bisa dikirim. Ajukan koreksi absensi.',
            ]);
        }
        $data['clocked_at'] = $clockedAt;

        $policy = AttendancePolicy::resolve($employee->tenant_id);

        // 1) Device integrity — client signals now; platform attestation once
        //    provider credentials are configured. Blocks per tenant policy.
        $integrity = DeviceIntegrity::evaluate([
            'is_rooted' => $request->boolean('is_rooted'),
            'is_mock_location' => $request->boolean('is_mock_location'),
            'is_emulator' => $request->boolean('is_emulator'),
            'is_dev_mode' => $request->boolean('is_dev_mode'),
            'integrity_token' => $data['integrity_token'] ?? null,
        ], $policy);

        if ($integrity['blocked']) {
            return response()->json(['message' => $integrity['reason']], 422);
        }

        // 2) Anti-replay — consume a single-use liveness challenge when required.
        if ($policy->require_liveness_challenge) {
            $challengeError = $this->consumeChallenge($employee, $data['nonce'] ?? null);

            if ($challengeError instanceof JsonResponse) {
                return $challengeError;
            }
        }

        // 3) Face verification — mode driven by the tenant policy:
        //    recognition = 1:1 identity match; detection = live face only, no
        //    match; off = no face check at all.
        $data['face_confidence'] = null;
        $faceFlags = [];

        if ($policy->usesFaceRecognition()) {
            // Recognition: 1:1 identity match against the enrolled template.
            $enrolled = EmployeeFaceEmbedding::where('employee_id', $employee->id)->first();
            $compatible = $enrolled?->isCompatibleWith(
                $this->faceRecognition->expectedModelVersion(),
            ) ?? false;

            if (! $compatible && $policy->require_face_enrollment) {
                $message = $enrolled === null
                    ? 'Anda wajib mendaftarkan wajah terlebih dahulu sebelum absen. Buka menu Daftar Wajah.'
                    : 'Data wajah lama perlu didaftarkan ulang sebelum absensi.';
                $this->logFaceScan($request, $employee, 'blocked', 'not_enrolled', $message);

                return response()->json(['message' => $message], 422);
            }

            if ($compatible) {
                $selfie = $request->file('selfie');
                if (! $selfie instanceof UploadedFile) {
                    if ($policy->blocksFace()) {
                        $message = 'Verifikasi wajah diperlukan. Aktifkan kamera lalu coba lagi.';
                        $this->logFaceScan($request, $employee, 'blocked', 'face_missing', $message);

                        return response()->json(['message' => $message], 422);
                    }

                    $this->logFaceScan($request, $employee, 'fail', 'face_missing', 'Absen diterima tanpa wajah (kebijakan tidak memblokir)');
                    $faceFlags[] = 'face_missing';
                } else {
                    try {
                        $verification = $this->faceRecognition->verify(
                            $selfie,
                            $enrolled->recognitionEmbedding() ?? [],
                            (string) $enrolled->model_version,
                        );
                    } catch (FaceRecognitionException $exception) {
                        $message = $exception->unavailable
                            ? 'Layanan verifikasi wajah sedang tidak tersedia. Coba lagi.'
                            : 'Foto wajah tidak dapat diverifikasi. Pastikan hanya satu wajah terlihat.';
                        $this->logFaceScan(
                            $request,
                            $employee,
                            $policy->blocksFace() ? 'blocked' : 'fail',
                            $exception->reason,
                            $message,
                            ['detail' => $exception->getMessage()],
                        );

                        if ($policy->blocksFace()) {
                            return response()->json(
                                ['message' => $message],
                                $exception->unavailable ? 503 : 422,
                            );
                        }

                        $faceFlags[] = $exception->reason;
                        $verification = null;
                    }

                    if ($verification !== null) {
                        $metrics = [
                            'score' => $verification['score'],
                            'threshold' => $verification['threshold'],
                            'quality_passed' => $verification['quality_passed'],
                            'quality_reasons' => $verification['quality_reasons'],
                            'model_version' => $enrolled->model_version,
                        ];
                        $data['face_confidence'] = round($verification['score'], 4);

                        if (! $verification['quality_passed'] || ! $verification['matched']) {
                            $reason = $verification['quality_passed'] ? 'face_mismatch' : 'face_quality';
                            $message = $verification['quality_passed']
                                ? 'Wajah tidak cocok dengan data terdaftar. Coba lagi.'
                                : 'Foto wajah kurang jelas. Pastikan cahaya cukup dan wajah tidak buram.';
                            $this->logFaceScan(
                                $request,
                                $employee,
                                $policy->blocksFace() ? 'blocked' : 'fail',
                                $reason,
                                $message,
                                $metrics,
                            );

                            if ($policy->blocksFace()) {
                                return response()->json(['message' => $message], 422);
                            }

                            $faceFlags[] = $reason;
                        } else {
                            $this->logFaceScan($request, $employee, 'ok', 'face_match', null, $metrics);
                        }
                    }
                }
            }
        } elseif ($policy->usesFace()) {
            // Detection: Python confirms exactly one face; no identity match.
            $selfie = $request->file('selfie');
            if (! $selfie instanceof UploadedFile) {
                if ($policy->blocksFace()) {
                    $message = 'Verifikasi wajah diperlukan. Aktifkan kamera lalu coba lagi.';
                    $this->logFaceScan($request, $employee, 'blocked', 'face_missing', $message);

                    return response()->json(['message' => $message], 422);
                }

                $this->logFaceScan($request, $employee, 'fail', 'face_missing', 'Absen diterima tanpa wajah (kebijakan tidak memblokir)');
                $faceFlags[] = 'face_missing';
            } else {
                try {
                    $faceCount = $this->faceRecognition->detect($selfie);
                } catch (FaceRecognitionException $exception) {
                    $message = $exception->unavailable
                        ? 'Layanan deteksi wajah sedang tidak tersedia. Coba lagi.'
                        : 'Foto wajah tidak dapat dibaca. Ambil ulang foto.';
                    $this->logFaceScan(
                        $request,
                        $employee,
                        $policy->blocksFace() ? 'blocked' : 'fail',
                        $exception->reason,
                        $message,
                        ['detail' => $exception->getMessage()],
                    );

                    if ($policy->blocksFace()) {
                        return response()->json(
                            ['message' => $message],
                            $exception->unavailable ? 503 : 422,
                        );
                    }

                    $faceFlags[] = $exception->reason;
                    $faceCount = null;
                }

                if ($faceCount !== null && $faceCount !== 1) {
                    $reason = $faceCount === 0 ? 'face_missing' : 'multiple_faces';
                    $message = $faceCount === 0
                        ? 'Wajah tidak terdeteksi. Ambil ulang foto.'
                        : 'Pastikan hanya wajah Anda yang terlihat.';
                    $this->logFaceScan(
                        $request,
                        $employee,
                        $policy->blocksFace() ? 'blocked' : 'fail',
                        $reason,
                        $message,
                        ['face_count' => $faceCount],
                    );

                    if ($policy->blocksFace()) {
                        return response()->json(['message' => $message], 422);
                    }

                    $faceFlags[] = $reason;
                } elseif ($faceCount === 1) {
                    $this->logFaceScan($request, $employee, 'ok', 'face_detected', null, [
                        'face_count' => 1,
                    ]);
                }
            }
        }
        // face_mode 'off' → no face check at all.

        $data['integrity_verdict'] = $integrity['verdict'];
        $data['risk_flags'] = array_values(array_unique([
            ...$integrity['flags'],
            ...$faceFlags,
            // An unverified location is not a refusal, but it is not nothing
            // either: HR has to be able to see which punches skipped the fence.
            ...($data['location_deferred'] ? ['location_deferred'] : []),
        ]));

        return $data['type'] === 'in'
            ? $this->clockIn($request, $employee, $data)
            : $this->clockOut($request, $employee, $data);
    }

    /**
     * Record the server's verdict on the face sent with a punch, so the
     * attendance face log shows the match score next to the device-side scan
     * that produced it.
     *
     * @param  array<string, mixed>|null  $metrics
     */
    private function logFaceScan(
        Request $request,
        Employee $employee,
        string $outcome,
        string $reason,
        ?string $message = null,
        ?array $metrics = null,
    ): void {
        $this->scanLogger->record($employee, [
            'context' => FaceScanLog::CONTEXT_CLOCK,
            'outcome' => $outcome,
            'reason' => $reason,
            'message' => $message,
            'metrics' => $metrics,
            'device' => [
                'device_id' => $request->input('device_id'),
                'platform' => $request->input('platform'),
                'os_version' => $request->input('os_version'),
                'model' => $request->input('device_model'),
                'app_version' => $request->input('app_version'),
            ],
        ], $request);
    }

    /**
     * Validate and consume a liveness challenge nonce. Returns a 422 JsonResponse
     * when the nonce is missing, expired, unknown, or already used; null on success.
     */
    private function consumeChallenge(Employee $employee, ?string $nonce): ?JsonResponse
    {
        if ($nonce === null || $nonce === '') {
            return response()->json([
                'message' => 'Sesi verifikasi tidak ditemukan. Muat ulang lalu coba lagi.',
            ], 422);
        }

        $challenge = AttendanceChallenge::where('employee_id', $employee->id)
            ->where('nonce', $nonce)
            ->first();

        if ($challenge === null || ! $challenge->isUsable()) {
            return response()->json([
                'message' => 'Sesi verifikasi kedaluwarsa atau sudah dipakai. Muat ulang lalu coba lagi.',
            ], 422);
        }

        $challenge->used_at = now();
        $challenge->save();

        return null;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function clockIn(Request $request, Employee $employee, array $data): JsonResponse
    {
        $clockedAt = $data['clocked_at'];

        // A night shift is worked on the day it started, so the punch does not
        // always belong to its own calendar date.
        $workDate = Roster::workDateFor((int) $employee->tenant_id, (int) $employee->id, $clockedAt);

        // Matched with whereDate, not by equality on the raw column: the day
        // may already hold a row written through the model's date cast — an
        // Alpa the marker wrote when the shift ended, or a leave marker — and
        // a late arrival must land on that row, not beside it.
        $attendance = Attendance::query()
            ->where('tenant_id', $employee->tenant_id)
            ->where('employee_id', $employee->id)
            ->whereDate('date', $workDate)
            ->first()
            ?? new Attendance([
                'tenant_id' => $employee->tenant_id,
                'employee_id' => $employee->id,
                'date' => $workDate,
            ]);

        if ($attendance->clock_in_at !== null) {
            return response()->json(['message' => 'Anda sudah clock-in hari ini.'], 422);
        }

        // A second tap right after clocking out of a night shift lands past the
        // shift end, so it reads as the next day's clock-in — and then the real
        // arrival that afternoon is refused as "sudah clock-in". Nobody starts
        // a new day minutes after ending the last one.
        $recentClockOut = Attendance::query()
            ->where('tenant_id', $employee->tenant_id)
            ->where('employee_id', $employee->id)
            ->whereBetween('clock_out_at', [$clockedAt->copy()->subMinutes(self::CLOCK_IN_AFTER_OUT_GAP_MINUTES), $clockedAt])
            ->latest('clock_out_at')
            ->value('clock_out_at');

        if ($recentClockOut !== null) {
            return response()->json([
                'message' => 'Anda baru saja clock-out pukul '.Carbon::parse($recentClockOut)->setTimezone($clockedAt->getTimezone())->format('H:i')
                    .'. Absen masuk berikutnya dilakukan saat shift berikutnya dimulai.',
            ], 422);
        }

        // An approved leave owns the day — refuse the clock-in rather than let a
        // check-in overwrite the "Cuti" marker. Pending leave deliberately does
        // not block, or submitting one would be a way to dodge a late mark.
        if (LeaveAttendanceMarker::covers($employee->tenant_id, $employee->id, $workDate)) {
            return response()->json(['message' => 'Anda sedang cuti hari ini, tidak perlu absen.'], 422);
        }

        if (($blocked = $this->noShiftReason($employee, $workDate)) !== null) {
            return response()->json(['message' => $blocked], 422);
        }

        if (($blocked = $this->nightShiftTailReason($employee, $clockedAt)) !== null) {
            return response()->json(['message' => $blocked], 422);
        }

        $workMode = $data['work_mode'] ?? 'office';

        // Working from home is a claim the WFH approval has to back: without it,
        // anyone late or out of town could pick "home" and walk past the radius.
        if ($workMode === 'home' && ! LeaveAttendanceMarker::wfhCovers($employee->tenant_id, $employee->id, $workDate)) {
            return response()->json([
                'message' => 'Tidak ada pengajuan WFH yang disetujui untuk hari ini.',
            ], 422);
        }

        $policy = AttendancePolicy::resolve($employee->tenant_id);
        $scope = $workMode === 'home'
            // An approved WFH day answers to no office, exactly like WFA.
            ? AttendancePolicy::SCOPE_ANYWHERE
            : $employee->effectiveAttendanceScope($policy);

        $check = $this->locationCheck($request, $employee, $data, $scope, $policy);

        if ($check instanceof JsonResponse) {
            return $check;
        }

        $geofence = $check['location'];

        ['status' => $status, 'late_minutes' => $lateMinutes, 'shift_id' => $shiftId] = $this->lateAgainstShift($employee, $clockedAt, $workDate);

        $attendance->fill([
            'branch_id' => $employee->branch_id,
            // Null off-site — there is no office the clock-in belongs to.
            'work_location_id' => $geofence?->id,
            'shift_id' => $shiftId,
            'clock_in_at' => $clockedAt,
            'clock_in_lat' => $data['latitude'] ?? null,
            'clock_in_lng' => $data['longitude'] ?? null,
            'clock_in_ip' => $request->ip(),
            'clock_in_wifi_ssid' => $data['wifi_ssid'] ?? null,
            'clock_in_wifi_bssid' => WorkLocationWifi::normaliseBssid($data['wifi_bssid'] ?? null),
            'location_verified_by' => $check['verified_by'],
            'status' => $status,
            'late_minutes' => $lateMinutes,
            'work_mode' => $workMode,
            'location_status' => match (true) {
                $workMode === 'home' => 'wfh',
                // Queued offline: recorded, but never held against a radius.
                $data['location_deferred'] ?? false => 'unverified',
                $geofence === null => 'wfa',
                default => 'inside',
            },
            'face_confidence' => $data['face_confidence'] ?? null,
            'device_id' => $data['device_id'] ?? null,
            'integrity_verdict' => $data['integrity_verdict'] ?? null,
            'risk_flags' => ($data['risk_flags'] ?? []) === [] ? null : $data['risk_flags'],
        ]);
        $attendance->save();

        $trackingSession = $this->trackingService->startForAttendance($attendance, $employee);

        $this->recordSelfie($request, $attendance, $employee, $data, $clockedAt);

        Notifier::attendancePunch(
            $employee->tenant_id,
            $employee->user_id,
            'in',
            $status === 'late' ? 'Clock-in tercatat · Terlambat' : 'Clock-in tercatat',
            'Masuk pukul '.$clockedAt->format('H:i')
                .($lateMinutes > 0 ? " (telat {$lateMinutes} menit)" : ''),
            $clockedAt->toDateString(),
        );

        return response()->json([
            'message' => 'Clock-in berhasil',
            'data' => [
                ...$this->todayShape($attendance),
                'attendance_id' => $attendance->id,
                'tracking_session_id' => $trackingSession?->id,
                'tracking' => $this->trackingService->sessionShape($trackingSession),
            ],
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function clockOut(Request $request, Employee $employee, array $data): JsonResponse
    {
        $clockedAt = $data['clocked_at'];

        $attendance = $this->openAttendance($employee, $clockedAt);

        if ($attendance === null || $attendance->clock_in_at === null) {
            return response()->json(['message' => 'Anda belum clock-in hari ini.'], 422);
        }

        if ($attendance->clock_out_at !== null) {
            return response()->json(['message' => 'Anda sudah clock-out hari ini.'], 422);
        }

        // Clock-out follows the mode the day was clocked in under: someone who
        // started an approved WFH day must not be held to the office radius now.
        $policy = AttendancePolicy::resolve($employee->tenant_id);
        $scope = $attendance->work_mode === 'home'
            ? AttendancePolicy::SCOPE_ANYWHERE
            : $employee->effectiveAttendanceScope($policy);

        $check = $this->locationCheck($request, $employee, $data, $scope, $policy);

        if ($check instanceof JsonResponse) {
            return $check;
        }

        $attendance->clock_out_at = $clockedAt;
        $attendance->clock_out_lat = $data['latitude'] ?? null;
        $attendance->clock_out_lng = $data['longitude'] ?? null;
        $attendance->clock_out_ip = $request->ip();
        $attendance->work_minutes = (int) $attendance->clock_in_at->diffInMinutes($clockedAt);
        if (($data['face_confidence'] ?? null) !== null) {
            $attendance->face_confidence = $data['face_confidence'];
        }
        if (($data['device_id'] ?? null) !== null) {
            $attendance->device_id = $data['device_id'];
        }
        $attendance->integrity_verdict = $data['integrity_verdict'] ?? $attendance->integrity_verdict;
        if (($data['risk_flags'] ?? []) !== []) {
            $attendance->risk_flags = $data['risk_flags'];
        }
        $attendance->save();

        $trackingSession = $this->trackingService->completeForAttendance($attendance, $clockedAt);

        $this->recordSelfie($request, $attendance, $employee, $data, $clockedAt);

        Notifier::attendancePunch(
            $employee->tenant_id,
            $employee->user_id,
            'out',
            'Clock-out tercatat',
            'Keluar pukul '.$clockedAt->format('H:i')
                .' · '.round($attendance->work_minutes / 60, 1).' jam kerja',
            $clockedAt->toDateString(),
        );

        return response()->json([
            'message' => 'Clock-out berhasil',
            'data' => [
                ...$this->todayShape($attendance),
                'attendance_id' => $attendance->id,
                'tracking_session_id' => $trackingSession?->id,
                'tracking' => $this->trackingService->sessionShape($trackingSession),
            ],
        ]);
    }

    /**
     * Resolve clock-in status against the day's assigned shift: 'late' when the
     * clock time exceeds the shift start plus its tolerance, otherwise 'present'.
     * Returns 'present' with no shift when the day is unscheduled.
     *
     * @return array{status: string, late_minutes: int, shift_id: int|null}
     */
    /**
     * Why a clock-in on this work date is refused for want of a shift, or null
     * when it may go ahead. Only a tenant that switched on "wajib ada jadwal
     * shift" holds anyone to the roster; everywhere else an unrostered day is
     * an ordinary office day.
     */
    private function noShiftReason(Employee $employee, string $workDate): ?string
    {
        if (! AttendancePolicy::resolve($employee->tenant_id)->require_shift_schedule) {
            return null;
        }

        $schedule = Roster::scheduleFor((int) $employee->tenant_id, (int) $employee->id, $workDate);

        if ($schedule?->shift !== null) {
            return null;
        }

        return $schedule !== null
            ? 'Hari ini jadwal Anda libur, jadi tidak perlu absen.'
            : 'Anda belum punya jadwal shift hari ini, jadi belum bisa absen. Hubungi HR atau atasan untuk dibuatkan jadwal.';
    }

    /**
     * Why a clock-in just after a night shift ended is refused, or null.
     *
     * Someone who forgot to clock in for last night's shift opens the app at
     * the end of it, finds only a clock-in button and presses it. That punch
     * lands past the shift end, so it would open today's roster day at 01:05
     * and the real arrival that afternoon would be refused as "sudah clock-in".
     * Nobody starts a new day minutes after the last one ended, so until
     * today's own shift is near, a clock-in in that tail is turned away and the
     * missed night goes through an attendance correction instead.
     *
     * A day nobody rostered is left alone: there is no shift to protect.
     */
    private function nightShiftTailReason(Employee $employee, CarbonInterface $clockedAt): ?string
    {
        $tenantId = (int) $employee->tenant_id;
        $previous = $clockedAt->copy()->subDay()->toDateString();
        $night = Roster::shiftFor($tenantId, (int) $employee->id, $previous);

        if ($night === null || ! Roster::crossesMidnight($night)) {
            return null;
        }

        $end = $clockedAt->copy()->setTimeFromTimeString((string) $night->end_time);

        if ($clockedAt->lessThanOrEqualTo($end) || $clockedAt->greaterThan($end->copy()->addHours(self::NIGHT_SHIFT_TAIL_HOURS))) {
            return null;
        }

        if (Roster::scheduleFor($tenantId, (int) $employee->id, $clockedAt->toDateString()) === null
            || $this->todaysShiftTakesOver($tenantId, (int) $employee->id, $clockedAt)) {
            return null;
        }

        return 'Shift '.$night->name.' semalam sudah selesai pukul '.$end->format('H:i')
            .'. Absen masuk berikutnya dilakukan saat shift berikutnya dimulai. Jika semalam lupa absen, ajukan koreksi absensi.';
    }

    private function lateAgainstShift(Employee $employee, CarbonInterface $clockedAt, ?string $workDate = null): array
    {
        return Roster::evaluateFor($employee, $clockedAt, $workDate);
    }

    /**
     * Whether the shift rostered for the work date at $now starts within
     * SHIFT_TAKEOVER_HOURS (or already has). An unrostered day has no start to
     * go by, so it never takes over.
     */
    private function todaysShiftTakesOver(int $tenantId, int $employeeId, CarbonInterface $now): bool
    {
        $workDate = Roster::workDateFor($tenantId, $employeeId, $now);
        $shift = Roster::shiftFor($tenantId, $employeeId, $workDate);

        if ($shift === null || $shift->start_time === null) {
            return false;
        }

        $start = Carbon::parse($workDate, $now->getTimezone())->setTimeFromTimeString((string) $shift->start_time);

        return $now->greaterThanOrEqualTo($start->subHours(self::SHIFT_TAKEOVER_HOURS));
    }

    /**
     * The shift this clock-out closes.
     *
     * The roster day is tried first, which is the punch's own date on a normal
     * shift and the previous one on a night shift. Someone who overruns past
     * their shift end would fall outside that window and be told they never
     * clocked in, so a still-open clock-in from the day before is accepted as
     * long as it is under a day old.
     */
    private function openAttendance(Employee $employee, CarbonInterface $clockedAt): ?Attendance
    {
        $workDate = Roster::workDateFor((int) $employee->tenant_id, (int) $employee->id, $clockedAt);

        $onWorkDate = Attendance::forTenant($employee->tenant_id)
            ->where('employee_id', $employee->id)
            ->whereDate('date', $workDate)
            ->first();

        // A row with no clock-in (a leave or Alpa marker) is not a shift to
        // close: the night before may still be open behind it.
        if ($onWorkDate?->clock_in_at !== null) {
            return $onWorkDate;
        }

        // A forgotten clock-out stays forgotten once today.s shift is near:
        // closing it now would book a whole night as worked time.
        if ($this->todaysShiftTakesOver((int) $employee->tenant_id, (int) $employee->id, $clockedAt)) {
            return $onWorkDate;
        }

        return Attendance::forTenant($employee->tenant_id)
            ->where('employee_id', $employee->id)
            ->whereNotNull('clock_in_at')
            ->whereNull('clock_out_at')
            ->where('clock_in_at', '>=', $clockedAt->copy()->subDay())
            ->orderByDesc('clock_in_at')
            ->first() ?? $onWorkDate;
    }

    /**
     * Keep the punch's selfie, or keep nothing at all.
     *
     * A punch that reached this point has already passed geofence, liveness and
     * face checks, so a storage failure is the server's problem and must not
     * cost the employee their attendance. The row is written only once the file
     * is safely on disk: a selfie row with no file behind it renders as a broken
     * image on the attendance page and hides the fact that the photo is gone.
     *
     * @param  array<string, mixed>  $data
     */
    private function recordSelfie(Request $request, Attendance $attendance, Employee $employee, array $data, CarbonInterface $clockedAt): void
    {
        if (! $request->hasFile('selfie')) {
            return;
        }

        try {
            $path = PrivateFile::store($request->file('selfie'), 'selfies');
        } catch (RuntimeException $e) {
            Log::error('Selfie absensi gagal disimpan.', [
                'attendance_id' => $attendance->id,
                'employee_id' => $employee->id,
                'exception' => $e->getMessage(),
            ]);

            return;
        }

        AttendanceSelfie::create([
            'tenant_id' => $employee->tenant_id,
            'attendance_id' => $attendance->id,
            'employee_id' => $employee->id,
            'file_path' => $path,
            'latitude' => $data['latitude'] ?? null,
            'longitude' => $data['longitude'] ?? null,
            'captured_at' => $clockedAt,
        ]);
    }

    /**
     * Prove the employee is at an allowed work location, the way the tenant's
     * location mode asks: by GPS radius, by office WiFi, either, or both.
     *
     * Returns the matched location and how it was proven, or a 422 to reject.
     * The location is null when nothing is fenced: WFA, an approved WFH day, or
     * a punch queued offline (`location_deferred`), which is recorded unfenced
     * and flagged for review because neither its fix nor its network can be
     * trusted after the fact.
     *
     * @param  array<string, mixed>  $data
     * @return array{location: WorkLocation|null, verified_by: string|null}|JsonResponse
     */
    private function locationCheck(Request $request, Employee $employee, array $data, string $scope, AttendancePolicy $policy): array|JsonResponse
    {
        $unfenced = ['location' => null, 'verified_by' => null];
        $deferred = ($data['location_deferred'] ?? false) === true;
        $hasGps = isset($data['latitude'], $data['longitude']);
        $mode = $policy->locationMode();
        $fenced = $scope !== AttendancePolicy::SCOPE_ANYWHERE && ! $deferred;

        // GPS is required even for WFA: the point is still recorded, and the
        // mock-location check upstream is worthless without it. A queued punch
        // is the exception (see above). So is a fenced punch on a mode where
        // office WiFi alone can vouch for it — GPS often fails indoors, which
        // is exactly why a tenant turns WiFi on; the WiFi match decides below.
        $wifiCanStandIn = in_array($mode, [AttendancePolicy::LOCATION_MODE_WIFI, AttendancePolicy::LOCATION_MODE_RADIUS_OR_WIFI], true);

        if (! $hasGps && ! $deferred && ! ($fenced && $wifiCanStandIn)) {
            return response()->json([
                'message' => 'Lokasi GPS tidak terdeteksi. Aktifkan izin lokasi lalu coba lagi.',
            ], 422);
        }

        if (! $fenced) {
            return $unfenced;
        }

        $locations = $this->allowedWorkLocations($employee, $scope);

        if ($locations->isEmpty()) {
            return response()->json([
                'message' => 'Lokasi kerja belum diatur admin. Hubungi HR.',
            ], 422);
        }

        $radius = $hasGps
            ? $this->nearestLocation($locations, (float) $data['latitude'], (float) $data['longitude'])
            : null;
        $bssid = $data['wifi_bssid'] ?? null;
        $ssid = $data['wifi_ssid'] ?? null;
        $ip = $request->ip();

        $result = match ($mode) {
            AttendancePolicy::LOCATION_MODE_WIFI => $this->wifiOnly($locations, $bssid, $ip, $ssid),
            AttendancePolicy::LOCATION_MODE_RADIUS_OR_WIFI => $this->radiusOrWifi($locations, $radius, $hasGps, $bssid, $ip, $ssid),
            AttendancePolicy::LOCATION_MODE_RADIUS_AND_WIFI => $this->radiusAndWifi($radius, $bssid, $ip, $ssid),
            default => $this->radiusOnly($radius),
        };

        if ($result instanceof JsonResponse && $mode !== AttendancePolicy::LOCATION_MODE_RADIUS) {
            $this->logWifiRefusal($request, $employee, $data, $mode, $locations, $radius, $result);
        }

        return $result;
    }

    /**
     * Keep the network a refused WiFi punch came from.
     *
     * HR registers an office by its router's BSSID or public IP, and neither is
     * something an admin can read off a laptop: the BSSID only shows on the
     * phone, and a phone that falls back to mobile data reaches the server from
     * the carrier's IP, not the office's. The refusal is where both are known,
     * so it is logged with the office the employee was standing at, and the
     * Lokasi Kerja form offers the BSSID back to HR.
     *
     * @param  array<string, mixed>  $data
     * @param  Collection<int, WorkLocation>  $locations
     * @param  array{location: WorkLocation, distance: float, radius: int, inside: bool}|null  $radius
     */
    private function logWifiRefusal(
        Request $request,
        Employee $employee,
        array $data,
        string $mode,
        Collection $locations,
        ?array $radius,
        JsonResponse $refusal,
    ): void {
        // The office the punch was made at: the one whose radius it stood in,
        // or the only one the employee may use. Anything else is a guess.
        $locationId = match (true) {
            $radius !== null && $radius['inside'] => $radius['location']->id,
            $locations->count() === 1 => $locations->first()->id,
            default => null,
        };

        $this->logFaceScan(
            $request,
            $employee,
            'blocked',
            FaceScanLog::REASON_NOT_ON_OFFICE_WIFI,
            $refusal->getData(true)['message'] ?? null,
            [
                'location_mode' => $mode,
                'work_location_id' => $locationId,
                'distance_m' => $radius !== null ? round($radius['distance']) : null,
                'inside_radius' => $radius['inside'] ?? null,
                'wifi_ssid' => $data['wifi_ssid'] ?? null,
                'wifi_bssid' => WorkLocationWifi::normaliseBssid($data['wifi_bssid'] ?? null),
            ],
        );
    }

    /**
     * The allowed location closest to the point, with whether the point falls
     * inside its radius (a radius of 0 means unlimited). Null when no allowed
     * location has a pin.
     *
     * @param  Collection<int, WorkLocation>  $locations
     * @return array{location: WorkLocation, distance: float, radius: int, inside: bool}|null
     */
    private function nearestLocation(Collection $locations, float $latitude, float $longitude): ?array
    {
        $nearest = null;
        $nearestDistance = null;

        foreach ($locations as $location) {
            $distance = $location->distanceMeters($latitude, $longitude);

            if ($distance !== null && ($nearestDistance === null || $distance < $nearestDistance)) {
                $nearestDistance = $distance;
                $nearest = $location;
            }
        }

        if ($nearest === null) {
            return null;
        }

        $radius = (int) ($nearest->radius_meter ?? 0);

        return [
            'location' => $nearest,
            'distance' => $nearestDistance,
            'radius' => $radius,
            'inside' => $radius <= 0 || $nearestDistance <= $radius,
        ];
    }

    /**
     * The first allowed location whose active office WiFi matches the punch's
     * router BSSID, public IP, or WiFi name (SSID).
     *
     * @param  Collection<int, WorkLocation>  $locations
     */
    private function wifiLocation(Collection $locations, ?string $bssid, ?string $ip, ?string $ssid = null): ?WorkLocation
    {
        $match = WorkLocationWifi::query()
            ->active()
            ->whereIn('work_location_id', $locations->pluck('id')->all())
            ->get()
            ->first(fn (WorkLocationWifi $wifi): bool => $wifi->matches($bssid, $ip, $ssid));

        return $match !== null ? $locations->firstWhere('id', $match->work_location_id) : null;
    }

    /**
     * @param  array{location: WorkLocation, distance: float, radius: int, inside: bool}|null  $radius
     * @return array{location: WorkLocation, verified_by: string}|JsonResponse
     */
    private function radiusOnly(?array $radius): array|JsonResponse
    {
        if ($radius === null) {
            return response()->json(['message' => 'Titik lokasi kerja belum lengkap. Hubungi HR.'], 422);
        }

        if (! $radius['inside']) {
            return response()->json(['message' => $this->outsideMessage($radius)], 422);
        }

        return ['location' => $radius['location'], 'verified_by' => 'radius'];
    }

    /**
     * @param  Collection<int, WorkLocation>  $locations
     * @return array{location: WorkLocation, verified_by: string}|JsonResponse
     */
    private function wifiOnly(Collection $locations, ?string $bssid, ?string $ip, ?string $ssid = null): array|JsonResponse
    {
        $byWifi = $this->wifiLocation($locations, $bssid, $ip, $ssid);

        if ($byWifi !== null) {
            return ['location' => $byWifi, 'verified_by' => 'wifi'];
        }

        return response()->json(['message' => self::NOT_ON_OFFICE_WIFI], 422);
    }

    /**
     * @param  Collection<int, WorkLocation>  $locations
     * @param  array{location: WorkLocation, distance: float, radius: int, inside: bool}|null  $radius
     * @return array{location: WorkLocation, verified_by: string}|JsonResponse
     */
    private function radiusOrWifi(Collection $locations, ?array $radius, bool $hasGps, ?string $bssid, ?string $ip, ?string $ssid = null): array|JsonResponse
    {
        $byWifi = $this->wifiLocation($locations, $bssid, $ip, $ssid);

        if ($radius !== null && $radius['inside']) {
            $sameOffice = $byWifi !== null && $byWifi->is($radius['location']);

            return ['location' => $radius['location'], 'verified_by' => $sameOffice ? 'radius_wifi' : 'radius'];
        }

        if ($byWifi !== null) {
            return ['location' => $byWifi, 'verified_by' => 'wifi'];
        }

        // With a fix but no radius, none of the offices has a pin to measure
        // from, which leaves the WiFi as the only thing the employee can use.
        return response()->json([
            'message' => match (true) {
                $radius !== null => 'Anda tidak bisa absen karena berada di luar area kantor '
                    .$this->distanceLabel($radius).' dan tidak menggunakan WiFi kantor.',
                $hasGps => self::NOT_ON_OFFICE_WIFI,
                default => 'Anda tidak bisa absen karena lokasi GPS tidak terdeteksi dan tidak menggunakan WiFi kantor.',
            },
        ], 422);
    }

    /**
     * Both proofs, and for the same office: the WiFi must belong to the
     * location whose radius the employee is standing in.
     *
     * @param  array{location: WorkLocation, distance: float, radius: int, inside: bool}|null  $radius
     * @return array{location: WorkLocation, verified_by: string}|JsonResponse
     */
    private function radiusAndWifi(?array $radius, ?string $bssid, ?string $ip, ?string $ssid = null): array|JsonResponse
    {
        $byRadius = $this->radiusOnly($radius);

        if ($byRadius instanceof JsonResponse) {
            return $byRadius;
        }

        if ($this->wifiLocation(collect([$byRadius['location']]), $bssid, $ip, $ssid) === null) {
            return response()->json(['message' => self::NOT_ON_OFFICE_WIFI], 422);
        }

        return ['location' => $byRadius['location'], 'verified_by' => 'radius_wifi'];
    }

    /**
     * @param  array{location: WorkLocation, distance: float, radius: int, inside: bool}  $radius
     */
    private function outsideMessage(array $radius): string
    {
        return 'Anda di luar area kantor '.$this->distanceLabel($radius).'.';
    }

    /**
     * @param  array{location: WorkLocation, distance: float, radius: int, inside: bool}  $radius
     */
    private function distanceLabel(array $radius): string
    {
        return '('.round($radius['distance']).' m dari titik, radius '.$radius['radius'].' m)';
    }

    /**
     * The work locations a clock action may be validated against: the employee's
     * explicit assignment when set, otherwise every active work location of their
     * branch. This lets admins configure locations per branch instead of wiring
     * each employee individually.
     *
     * @return Collection<int, WorkLocation>
     */
    private function allowedWorkLocations(Employee $employee, string $scope): Collection
    {
        // Any office in the tenant will do, whatever the employee is assigned to.
        if ($scope === AttendancePolicy::SCOPE_ANY_BRANCH) {
            return WorkLocation::forTenant($employee->tenant_id)
                ->where('status', 'active')
                ->get();
        }

        if ($employee->work_location_id !== null) {
            $employee->loadMissing('workLocation');

            return $employee->workLocation !== null
                ? collect([$employee->workLocation])
                : collect();
        }

        if ($employee->branch_id === null) {
            return collect();
        }

        return WorkLocation::forTenant($employee->tenant_id)
            ->where('branch_id', $employee->branch_id)
            ->where('status', 'active')
            ->get();
    }

    private function todayRecord(int $tenantId, int $employeeId, ?string $zone = null): ?Attendance
    {
        $zone ??= (string) config('app.timezone');

        // Mid-shift at 02:00, a night worker's day is still yesterday's roster
        // row — reading today's would show them as not yet clocked in.
        $now = Carbon::now($zone);

        $record = Attendance::forTenant($tenantId)
            ->where('employee_id', $employeeId)
            ->whereDate('date', Roster::workDateFor($tenantId, $employeeId, $now))
            ->first();

        // A leave or Alpa marker on the roster day has no clock-in; the night
        // shift before it may still be open and wanting its clock-out.
        if ($record?->clock_in_at !== null) {
            return $record;
        }

        // A shift that runs past its end time, or a day that was never
        // rostered, leaves the roster lookup pointing at a row that does not
        // exist yet — while the clock-in from this afternoon is still open.
        // Showing "clock in" then would strand the worker, so a punch-in from
        // the last few hours that has not been closed is still today's.
        // Unless today.s own shift is about to start: the open punch is then
        // a forgotten clock-out, and today needs a clock-in, not that.
        if ($this->todaysShiftTakesOver($tenantId, $employeeId, $now)) {
            return $record;
        }

        return Attendance::forTenant($tenantId)
            ->where('employee_id', $employeeId)
            ->whereNotNull('clock_in_at')
            ->whereNull('clock_out_at')
            ->where('clock_in_at', '>=', $now->copy()->subHours(self::OPEN_SHIFT_WINDOW_HOURS))
            ->orderByDesc('clock_in_at')
            ->first() ?? $record;
    }

    /**
     * @return array<string, mixed>
     */
    private function todayShape(?Attendance $a, ?string $zone = null): array
    {
        $zone ??= (string) config('app.timezone');
        $nextAction = 'done';
        if ($a === null || $a->clock_in_at === null) {
            $nextAction = 'in';
        } elseif ($a->clock_out_at === null) {
            $nextAction = 'out';
        }

        return [
            'date' => Carbon::now($zone)->toDateString(),
            // Stored as the office's own wall clock, so it reads back as the
            // hour that office saw with no conversion.
            'clock_in' => $a?->clock_in_at?->format('H:i'),
            'clock_out' => $a?->clock_out_at?->format('H:i'),
            // Full ISO timestamp so the app can tick worked-hours to the second.
            // With the office's real offset (see TenantTime::storedInstant),
            // or the worked-hours ticker runs an hour short in WITA.
            'clock_in_at' => TenantTime::storedInstant($a?->clock_in_at, $zone)?->toIso8601String(),
            'next_action' => $nextAction,
            'work_mode' => $a?->work_mode,
            'summary' => [
                'status' => $a?->status,
                'work_minutes' => (int) ($a?->work_minutes ?? 0),
            ],
        ];
    }
}
