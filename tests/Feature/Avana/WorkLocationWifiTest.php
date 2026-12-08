<?php

use App\Models\Attendance;
use App\Models\AttendancePolicy;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WorkLocation;
use App\Models\WorkLocationWifi;
use Database\Seeders\AvanaDemoSeeder;
use Inertia\Testing\AssertableInertia as Assert;

use function Pest\Laravel\actingAs;

beforeEach(function (): void {
    $this->withoutVite();
    $this->seed(AvanaDemoSeeder::class);

    $this->admin = User::where('email', 'rina.a@nusantara.co.id')->firstOrFail();
    $this->employee = User::where('email', 'bagus.p@nusantara.co.id')->firstOrFail()->employee;
    $this->office = $this->employee->workLocation;
    $this->wifiUrl = "/avana/perusahaan/work-locations/{$this->office->id}/wifis";
});

it('registers an office WiFi with a normalised BSSID', function (): void {
    actingAs($this->admin)
        ->post($this->wifiUrl, [
            'ssid' => ' Labedo-Office ',
            'bssid' => 'A4-2B-B0-12-34-56',
            'public_ip' => '103.47.10.20',
            'status' => 'active',
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $wifi = $this->office->wifis()->sole();

    expect($wifi->ssid)->toBe('Labedo-Office')
        ->and($wifi->bssid)->toBe('a4:2b:b0:12:34:56')
        ->and($wifi->public_ip)->toBe('103.47.10.20')
        ->and($wifi->tenant_id)->toBe($this->office->tenant_id);
});

it('registers an office WiFi by its name (SSID) alone', function (): void {
    actingAs($this->admin)
        ->post($this->wifiUrl, ['ssid' => ' Labedo-Office ', 'status' => 'active'])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $wifi = $this->office->wifis()->sole();

    expect($wifi->ssid)->toBe('Labedo-Office')
        ->and($wifi->bssid)->toBeNull()
        ->and($wifi->public_ip)->toBeNull();
});

it('rejects malformed BSSIDs and IPs', function (): void {
    actingAs($this->admin)
        ->post($this->wifiUrl, [
            'ssid' => 'Labedo-Office',
            'bssid' => 'not-a-mac',
            'public_ip' => '999.1.1.1',
            'status' => 'active',
        ])
        ->assertSessionHasErrors(['bssid', 'public_ip']);
});

it('updates and deletes an office WiFi', function (): void {
    $wifi = WorkLocationWifi::factory()->create([
        'tenant_id' => $this->office->tenant_id,
        'work_location_id' => $this->office->id,
    ]);

    actingAs($this->admin)
        ->put("{$this->wifiUrl}/{$wifi->id}", [
            'ssid' => 'Lantai 2',
            'bssid' => '',
            'public_ip' => '103.47.10.21',
            'status' => 'inactive',
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect($wifi->fresh())
        ->ssid->toBe('Lantai 2')
        ->bssid->toBeNull()
        ->status->toBe('inactive');

    actingAs($this->admin)->delete("{$this->wifiUrl}/{$wifi->id}")->assertRedirect();

    expect(WorkLocationWifi::find($wifi->id))->toBeNull();
});

it('keeps another tenant\'s work locations out of reach', function (): void {
    $otherTenant = Tenant::create([
        'name' => 'PT Lain', 'company_name' => 'PT Lain', 'slug' => 'lain', 'status' => 'active',
    ]);
    $foreign = WorkLocation::create([
        'tenant_id' => $otherTenant->id,
        'name' => 'Kantor Lain',
        'status' => 'active',
    ]);

    actingAs($this->admin)
        ->post("/avana/perusahaan/work-locations/{$foreign->id}/wifis", [
            'ssid' => 'X',
            'public_ip' => '103.47.10.20',
            'status' => 'active',
        ])
        ->assertNotFound();
});

it('forbids employees without company setup rights', function (): void {
    actingAs($this->employee->user)
        ->post($this->wifiUrl, ['ssid' => 'X', 'public_ip' => '103.47.10.20', 'status' => 'active'])
        ->assertForbidden();
});

it('offers the admin\'s own IP and frequent radius-verified clock-in IPs', function (): void {
    $punch = fn (string $ip, string $verifiedBy, int $daysAgo) => Attendance::create([
        'tenant_id' => $this->office->tenant_id,
        'employee_id' => $this->employee->id,
        'work_location_id' => $this->office->id,
        'date' => now()->subDays($daysAgo)->toDateString(),
        'clock_in_at' => now()->subDays($daysAgo),
        'status' => 'present',
        'clock_in_ip' => $ip,
        'location_verified_by' => $verifiedBy,
    ]);

    $punch('103.47.10.20', 'radius', 1);
    $punch('103.47.10.20', 'radius', 2);
    $punch('114.124.1.1', 'radius', 3);
    // Proven by WiFi, not radius: not evidence of the office IP.
    $punch('198.51.100.9', 'wifi', 4);
    // Too old to suggest.
    $punch('203.0.113.5', 'radius', 45);

    WorkLocationWifi::factory()->ipOnly('114.124.1.1')->create([
        'tenant_id' => $this->office->tenant_id,
        'work_location_id' => $this->office->id,
    ]);

    actingAs($this->admin)
        ->withServerVariables(['REMOTE_ADDR' => '103.47.10.99'])
        ->get('/avana/perusahaan')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('network.current_ip', '103.47.10.99')
            ->has("network.ip_suggestions.{$this->office->id}", 1)
            ->where("network.ip_suggestions.{$this->office->id}.0.ip", '103.47.10.20')
            ->where("network.ip_suggestions.{$this->office->id}.0.punches", 2)
            ->has('workLocations.0.wifis'));
});

it('saves the location mode on the attendance policy', function (): void {
    actingAs($this->admin)->put('/avana/absensi/kebijakan', [
        'attendance_scope' => 'assigned',
        'location_mode' => 'radius_or_wifi',
        'face_enforcement' => 'block',
        'integrity_enforcement' => 'block',
    ])->assertRedirect()->assertSessionHasNoErrors();

    expect(AttendancePolicy::resolve($this->admin->tenant_id)->locationMode())->toBe('radius_or_wifi');

    actingAs($this->admin)->put('/avana/absensi/kebijakan', [
        'attendance_scope' => 'assigned',
        'location_mode' => 'bluetooth',
        'face_enforcement' => 'block',
        'integrity_enforcement' => 'block',
    ])->assertSessionHasErrors('location_mode');
});
