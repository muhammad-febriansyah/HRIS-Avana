<?php

use App\Models\AttendancePolicy;
use App\Models\User;
use App\Models\WorkLocationWifi;
use Database\Seeders\AvanaDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

use function Pest\Laravel\actingAs;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(AvanaDemoSeeder::class);
    $this->admin = User::where('email', 'rina.a@nusantara.co.id')->firstOrFail();
    actingAs($this->admin);
});

it('saves the location mode picked on the attendance policy', function (): void {
    $page = visit('/avana/absensi/kebijakan');

    $page->assertSee('Verifikasi Lokasi')
        ->assertSee('Radius GPS')
        ->assertSee('WiFi kantor')
        ->assertSee('Radius DAN WiFi kantor')
        ->click('text="Radius ATAU WiFi kantor"')
        ->click('Simpan Kebijakan')
        ->assertSee('Kebijakan absensi tersimpan')
        ->assertNoJavascriptErrors();

    expect(AttendancePolicy::resolve($this->admin->tenant_id)->locationMode())
        ->toBe(AttendancePolicy::LOCATION_MODE_RADIUS_OR_WIFI);
});

it('registers the admin\'s own network as office WiFi from the work location form', function (): void {
    $page = visit('/avana/perusahaan');

    $page->click('Lokasi Kerja')
        ->click('text=Ubah >> nth=0')
        ->assertSee('WiFi Kantor')
        ->assertSee('Jaringan Anda saat ini')
        ->click('Tambahkan sebagai IP kantor')
        ->type('input[placeholder="Contoh: Labedo-Office"]', 'Kantor-Pusat')
        ->click('Simpan WiFi')
        ->assertSee('WiFi kantor ditambahkan')
        ->assertSee('Kantor-Pusat')
        // The modal stays open on the location, and the detected IP is no
        // longer offered once it is registered.
        ->assertDontSee('Tambahkan sebagai IP kantor')
        ->assertNoJavascriptErrors();

    $wifi = WorkLocationWifi::sole();

    expect($wifi->ssid)->toBe('Kantor-Pusat')
        ->and($wifi->public_ip)->toBe('127.0.0.1')
        ->and($wifi->tenant_id)->toBe($this->admin->tenant_id);
});

it('refuses an office WiFi identified by name alone', function (): void {
    $page = visit('/avana/perusahaan');

    $page->click('Lokasi Kerja')
        ->click('text=Ubah >> nth=0')
        ->click('Tambah WiFi manual')
        ->type('input[placeholder="Contoh: Labedo-Office"]', 'Cuma-Nama')
        ->click('Simpan WiFi')
        ->assertSee('Isi BSSID atau IP publik, minimal salah satu.')
        ->assertNoJavascriptErrors();

    expect(WorkLocationWifi::count())->toBe(0);
});

it('warns HR about offices with no WiFi registered, only in the modes that use it', function (): void {
    // Keeps the tracking scripts on every page from reporting a test run.
    config([
        'security.csp.enforce' => true,
        'security.csp.directives' => [
            'script-src' => ["'self'"],
            'style-src' => ["'self'", "'unsafe-inline'"],
            'connect-src' => ["'self'"],
            'img-src' => ["'self'", 'data:'],
            'frame-src' => ["'none'"],
        ],
    ]);

    $page = visit('/avana/absensi/kebijakan');

    $page->assertSee('Verifikasi Lokasi')
        ->assertDontSee('WiFi kantor belum terdaftar')
        ->click('text="WiFi kantor"')
        ->assertSee('WiFi kantor belum terdaftar')
        ->assertSee('Karyawan tidak bisa absen di lokasi ini sampai WiFi-nya didaftarkan.')
        ->screenshot(filename: 'wifi-missing-notice')
        ->click('text="Radius ATAU WiFi kantor"')
        ->assertSee('Di lokasi ini karyawan hanya bisa absen lewat radius GPS.')
        ->click('text="Radius DAN WiFi kantor"')
        ->assertSee('Karyawan tidak bisa absen di lokasi ini sampai WiFi-nya didaftarkan.')
        ->click('text="Radius GPS"')
        ->assertDontSee('WiFi kantor belum terdaftar')
        ->assertNoJavascriptErrors();
});
