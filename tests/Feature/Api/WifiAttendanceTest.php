<?php

use App\Models\Attendance;
use App\Models\AttendancePolicy;
use App\Models\Branch;
use App\Models\FaceScanLog;
use App\Models\User;
use App\Models\WorkLocation;
use App\Models\WorkLocationWifi;
use Database\Seeders\AvanaDemoSeeder;
use Inertia\Testing\AssertableInertia;

/** The seeded Jakarta office the employee is assigned to (radius 150 m). */
const OFFICE_LAT = -6.2146;
const OFFICE_LNG = 106.8451;

/** Bandung: far outside the office radius. */
const FAR_LAT = -6.9;
const FAR_LNG = 107.6;

const OFFICE_IP = '103.47.10.20';
const OFFICE_BSSID = 'a4:2b:b0:12:34:56';

const NOT_ON_WIFI = 'Anda tidak bisa absen karena tidak menggunakan WiFi kantor. Sambungkan HP ke WiFi kantor, lalu coba lagi. Jika sudah tersambung, hubungi HR.';

beforeEach(function (): void {
    $this->seed(AvanaDemoSeeder::class);

    $this->user = User::where('email', 'bagus.p@nusantara.co.id')->firstOrFail();
    $this->employee = $this->user->employee;
    $this->office = $this->employee->workLocation;

    Attendance::where('employee_id', $this->employee->id)
        ->whereDate('date', now()->toDateString())
        ->delete();

    $this->token = $this->postJson('/api/v1/auth/login', [
        'device_id' => 'pest-device',
        'email' => 'bagus.p@nusantara.co.id',
        'password' => 'password',
    ])->json('access_token');

    $this->clockIn = function (array $payload, string $ip = '198.51.100.7') {
        $this->app['auth']->forgetGuards();

        return $this->withHeader('Authorization', 'Bearer '.$this->token)
            ->withServerVariables(['REMOTE_ADDR' => $ip])
            ->postJson('/api/v1/me/attendance/clock', $payload + ['type' => 'in']);
    };

    $this->todayAttendance = fn (): Attendance => Attendance::where('employee_id', $this->employee->id)
        ->whereDate('date', now()->toDateString())
        ->firstOrFail();
});

function setLocationMode(int $tenantId, string $mode): void
{
    $policy = AttendancePolicy::resolve($tenantId);
    $policy->location_mode = $mode;
    $policy->save();
}

function registerOfficeWifi(WorkLocation $location, array $attributes = []): WorkLocationWifi
{
    return WorkLocationWifi::factory()->create([
        'tenant_id' => $location->tenant_id,
        'work_location_id' => $location->id,
        'public_ip' => OFFICE_IP,
        'bssid' => OFFICE_BSSID,
        ...$attributes,
    ]);
}

it('keeps radius-only as the default and records the network of every punch', function (): void {
    ($this->clockIn)(['latitude' => OFFICE_LAT, 'longitude' => OFFICE_LNG, 'wifi_ssid' => 'Kantor'], OFFICE_IP)
        ->assertOk();

    $attendance = ($this->todayAttendance)();

    expect($attendance->location_verified_by)->toBe('radius')
        ->and($attendance->clock_in_ip)->toBe(OFFICE_IP)
        ->and($attendance->clock_in_wifi_ssid)->toBe('Kantor');
});

it('ignores office WiFi under radius-only mode', function (): void {
    registerOfficeWifi($this->office);

    ($this->clockIn)(['latitude' => FAR_LAT, 'longitude' => FAR_LNG], OFFICE_IP)
        ->assertStatus(422)
        ->assertJsonPath('message', fn (string $m): bool => str_contains($m, 'di luar area'));
});

it('accepts a WiFi-mode punch from the office public IP, wherever GPS says', function (): void {
    setLocationMode($this->employee->tenant_id, AttendancePolicy::LOCATION_MODE_WIFI);
    registerOfficeWifi($this->office, ['bssid' => null]);

    ($this->clockIn)(['latitude' => FAR_LAT, 'longitude' => FAR_LNG], OFFICE_IP)->assertOk();

    $attendance = ($this->todayAttendance)();

    expect($attendance->location_verified_by)->toBe('wifi')
        ->and($attendance->work_location_id)->toBe($this->office->id)
        ->and($attendance->location_status)->toBe('inside');
});

it('matches the router BSSID however the app formats it', function (): void {
    setLocationMode($this->employee->tenant_id, AttendancePolicy::LOCATION_MODE_WIFI);
    registerOfficeWifi($this->office, ['public_ip' => null]);

    ($this->clockIn)([
        'latitude' => FAR_LAT,
        'longitude' => FAR_LNG,
        'wifi_bssid' => 'A4-2B-B0-12-34-56',
    ])->assertOk();

    expect(($this->todayAttendance)()->clock_in_wifi_bssid)->toBe(OFFICE_BSSID);
});

it('matches the WiFi name (SSID) case-insensitively even when IP changes or is omitted', function (): void {
    setLocationMode($this->employee->tenant_id, AttendancePolicy::LOCATION_MODE_WIFI);
    registerOfficeWifi($this->office, [
        'ssid' => 'kabdeo',
        'bssid' => null,
        'public_ip' => '182.8.33.140',
    ]);

    ($this->clockIn)([
        'latitude' => FAR_LAT,
        'longitude' => FAR_LNG,
        'wifi_ssid' => '"KABDEO"',
    ], '101.255.109.178')->assertOk();

    expect(($this->todayAttendance)()->location_verified_by)->toBe('wifi');
});

it('never matches an unknown SSID placeholder', function (): void {
    expect(WorkLocationWifi::normaliseSsid('<unknown ssid>'))->toBeNull()
        ->and(WorkLocationWifi::normaliseSsid('  '))->toBeNull()
        ->and(WorkLocationWifi::normaliseSsid('"Kabdeo"'))->toBe('kabdeo');
});

it('refuses a WiFi-mode punch off the office network, even inside the radius', function (): void {
    setLocationMode($this->employee->tenant_id, AttendancePolicy::LOCATION_MODE_WIFI);
    registerOfficeWifi($this->office);

    ($this->clockIn)(['latitude' => OFFICE_LAT, 'longitude' => OFFICE_LNG])
        ->assertStatus(422)
        ->assertJsonPath('message', NOT_ON_WIFI);
});

it('never blames the setup on the employee\'s phone, whatever WiFi is missing', function (string $mode, ?string $registered): void {
    setLocationMode($this->employee->tenant_id, $mode);

    if ($registered === 'inactive') {
        registerOfficeWifi($this->office, ['status' => 'inactive']);
    }

    if ($registered === 'elsewhere') {
        registerOfficeWifi(WorkLocation::create([
            'tenant_id' => $this->employee->tenant_id,
            'branch_id' => Branch::create(['tenant_id' => $this->employee->tenant_id, 'name' => 'Medan', 'code' => 'MDN-WIFI'])->id,
            'name' => 'Kantor Medan',
            'latitude' => FAR_LAT,
            'longitude' => FAR_LNG,
            'radius_meter' => 200,
            'status' => 'active',
        ]));
    }

    ($this->clockIn)(['latitude' => OFFICE_LAT, 'longitude' => OFFICE_LNG], OFFICE_IP)
        ->assertStatus(422)
        ->assertJsonPath('message', NOT_ON_WIFI);
})->with([
    'WiFi only' => AttendancePolicy::LOCATION_MODE_WIFI,
    'radius and WiFi' => AttendancePolicy::LOCATION_MODE_RADIUS_AND_WIFI,
])->with([
    'none registered' => null,
    'registered but inactive' => 'inactive',
    'registered at another office' => 'elsewhere',
]);

it('does not count an inactive office network', function (): void {
    setLocationMode($this->employee->tenant_id, AttendancePolicy::LOCATION_MODE_WIFI);
    registerOfficeWifi($this->office, ['status' => 'inactive']);

    ($this->clockIn)(['latitude' => OFFICE_LAT, 'longitude' => OFFICE_LNG], OFFICE_IP)
        ->assertStatus(422);
});

it('never trusts the placeholder BSSID a phone reports without permission', function (): void {
    expect(WorkLocationWifi::normaliseBssid('02:00:00:00:00:00'))->toBeNull()
        ->and(WorkLocationWifi::normaliseBssid(''))->toBeNull()
        ->and(WorkLocationWifi::normaliseBssid('A4:2B:B0:12:34:56'))->toBe(OFFICE_BSSID);
});

it('accepts either proof under radius-or-WiFi', function (): void {
    setLocationMode($this->employee->tenant_id, AttendancePolicy::LOCATION_MODE_RADIUS_OR_WIFI);
    registerOfficeWifi($this->office);

    ($this->clockIn)(['latitude' => FAR_LAT, 'longitude' => FAR_LNG], OFFICE_IP)->assertOk();

    expect(($this->todayAttendance)()->location_verified_by)->toBe('wifi');
});

it('lets office WiFi stand in for a missing GPS fix under radius-or-WiFi', function (): void {
    setLocationMode($this->employee->tenant_id, AttendancePolicy::LOCATION_MODE_RADIUS_OR_WIFI);
    registerOfficeWifi($this->office);

    ($this->clockIn)([], OFFICE_IP)->assertOk();

    expect(($this->todayAttendance)()->location_verified_by)->toBe('wifi');
});

it('records both proofs when a radius-or-WiFi punch has both', function (): void {
    setLocationMode($this->employee->tenant_id, AttendancePolicy::LOCATION_MODE_RADIUS_OR_WIFI);
    registerOfficeWifi($this->office);

    ($this->clockIn)(['latitude' => OFFICE_LAT, 'longitude' => OFFICE_LNG], OFFICE_IP)->assertOk();

    expect(($this->todayAttendance)()->location_verified_by)->toBe('radius_wifi');
});

it('explains both failures under radius-or-WiFi', function (): void {
    setLocationMode($this->employee->tenant_id, AttendancePolicy::LOCATION_MODE_RADIUS_OR_WIFI);
    registerOfficeWifi($this->office);

    ($this->clockIn)(['latitude' => FAR_LAT, 'longitude' => FAR_LNG])
        ->assertStatus(422)
        ->assertJsonPath('message', fn (string $m): bool => preg_match(
            '/\AAnda tidak bisa absen karena berada di luar area kantor \(\d+ m dari titik, radius 150 m\) dan tidak menggunakan WiFi kantor\.\z/',
            $m,
        ) === 1);
});

it('still requires GPS under radius-or-WiFi when the WiFi does not match', function (): void {
    setLocationMode($this->employee->tenant_id, AttendancePolicy::LOCATION_MODE_RADIUS_OR_WIFI);
    registerOfficeWifi($this->office);

    ($this->clockIn)([])
        ->assertStatus(422)
        ->assertJsonPath('message', 'Anda tidak bisa absen karena lokasi GPS tidak terdeteksi dan tidak menggunakan WiFi kantor.');
});

it('does not blame GPS under radius-or-WiFi when the office has no pin', function (): void {
    setLocationMode($this->employee->tenant_id, AttendancePolicy::LOCATION_MODE_RADIUS_OR_WIFI);
    registerOfficeWifi($this->office);
    $this->office->update(['latitude' => null, 'longitude' => null]);

    ($this->clockIn)(['latitude' => OFFICE_LAT, 'longitude' => OFFICE_LNG])
        ->assertStatus(422)
        ->assertJsonPath('message', NOT_ON_WIFI);
});

it('requires both the radius and that office\'s WiFi under radius-and-WiFi', function (): void {
    setLocationMode($this->employee->tenant_id, AttendancePolicy::LOCATION_MODE_RADIUS_AND_WIFI);
    registerOfficeWifi($this->office);

    ($this->clockIn)(['latitude' => OFFICE_LAT, 'longitude' => OFFICE_LNG])
        ->assertStatus(422)
        ->assertJsonPath('message', NOT_ON_WIFI);

    ($this->clockIn)(['latitude' => FAR_LAT, 'longitude' => FAR_LNG], OFFICE_IP)
        ->assertStatus(422)
        ->assertJsonPath('message', fn (string $m): bool => str_contains($m, 'di luar area'));

    ($this->clockIn)(['latitude' => OFFICE_LAT, 'longitude' => OFFICE_LNG], OFFICE_IP)->assertOk();

    expect(($this->todayAttendance)()->location_verified_by)->toBe('radius_wifi');
});

it('does not accept another office\'s WiFi under radius-and-WiFi', function (): void {
    setLocationMode($this->employee->tenant_id, AttendancePolicy::LOCATION_MODE_RADIUS_AND_WIFI);

    $policy = AttendancePolicy::resolve($this->employee->tenant_id);
    $policy->attendance_scope = AttendancePolicy::SCOPE_ANY_BRANCH;
    $policy->save();

    $otherOffice = WorkLocation::create([
        'tenant_id' => $this->employee->tenant_id,
        'branch_id' => Branch::create(['tenant_id' => $this->employee->tenant_id, 'name' => 'Bandung', 'code' => 'BDG-WIFI'])->id,
        'name' => 'Kantor Bandung',
        'latitude' => FAR_LAT,
        'longitude' => FAR_LNG,
        'radius_meter' => 200,
        'status' => 'active',
    ]);
    registerOfficeWifi($otherOffice);

    ($this->clockIn)(['latitude' => OFFICE_LAT, 'longitude' => OFFICE_LNG], OFFICE_IP)
        ->assertStatus(422)
        ->assertJsonPath('message', NOT_ON_WIFI);
});

it('skips WiFi checks entirely for WFA', function (): void {
    setLocationMode($this->employee->tenant_id, AttendancePolicy::LOCATION_MODE_WIFI);

    $policy = AttendancePolicy::resolve($this->employee->tenant_id);
    $policy->attendance_scope = AttendancePolicy::SCOPE_ANYWHERE;
    $policy->save();

    ($this->clockIn)(['latitude' => FAR_LAT, 'longitude' => FAR_LNG])->assertOk();

    $attendance = ($this->todayAttendance)();

    expect($attendance->location_status)->toBe('wfa')
        ->and($attendance->location_verified_by)->toBeNull();
});

it('applies the WiFi rule to clock-out and records its IP', function (): void {
    setLocationMode($this->employee->tenant_id, AttendancePolicy::LOCATION_MODE_WIFI);
    registerOfficeWifi($this->office);

    ($this->clockIn)(['latitude' => FAR_LAT, 'longitude' => FAR_LNG], OFFICE_IP)->assertOk();

    ($this->clockIn)(['type' => 'out', 'latitude' => FAR_LAT, 'longitude' => FAR_LNG])
        ->assertStatus(422);

    ($this->clockIn)(['type' => 'out', 'latitude' => FAR_LAT, 'longitude' => FAR_LNG], OFFICE_IP)
        ->assertOk();

    expect(($this->todayAttendance)()->clock_out_ip)->toBe(OFFICE_IP);
});

it('tells the app which location mode applies', function (): void {
    setLocationMode($this->employee->tenant_id, AttendancePolicy::LOCATION_MODE_RADIUS_OR_WIFI);

    $this->withHeader('Authorization', 'Bearer '.$this->token)
        ->getJson('/api/v1/me/attendance/today')
        ->assertOk()
        ->assertJsonPath('requirements.location_mode', 'radius_or_wifi');
});

it('remembers the router a refused WiFi punch came from and offers it to HR', function (): void {
    // Only the office IP is registered, and the phone reached the server over
    // mobile data — the case where IP matching can never work.
    setLocationMode($this->employee->tenant_id, AttendancePolicy::LOCATION_MODE_WIFI);
    registerOfficeWifi($this->office, ['bssid' => null]);

    ($this->clockIn)([
        'latitude' => OFFICE_LAT,
        'longitude' => OFFICE_LNG,
        'wifi_ssid' => 'BASEMENT IT',
        'wifi_bssid' => 'C4:6E:1F:AA:BB:CC',
    ], '182.3.37.75')
        ->assertStatus(422)
        ->assertJsonPath('message', NOT_ON_WIFI);

    $log = FaceScanLog::where('employee_id', $this->employee->id)
        ->where('reason', FaceScanLog::REASON_NOT_ON_OFFICE_WIFI)
        ->sole();

    expect($log->metrics['wifi_bssid'])->toBe('c4:6e:1f:aa:bb:cc')
        ->and($log->metrics['wifi_ssid'])->toBe('BASEMENT IT')
        ->and($log->metrics['work_location_id'])->toBe($this->office->id)
        ->and($log->ip_address)->toBe('182.3.37.75');

    // HR sees it on the work location and adds it…
    $admin = User::where('email', 'rina.a@nusantara.co.id')->firstOrFail();
    $this->withoutVite();
    $this->actingAs($admin)
        ->get('/avana/perusahaan')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where("network.bssid_suggestions.{$this->office->id}.0.bssid", 'c4:6e:1f:aa:bb:cc')
            ->where("network.bssid_suggestions.{$this->office->id}.0.ssid", 'BASEMENT IT')
            ->where("network.bssid_suggestions.{$this->office->id}.0.employees", 1));

    registerOfficeWifi($this->office, ['public_ip' => null, 'bssid' => 'c4:6e:1f:aa:bb:cc', 'ssid' => 'BASEMENT IT']);

    // …and the same phone on the same mobile data now clocks in.
    ($this->clockIn)([
        'latitude' => OFFICE_LAT,
        'longitude' => OFFICE_LNG,
        'wifi_ssid' => 'BASEMENT IT',
        'wifi_bssid' => 'C4:6E:1F:AA:BB:CC',
    ], '182.3.37.75')->assertOk();

    expect(($this->todayAttendance)()->location_verified_by)->toBe('wifi');
});

it('stops suggesting a router once it is registered', function (): void {
    setLocationMode($this->employee->tenant_id, AttendancePolicy::LOCATION_MODE_WIFI);
    registerOfficeWifi($this->office, ['bssid' => null]);

    ($this->clockIn)([
        'latitude' => OFFICE_LAT,
        'longitude' => OFFICE_LNG,
        'wifi_bssid' => OFFICE_BSSID,
    ], '182.3.37.75')->assertStatus(422);

    WorkLocationWifi::where('work_location_id', $this->office->id)->update(['bssid' => OFFICE_BSSID]);

    $admin = User::where('email', 'rina.a@nusantara.co.id')->firstOrFail();
    $this->withoutVite();
    $this->actingAs($admin)
        ->get('/avana/perusahaan')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->missing("network.bssid_suggestions.{$this->office->id}"));
});

it('suggests detected WiFi names even when the phone did not report a BSSID', function (): void {
    setLocationMode($this->employee->tenant_id, AttendancePolicy::LOCATION_MODE_WIFI);

    ($this->clockIn)([
        'latitude' => OFFICE_LAT,
        'longitude' => OFFICE_LNG,
        'wifi_ssid' => 'IndiHome-Kantor',
    ], '182.3.37.75')->assertStatus(422);

    $admin = User::where('email', 'rina.a@nusantara.co.id')->firstOrFail();
    $this->withoutVite();
    $this->actingAs($admin)
        ->get('/avana/perusahaan')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where("network.bssid_suggestions.{$this->office->id}.0.ssid", 'IndiHome-Kantor')
            ->where("network.bssid_suggestions.{$this->office->id}.0.bssid", null)
            ->where("network.bssid_suggestions.{$this->office->id}.0.employees", 1));
});
