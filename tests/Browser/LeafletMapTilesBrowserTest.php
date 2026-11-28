<?php

use App\Models\User;
use Database\Seeders\AvanaDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

use function Pest\Laravel\actingAs;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(AvanaDemoSeeder::class);
    actingAs(User::where('email', 'rina.a@nusantara.co.id')->firstOrFail());
});

it('draws the work location picker with Leaflet on Google tiles', function (): void {
    $page = visit('/avana/perusahaan');

    $page->click('Lokasi Kerja')
        ->click('text=Tambah >> nth=0')
        ->assertSee('Titik Lokasi')
        ->assertVisible('.leaflet-container')
        ->assertVisible('img.leaflet-tile >> nth=0')
        // The tile URL decides the look; the image itself may not load in CI.
        ->assertScript(
            "[...document.querySelectorAll('img.leaflet-tile')].every((tile) => /^https:\\/\\/mt[0-3]\\.google\\.com\\/vt\\?lyrs=m/.test(tile.src))",
            true,
        )
        ->assertSee('© Google')
        ->assertNoJavascriptErrors();
});

it('drops a pin and fills the coordinates when the map is clicked', function (): void {
    $page = visit('/avana/perusahaan');

    $page->click('Lokasi Kerja')
        ->click('text=Tambah >> nth=0')
        ->assertVisible('.leaflet-container')
        ->click('.leaflet-container')
        ->assertVisible('.leaflet-marker-icon')
        ->assertSee('Titik:')
        ->assertNoJavascriptErrors();
});
