<?php

test('loads the AvanaHR Meta Pixel in the page head and noscript fallback', function (): void {
    $this->withoutVite();

    $this->get('/')
        ->assertOk()
        ->assertSeeInOrder([
            "fbq('init', '1141111195442941');",
            "fbq('track', 'PageView');",
            'https://www.facebook.com/tr?id=1141111195442941&ev=PageView&noscript=1',
        ], false);
});

test('keeps the previous Meta Pixel and its page load events out of the page', function (): void {
    $this->withoutVite();

    $this->get('/')
        ->assertOk()
        ->assertDontSee('1423275373087087', false)
        ->assertDontSee("fbq('track', 'AddToCart');", false)
        ->assertDontSee("fbq('track', 'Lead');", false);
});

test('tracks registrations with the same Meta Pixel as the page head', function (): void {
    expect(file_get_contents(resource_path('js/app.tsx')))
        ->toContain("const META_PIXEL_ID = '1141111195442941';");
});

test('reports server events to the same Meta Pixel as the page head', function (): void {
    expect(config('services.meta_pixel.id'))->toBe('1141111195442941');
});
