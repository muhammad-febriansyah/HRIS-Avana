<?php

use App\Models\User;
use Database\Seeders\AvanaDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

use function Pest\Laravel\actingAs;

uses(RefreshDatabase::class);

/** Every feature label listed in the open palette, joined for matching. */
const PALETTE_OPTIONS = "[...document.querySelectorAll('[role=option]')].map((option) => option.textContent).join('|')";

beforeEach(function (): void {
    $this->seed(AvanaDemoSeeder::class);
});

it('opens the feature palette from the topbar and goes to the picked feature', function (): void {
    actingAs(User::where('email', 'rina.a@nusantara.co.id')->firstOrFail());

    $page = visit('/avana/perusahaan');

    $page->assertSee('Cari fitur')
        ->click('button[aria-label="Cari fitur"]')
        ->assertVisible('[data-feature-search-input]')
        ->assertSee('Buka fitur')
        ->type('[data-feature-search-input]', 'cuti')
        ->assertSee('Hasil')
        ->assertSee('Cuti & Lembur')
        ->keys('[data-feature-search-input]', ['Enter'])
        ->assertPathIs('/avana/cuti')
        ->assertNoJavascriptErrors();
});

it('opens the palette with the keyboard shortcut and closes it with Escape', function (): void {
    actingAs(User::where('email', 'rina.a@nusantara.co.id')->firstOrFail());

    $page = visit('/avana/perusahaan');

    // Sent through the topbar trigger; the shortcut is listened for on the
    // window, so any focused element will do.
    $page->keys('button[aria-label="Cari fitur"]', ['Control+k'])
        ->assertVisible('[data-feature-search-input]')
        ->keys('[data-feature-search-input]', ['Escape'])
        ->assertMissing('[data-feature-search-input]')
        ->assertNoJavascriptErrors();
});

it('says so when no feature matches', function (): void {
    actingAs(User::where('email', 'rina.a@nusantara.co.id')->firstOrFail());

    visit('/avana/perusahaan')
        ->click('button[aria-label="Cari fitur"]')
        ->type('[data-feature-search-input]', 'zzz-tidak-ada')
        ->assertSee('Tidak ada fitur untuk')
        ->assertNoJavascriptErrors();
});

it('offers an employee only their own self-service features', function (): void {
    actingAs(User::where('email', 'bagus.p@nusantara.co.id')->firstOrFail());

    $page = visit('/dashboard')->click('button[aria-label="Cari fitur"]');

    $page->assertSee('Layanan Saya')
        ->assertScript(PALETTE_OPTIONS.".includes('Cuti')", true)
        ->assertScript(PALETTE_OPTIONS.".includes('Data Karyawan')", false)
        ->assertScript(PALETTE_OPTIONS.".includes('Paket Langganan')", false)
        ->assertNoJavascriptErrors();
});

it('offers a super admin the platform features', function (): void {
    actingAs(User::where('email', 'superadmin@avanahr.id')->firstOrFail());

    $page = visit('/dashboard')->click('button[aria-label="Cari fitur"]');

    $page->assertScript(PALETTE_OPTIONS.".includes('Klien / Tenant')", true)
        ->assertScript(PALETTE_OPTIONS.".includes('Paket Langganan')", true)
        ->assertNoJavascriptErrors();
});
