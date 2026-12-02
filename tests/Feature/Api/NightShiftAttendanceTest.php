<?php

use App\Models\Attendance;
use App\Models\AttendancePolicy;
use App\Models\Feature;
use App\Models\Shift;
use App\Models\ShiftSchedule;
use App\Models\TenantFeature;
use App\Models\User;
use App\Services\AbsenceMarker;
use App\Support\TenantTime;
use Database\Seeders\AvanaDemoSeeder;
use Illuminate\Support\Carbon;

beforeEach(function (): void {
    $this->seed(AvanaDemoSeeder::class);

    // Logging in on demand, so moving the clock forward between punches does
    // not expire the token out from under the test.
    $this->auth = function () {
        $this->app['auth']->forgetGuards();
        $token = $this->postJson('/api/v1/auth/login', [
            'device_id' => 'pest-device',
            'email' => 'bagus.p@nusantara.co.id',
            'password' => 'password',
        ])->json('access_token');
        $this->app['auth']->forgetGuards();

        return $this->withHeader('Authorization', 'Bearer '.$token);
    };

    $this->employee = User::where('email', 'bagus.p@nusantara.co.id')->firstOrFail()->employee;

    $this->malam = Shift::create([
        'tenant_id' => $this->employee->tenant_id,
        'code' => 'MALAM-T', 'name' => 'Shift Malam',
        'start_time' => '22:00:00', 'end_time' => '06:00:00',
        'late_tolerance_minutes' => 10, 'status' => 'active',
    ]);

    $this->night = '2026-08-10';

    $this->rosterNight = function (): void {
        ShiftSchedule::create([
            'tenant_id' => $this->employee->tenant_id,
            'employee_id' => $this->employee->id,
            'shift_id' => $this->malam->id,
            'date' => $this->night,
        ]);
    };

    $this->punch = function (string $at, string $type) {
        Carbon::setTestNow(Carbon::parse($at));

        return ($this->auth)()->postJson('/api/v1/me/attendance/clock', [
            'type' => $type,
            'latitude' => -6.2146,
            'longitude' => 106.8451,
        ]);
    };
});

afterEach(fn () => Carbon::setTestNow());

it('lets a night shift worker clock out after midnight', function (): void {
    ($this->rosterNight)();

    ($this->punch)($this->night.' 22:02:00', 'in')->assertOk();
    ($this->punch)('2026-08-11 06:05:00', 'out')->assertOk();

    $attendance = Attendance::where('employee_id', $this->employee->id)
        ->whereDate('date', $this->night)
        ->firstOrFail();

    // One shift on the night it started, not two half days.
    expect($attendance->clock_out_at)->not->toBeNull();
    expect((int) $attendance->work_minutes)->toBe(483);
    expect(Attendance::where('employee_id', $this->employee->id)->whereDate('date', '2026-08-11')->count())->toBe(0);
});

it('measures a small-hours arrival against the shift that started last night', function (): void {
    ($this->rosterNight)();

    ($this->punch)('2026-08-11 00:30:00', 'in')->assertOk();

    $attendance = Attendance::where('employee_id', $this->employee->id)
        ->whereDate('date', $this->night)
        ->firstOrFail();

    // 00:30 against a 22:00 start is two and a half hours late, not early.
    expect($attendance->status)->toBe('late');
    expect((int) $attendance->late_minutes)->toBe(150);
    expect((int) $attendance->shift_id)->toBe($this->malam->id);
});

it('still books a day shift on its own date', function (): void {
    $pagi = Shift::create([
        'tenant_id' => $this->employee->tenant_id,
        'code' => 'PAGI-T', 'name' => 'Pagi',
        'start_time' => '08:00:00', 'end_time' => '17:00:00',
        'late_tolerance_minutes' => 10, 'status' => 'active',
    ]);

    ShiftSchedule::create([
        'tenant_id' => $this->employee->tenant_id,
        'employee_id' => $this->employee->id,
        'shift_id' => $pagi->id,
        'date' => $this->night,
    ]);

    ($this->punch)($this->night.' 08:03:00', 'in')->assertOk();
    ($this->punch)($this->night.' 17:10:00', 'out')->assertOk();

    $attendance = Attendance::where('employee_id', $this->employee->id)
        ->whereDate('date', $this->night)
        ->firstOrFail();

    expect($attendance->status)->toBe('present');
    expect($attendance->clock_out_at)->not->toBeNull();
});

it('closes an open clock-in when the worker overruns the shift end', function (): void {
    ($this->rosterNight)();

    ($this->punch)($this->night.' 22:02:00', 'in')->assertOk();

    // Two hours past the 06:00 end — outside the night window, but the shift
    // is plainly still the one being closed.
    ($this->punch)('2026-08-11 08:00:00', 'out')->assertOk();

    expect(Attendance::where('employee_id', $this->employee->id)
        ->whereDate('date', $this->night)
        ->firstOrFail()
        ->clock_out_at)->not->toBeNull();
});

it('reports the night in progress as today for the app', function (): void {
    ($this->rosterNight)();

    ($this->punch)($this->night.' 22:02:00', 'in')->assertOk();

    Carbon::setTestNow(Carbon::parse('2026-08-11 02:00:00'));

    ($this->auth)()
        ->getJson('/api/v1/me/attendance/today')
        ->assertOk()
        // Mid-shift at 02:00 the app must not show them as not yet clocked in.
        ->assertJsonPath('data.clock_in', '22:02');
});

it('does not reach back to a night shift the employee did not work', function (): void {
    // Rostered off the night before, so a morning punch belongs to its own day.
    ShiftSchedule::create([
        'tenant_id' => $this->employee->tenant_id,
        'employee_id' => $this->employee->id,
        'shift_id' => null,
        'date' => $this->night,
    ]);

    ($this->punch)('2026-08-11 05:30:00', 'in')->assertOk();

    expect(Attendance::where('employee_id', $this->employee->id)->whereDate('date', '2026-08-11')->count())->toBe(1);
    expect(Attendance::where('employee_id', $this->employee->id)->whereDate('date', $this->night)->whereNotNull('clock_in_at')->count())->toBe(0);
});

it('tells the app that a night shift ends the next morning', function (): void {
    ($this->rosterNight)();

    Carbon::setTestNow(Carbon::parse($this->night.' 10:00:00'));

    $day = collect(($this->auth)()->getJson('/api/v1/me/schedule?start='.$this->night)->json('data'))
        ->firstWhere('date', $this->night);

    expect($day['shift_name'])->toBe('Shift Malam');
    expect($day['crosses_midnight'])->toBeTrue();
});

it('does not flag an ordinary day shift as crossing midnight', function (): void {
    $pagi = Shift::create([
        'tenant_id' => $this->employee->tenant_id,
        'code' => 'PAGI-X', 'name' => 'Pagi',
        'start_time' => '08:00:00', 'end_time' => '17:00:00',
        'late_tolerance_minutes' => 10, 'status' => 'active',
    ]);

    ShiftSchedule::create([
        'tenant_id' => $this->employee->tenant_id,
        'employee_id' => $this->employee->id,
        'shift_id' => $pagi->id,
        'date' => $this->night,
    ]);

    Carbon::setTestNow(Carbon::parse($this->night.' 10:00:00'));

    $day = collect(($this->auth)()->getJson('/api/v1/me/schedule?start='.$this->night)->json('data'))
        ->firstWhere('date', $this->night);

    expect($day['crosses_midnight'])->toBeFalse();
});

it('keeps offering clock-out after midnight for a 15:00-01:00 shift', function (): void {
    $sore = Shift::create([
        'tenant_id' => $this->employee->tenant_id,
        'code' => 'SORE-T', 'name' => 'Sore',
        'start_time' => '15:00:00', 'end_time' => '01:00:00',
        'late_tolerance_minutes' => 10, 'status' => 'active',
    ]);

    ShiftSchedule::create([
        'tenant_id' => $this->employee->tenant_id,
        'employee_id' => $this->employee->id,
        'shift_id' => $sore->id,
        'date' => $this->night,
    ]);

    ($this->punch)($this->night.' 15:02:00', 'in')->assertOk();

    foreach (['2026-08-11 00:30:00', '2026-08-11 01:40:00'] as $at) {
        Carbon::setTestNow(Carbon::parse($at));

        ($this->auth)()
            ->getJson('/api/v1/me/attendance/today')
            ->assertOk()
            ->assertJsonPath('data.next_action', 'out');
    }

    ($this->punch)('2026-08-11 01:40:00', 'out')->assertOk();
});

it('keeps offering clock-out after midnight when the day was never rostered', function (): void {
    ($this->punch)($this->night.' 15:02:00', 'in')->assertOk();

    Carbon::setTestNow(Carbon::parse('2026-08-11 00:30:00'));

    ($this->auth)()
        ->getJson('/api/v1/me/attendance/today')
        ->assertOk()
        ->assertJsonPath('data.next_action', 'out');

    ($this->punch)('2026-08-11 00:30:00', 'out')->assertOk();
});

it('lands a clock-in after an Alpa on the Alpa row and judges it late', function (): void {
    $pagi = Shift::create([
        'tenant_id' => $this->employee->tenant_id,
        'code' => 'PAGI-T', 'name' => 'Bengkel',
        'start_time' => '08:00:00', 'end_time' => '09:00:00',
        'late_tolerance_minutes' => 10, 'status' => 'active',
    ]);
    ShiftSchedule::create([
        'tenant_id' => $this->employee->tenant_id,
        'employee_id' => $this->employee->id,
        'shift_id' => $pagi->id,
        'date' => '2026-08-12',
    ]);
    TenantFeature::updateOrCreate(
        ['tenant_id' => $this->employee->tenant_id, 'feature_id' => Feature::firstOrCreate(['code' => 'attendance'], ['name' => 'Attendance', 'is_active' => true])->id],
        ['is_enabled' => true],
    );
    setAutoAlpa($this->employee->tenant_id);

    // The shift ended with no clock-in: the marker writes Alpa.
    Carbon::setTestNow(Carbon::parse('2026-08-12 09:15:00'));
    AbsenceMarker::markEnded($this->employee->tenant_id, TenantTime::now($this->employee->tenant_id));
    expect(Attendance::where('employee_id', $this->employee->id)->whereDate('date', '2026-08-12')->value('status'))->toBe('absent');

    // They turn up after all.
    ($this->punch)('2026-08-12 09:20:00', 'in')->assertOk();

    $rows = Attendance::where('employee_id', $this->employee->id)->whereDate('date', '2026-08-12')->get();

    expect($rows)->toHaveCount(1)
        ->and($rows->first()->status)->toBe('late')
        ->and($rows->first()->clock_in_at)->not->toBeNull();
});

it('refuses a double-tapped clock-in right after a night shift clock-out', function (): void {
    $siang = Shift::create([
        'tenant_id' => $this->employee->tenant_id,
        'code' => 'SIANG-T', 'name' => 'Siang Sales',
        'start_time' => '15:00:00', 'end_time' => '01:00:00',
        'late_tolerance_minutes' => 10, 'status' => 'active',
    ]);

    foreach ([$this->night, '2026-08-11'] as $date) {
        ShiftSchedule::create([
            'tenant_id' => $this->employee->tenant_id,
            'employee_id' => $this->employee->id,
            'shift_id' => $siang->id,
            'date' => $date,
        ]);
    }
    Attendance::where('employee_id', $this->employee->id)
        ->whereDate('date', '>=', $this->night)
        ->delete();

    ($this->punch)($this->night.' 14:54:00', 'in')->assertOk();
    ($this->punch)('2026-08-11 01:00:53', 'out')->assertOk();

    // The same button pressed again ten seconds later.
    ($this->punch)('2026-08-11 01:01:03', 'in')
        ->assertStatus(422)
        ->assertJsonPath('message', 'Anda baru saja clock-out pukul 01:00. Absen masuk berikutnya dilakukan saat shift berikutnya dimulai.');

    expect(Attendance::where('employee_id', $this->employee->id)->whereDate('date', '2026-08-11')->exists())->toBeFalse();

    // The real arrival for that afternoon's shift still goes through.
    ($this->punch)('2026-08-11 14:55:00', 'in')->assertOk();

    expect(Attendance::where('employee_id', $this->employee->id)->whereDate('date', '2026-08-11')->value('status'))->toBe('present');
});

describe('a tenant that requires a shift to clock in', function (): void {
    beforeEach(function (): void {
        AttendancePolicy::updateOrCreate(
            ['tenant_id' => $this->employee->tenant_id],
            ['require_shift_schedule' => true],
        );
        setAutoAlpa($this->employee->tenant_id);
        Attendance::where('employee_id', $this->employee->id)->whereDate('date', $this->night)->delete();
        ShiftSchedule::where('employee_id', $this->employee->id)->whereDate('date', $this->night)->delete();
    });

    it('refuses a clock-in on a day with no roster row', function (): void {
        ($this->punch)($this->night.' 08:00:00', 'in')
            ->assertStatus(422)
            ->assertJsonPath('message', 'Anda belum punya jadwal shift hari ini, jadi belum bisa absen. Hubungi HR atau atasan untuk dibuatkan jadwal.');

        expect(Attendance::where('employee_id', $this->employee->id)->whereDate('date', $this->night)->exists())->toBeFalse();
    });

    it('refuses a clock-in on a rostered day off', function (): void {
        ShiftSchedule::create([
            'tenant_id' => $this->employee->tenant_id,
            'employee_id' => $this->employee->id,
            'shift_id' => null,
            'date' => $this->night,
        ]);

        ($this->punch)($this->night.' 08:00:00', 'in')
            ->assertStatus(422)
            ->assertJsonPath('message', 'Hari ini jadwal Anda libur, jadi tidak perlu absen.');
    });

    it('lets a rostered employee clock in', function (): void {
        ($this->rosterNight)();

        ($this->punch)($this->night.' 22:02:00', 'in')->assertOk();
    });

    it('tells the app before the scan that today has no shift', function (): void {
        Carbon::setTestNow(Carbon::parse($this->night.' 08:00:00'));

        ($this->auth)()->getJson('/api/v1/me/attendance/today')
            ->assertOk()
            ->assertJsonPath('requirements.clock_in_blocked_reason', 'Anda belum punya jadwal shift hari ini, jadi belum bisa absen. Hubungi HR atau atasan untuk dibuatkan jadwal.');

        ($this->rosterNight)();

        ($this->auth)()->getJson('/api/v1/me/attendance/today')
            ->assertOk()
            ->assertJsonPath('requirements.clock_in_blocked_reason', null);
    });

    it('does not mark an unrostered weekday Alpa', function (): void {
        Feature::firstOrCreate(['code' => 'attendance'], ['name' => 'Attendance', 'is_active' => true]);
        TenantFeature::updateOrCreate(
            ['tenant_id' => $this->employee->tenant_id, 'feature_id' => Feature::where('code', 'attendance')->value('id')],
            ['is_enabled' => true],
        );

        AbsenceMarker::markTenant($this->employee->tenant_id, Carbon::parse($this->night));

        expect(Attendance::where('employee_id', $this->employee->id)->whereDate('date', $this->night)->exists())->toBeFalse();

        // The same weekday is an Alpa once the tenant drops the requirement.
        AttendancePolicy::where('tenant_id', $this->employee->tenant_id)->update(['require_shift_schedule' => false]);
        AbsenceMarker::markTenant($this->employee->tenant_id, Carbon::parse($this->night));

        expect(Attendance::where('employee_id', $this->employee->id)->whereDate('date', $this->night)->value('status'))->toBe('absent');
    });
});

it('still lets an unrostered employee clock in when the tenant does not require a shift', function (): void {
    Attendance::where('employee_id', $this->employee->id)->whereDate('date', $this->night)->delete();

    ($this->punch)($this->night.' 08:00:00', 'in')->assertOk();
});

it('leaves a forgotten clock-out behind once the next rostered shift is near', function (): void {
    $pagi = Shift::create([
        'tenant_id' => $this->employee->tenant_id,
        'code' => 'PAGI-T', 'name' => 'Shift Pagi',
        'start_time' => '07:00:00', 'end_time' => '17:00:00',
        'late_tolerance_minutes' => 10, 'status' => 'active',
    ]);
    ($this->rosterNight)();
    ShiftSchedule::create([
        'tenant_id' => $this->employee->tenant_id,
        'employee_id' => $this->employee->id,
        'shift_id' => $pagi->id,
        'date' => '2026-08-11',
    ]);
    Attendance::where('employee_id', $this->employee->id)->whereDate('date', '>=', $this->night)->delete();

    // Clocked in for the night shift and never clocked out.
    ($this->punch)($this->night.' 22:02:00', 'in')->assertOk();

    // Still inside the night shift: the open day is offered for clock-out.
    Carbon::setTestNow(Carbon::parse('2026-08-11 05:00:00'));
    ($this->auth)()->getJson('/api/v1/me/attendance/today')
        ->assertJsonPath('data.next_action', 'out');

    // The morning shift is near: today asks for a clock-in, not last night's out.
    Carbon::setTestNow(Carbon::parse('2026-08-11 06:30:00'));
    ($this->auth)()->getJson('/api/v1/me/attendance/today')
        ->assertJsonPath('data.next_action', 'in');

    // An old app that still taps "out" must not book the whole night as work.
    ($this->punch)('2026-08-11 06:30:00', 'out')->assertStatus(422);

    ($this->punch)('2026-08-11 06:45:00', 'in')->assertOk();

    $night = Attendance::where('employee_id', $this->employee->id)->whereDate('date', $this->night)->firstOrFail();

    // The forgotten day still counts as attended, with only its clock-in.
    expect($night->clock_out_at)->toBeNull()
        ->and($night->status)->toBe('present')
        ->and(Attendance::where('employee_id', $this->employee->id)->whereDate('date', '2026-08-11')->value('status'))->toBe('present');
});

it('turns away a clock-in pressed at the end of a night shift that was never clocked in', function (): void {
    $siang = Shift::create([
        'tenant_id' => $this->employee->tenant_id,
        'code' => 'SIANG-L', 'name' => 'Siang Sales',
        'start_time' => '15:00:00', 'end_time' => '01:00:00',
        'late_tolerance_minutes' => 10, 'status' => 'active',
    ]);

    foreach ([$this->night, '2026-08-11'] as $date) {
        ShiftSchedule::create([
            'tenant_id' => $this->employee->tenant_id,
            'employee_id' => $this->employee->id,
            'shift_id' => $siang->id,
            'date' => $date,
        ]);
    }
    Attendance::where('employee_id', $this->employee->id)->whereDate('date', '>=', $this->night)->delete();

    $message = 'Shift Siang Sales semalam sudah selesai pukul 01:00. Absen masuk berikutnya dilakukan saat shift berikutnya dimulai. Jika semalam lupa absen, ajukan koreksi absensi.';

    // The app says so before the camera opens.
    Carbon::setTestNow(Carbon::parse('2026-08-11 01:05:00'));
    ($this->auth)()->getJson('/api/v1/me/attendance/today')
        ->assertOk()
        ->assertJsonPath('requirements.clock_in_blocked_reason', $message);

    // Forgot to clock in last night; the only button left is "in" at 01:05.
    ($this->punch)('2026-08-11 01:05:41', 'in')
        ->assertStatus(422)
        ->assertJsonPath('message', $message);

    expect(Attendance::where('employee_id', $this->employee->id)->whereDate('date', '2026-08-11')->exists())->toBeFalse();

    // That afternoon's shift is still theirs to clock in to.
    ($this->punch)('2026-08-11 14:50:00', 'in')->assertOk();

    expect(Attendance::where('employee_id', $this->employee->id)->whereDate('date', '2026-08-11')->value('status'))->toBe('present');
});

it('lets a clock-in through after a night shift on a day nobody rostered', function (): void {
    $siang = Shift::create([
        'tenant_id' => $this->employee->tenant_id,
        'code' => 'SIANG-U', 'name' => 'Siang Sales',
        'start_time' => '15:00:00', 'end_time' => '01:00:00',
        'late_tolerance_minutes' => 10, 'status' => 'active',
    ]);
    ShiftSchedule::create([
        'tenant_id' => $this->employee->tenant_id,
        'employee_id' => $this->employee->id,
        'shift_id' => $siang->id,
        'date' => $this->night,
    ]);
    Attendance::where('employee_id', $this->employee->id)->whereDate('date', '>=', $this->night)->delete();

    ($this->punch)('2026-08-11 02:30:00', 'in')->assertOk();
});

it('closes a night shift that overran into a leave day', function (): void {
    $sore = Shift::create([
        'tenant_id' => $this->employee->tenant_id,
        'code' => 'SORE-C', 'name' => 'Sore',
        'start_time' => '15:00:00', 'end_time' => '01:00:00',
        'late_tolerance_minutes' => 10, 'status' => 'active',
    ]);
    ShiftSchedule::create([
        'tenant_id' => $this->employee->tenant_id,
        'employee_id' => $this->employee->id,
        'shift_id' => $sore->id,
        'date' => $this->night,
    ]);
    Attendance::where('employee_id', $this->employee->id)->whereDate('date', '>=', $this->night)->delete();

    ($this->punch)($this->night.' 15:02:00', 'in')->assertOk();

    // The next day is an approved leave: its marker row has no clock-in.
    Attendance::create([
        'tenant_id' => $this->employee->tenant_id,
        'employee_id' => $this->employee->id,
        'branch_id' => $this->employee->branch_id,
        'date' => '2026-08-11',
        'status' => 'leave',
        'late_minutes' => 0,
        'work_minutes' => 0,
    ]);

    // Twenty minutes past the shift end, the app still offers clock-out…
    Carbon::setTestNow(Carbon::parse('2026-08-11 01:20:00'));
    ($this->auth)()->getJson('/api/v1/me/attendance/today')
        ->assertOk()
        ->assertJsonPath('data.next_action', 'out')
        ->assertJsonPath('data.clock_in', '15:02');

    // …and the clock-out closes last night, leaving the leave row alone.
    ($this->punch)('2026-08-11 01:20:00', 'out')->assertOk();

    expect(Attendance::where('employee_id', $this->employee->id)->whereDate('date', $this->night)->value('clock_out_at'))->not->toBeNull()
        ->and(Attendance::where('employee_id', $this->employee->id)->whereDate('date', '2026-08-11')->value('status'))->toBe('leave');

    // Once that night is closed, the leave day reads as the leave.
    ($this->auth)()->getJson('/api/v1/me/attendance/today')
        ->assertJsonPath('data.summary.status', 'leave');
});

it('accepts a night shift clock-in queued offline before midnight and synced after', function (): void {
    ($this->rosterNight)();
    Attendance::where('employee_id', $this->employee->id)->whereDate('date', '>=', $this->night)->delete();

    Carbon::setTestNow(Carbon::parse('2026-08-11 00:10:00'));

    ($this->auth)()->postJson('/api/v1/me/attendance/clock', [
        'type' => 'in',
        'latitude' => -6.2146,
        'longitude' => 106.8451,
        'clocked_at' => $this->night.' 22:01:00',
    ])->assertOk();

    expect(Attendance::where('employee_id', $this->employee->id)->whereDate('date', $this->night)->value('status'))->toBe('present');

    // A day worker's yesterday stays a correction, not an offline sync.
    ($this->auth)()->postJson('/api/v1/me/attendance/clock', [
        'type' => 'in',
        'latitude' => -6.2146,
        'longitude' => 106.8451,
        'clocked_at' => '2026-08-09 21:00:00',
    ])->assertStatus(422)->assertJsonValidationErrors(['clocked_at']);
});
