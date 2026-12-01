<?php

use App\Models\Tenant;
use App\Models\User;
use Database\Seeders\AvanaDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

use function Pest\Laravel\actingAs;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(AvanaDemoSeeder::class);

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

    $this->admin = User::where('email', 'rina.a@nusantara.co.id')->firstOrFail();
    actingAs($this->admin);
});

it('tells the admin of a switched-off client to contact AvanaHR, not to renew', function (): void {
    Tenant::whereKey($this->admin->tenant_id)->update(['status' => 'suspended']);

    visit('/dashboard')
        ->assertPathIs('/avana/terkunci')
        ->assertSee('Akun perusahaan tidak aktif')
        ->assertSee('Hubungi AvanaHR untuk mengaktifkan kembali akun perusahaan Anda.')
        ->assertDontSee('Perpanjang Sekarang')
        ->assertDontSee('karena masa aktif berakhir')
        ->screenshot(filename: 'locked-deactivated')
        ->assertNoJavascriptErrors();
});
