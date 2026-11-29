<?php

use App\Models\User;
use Database\Seeders\AvanaDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Pest\Browser\Api\AwaitableWebpage;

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

    actingAs(User::where('email', 'rina.a@nusantara.co.id')->firstOrFail());
});

function openRosterImport(): AwaitableWebpage
{
    return visit('/avana/roster?week_start=2026-11-23')
        ->click('Upload jadwal')
        ->assertSee('Upload Jadwal Absensi');
}

/**
 * Pick a file the way the browser hands one to the page. The plugin's attach()
 * sends a local path, which its Playwright server refuses.
 */
function pickRosterFile(AwaitableWebpage $page): void
{
    $page->script(<<<'JS'
        (() => {
            const transfer = new DataTransfer();
            transfer.items.add(new File(['nomor_karyawan,nama'], 'jadwal-uji.csv', { type: 'text/csv' }));
            const input = document.querySelector('input[name="file"]');
            input.files = transfer.files;
            input.dispatchEvent(new Event('change', { bubbles: true }));
        })()
    JS);
}

it('offers a template for the four weeks from the visible one', function (): void {
    $page = openRosterImport();

    expect($page->script("document.querySelector('a[href*=\"/avana/roster/template\"]').getAttribute('href')"))
        ->toEndWith('/avana/roster/template?start_date=2026-11-23&end_date=2026-12-20');

    $page->assertNoJavascriptErrors();
});

it('asks for a file before sending anything', function (): void {
    openRosterImport()
        ->click('button[type="submit"]:has-text("Upload")')
        ->assertSee('Pilih berkas jadwal dulu.')
        ->assertNoJavascriptErrors();
});

/**
 * Pest's browser server drops uploaded files, so it answers as if none came.
 * That is enough to see the page send one and show the refusal; what the
 * server does with a real file is RosterImportTest's job.
 */
it('sends the picked file and shows why it was refused', function (): void {
    $page = openRosterImport();

    pickRosterFile($page);

    $page->assertSee('jadwal-uji.csv');
    $page->script(<<<'JS'
        (() => {
            const send = XMLHttpRequest.prototype.send;
            XMLHttpRequest.prototype.send = function (body) {
                if (body instanceof FormData && body.get('file') instanceof File) {
                    window.sentRosterFile = body.get('file').name;
                }
                return send.call(this, body);
            };
        })()
    JS);

    $page->click('button[type="submit"]:has-text("Upload")')
        ->assertSee('Belum ada jadwal yang disimpan.')
        ->assertSee('Upload Jadwal Absensi')
        ->screenshot(filename: 'roster-import-error')
        ->assertNoJavascriptErrors();

    expect($page->script('window.sentRosterFile'))->toBe('jadwal-uji.csv');
});

it('keeps the date picker usable inside the window', function (): void {
    $page = openRosterImport();

    $page->click('form button:has-text("23 November 2026")')
        ->wait(0.5)
        ->screenshot(filename: 'roster-import-picker')
        ->assertNoJavascriptErrors();
});
