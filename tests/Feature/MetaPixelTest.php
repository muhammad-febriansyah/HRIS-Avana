<?php

test('sends the AddToCart event from the Meta Pixel code in the page head', function (): void {
    $this->withoutVite();

    $this->get('/')
        ->assertOk()
        ->assertSeeInOrder([
            "fbq('track', 'PageView');",
            "fbq('track', 'AddToCart');",
            "fbq('track', 'Lead');",
        ], false);
});

test('loads the second Meta Pixel without double counting the first one', function (): void {
    $this->withoutVite();

    $response = $this->get('/')
        ->assertOk()
        ->assertSeeInOrder([
            "fbq('init', '1423275373087087');",
            "fbq('track', 'PageView');",
            "fbq('init', '1141111195442941');",
            "fbq('trackSingle', '1141111195442941', 'PageView');",
            'https://www.facebook.com/tr?id=1423275373087087&ev=PageView&noscript=1',
            'https://www.facebook.com/tr?id=1141111195442941&ev=PageView&noscript=1',
        ], false);

    expect(substr_count($response->getContent(), "fbq('track', 'PageView');"))->toBe(1);
});
