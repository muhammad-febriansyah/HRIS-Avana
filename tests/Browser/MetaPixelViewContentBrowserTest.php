<?php

use Pest\Browser\Api\PendingAwaitablePage;
use Pest\Browser\Api\Webpage;

/**
 * Keep Meta and Google out: the policy blocks their scripts, so nothing is
 * reported for real and every pixel call stays readable in `fbq.queue`.
 */
beforeEach(function (): void {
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
});

function pixelEventCount(PendingAwaitablePage|Webpage $page, string $event): int
{
    $page->wait(1);

    return (int) $page->script(
        "[...window.fbq.queue].filter((call) => call[0] === 'track' && call[1] === '{$event}').length",
    );
}

it('reports one ViewContent when a public page loads', function (string $path): void {
    $page = visit($path);

    expect(pixelEventCount($page, 'ViewContent'))->toBe(1)
        ->and(pixelEventCount($page, 'PageView'))->toBe(1);
})->with(['/', '/#fitur', '/fitur/payroll', '/daftar-perusahaan']);

it('reports one more ViewContent per public page visited', function (): void {
    $page = visit('/');

    expect(pixelEventCount($page, 'ViewContent'))->toBe(1);

    $page->script("[...document.querySelectorAll('a')].find((link) => link.textContent.trim() === 'Live Tracking').click()");
    $page->wait(1)->assertPathIs('/live-tracking');

    expect(pixelEventCount($page, 'ViewContent'))->toBe(2);

    $page->script('window.history.back()');
    $page->wait(1)->assertPathIs('/');

    expect(pixelEventCount($page, 'ViewContent'))->toBe(3);
});

it('reports no ViewContent outside the public pages', function (): void {
    expect(pixelEventCount(visit('/login'), 'ViewContent'))->toBe(0);
});
