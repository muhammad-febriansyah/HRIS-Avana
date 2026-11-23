<?php

use App\Support\MetaAdvancedMatching;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function (): void {
    $this->withoutVite();
});

/**
 * @return array<string, string>
 */
function companyInquiry(array $overrides = []): array
{
    return array_merge([
        'company_name' => 'PT Uji Mandiri',
        'contact_name' => 'Sari Admin',
        'email' => 'Sari.Admin@Example.com',
        'phone' => '081234567890',
    ], $overrides);
}

it('sends nothing to the pixel while advanced matching is off', function (): void {
    config(['services.meta_pixel.advanced_matching' => false]);

    $this->from('/daftar-perusahaan')
        ->post('/daftar-perusahaan', companyInquiry())
        ->assertRedirect('/daftar-perusahaan')
        ->assertSessionMissing(MetaAdvancedMatching::SESSION_KEY);
});

it('flashes normalised SHA-256 hashes when advanced matching is on', function (string $phone): void {
    config(['services.meta_pixel.advanced_matching' => true]);

    $this->from('/daftar-perusahaan')
        ->post('/daftar-perusahaan', companyInquiry(['phone' => $phone]))
        ->assertSessionHas(MetaAdvancedMatching::SESSION_KEY, [
            'em' => hash('sha256', 'sari.admin@example.com'),
            'ph' => hash('sha256', '6281234567890'),
        ]);
})->with(['local format' => '081234567890', 'international format' => '+6281234567890']);

it('exposes only hashes to the page after a registration', function (): void {
    config(['services.meta_pixel.advanced_matching' => true]);

    $this->from('/daftar-perusahaan')
        ->followingRedirects()
        ->post('/daftar-perusahaan', companyInquiry())
        ->assertOk()
        ->assertDontSee('Sari.Admin@Example.com')
        ->assertInertia(fn (Assert $page) => $page
            ->where('flash.metaPixelMatch.em', hash('sha256', 'sari.admin@example.com'))
            ->where('flash.metaPixelMatch.ph', hash('sha256', '6281234567890')));
});

it('does not flash contact details when validation fails', function (): void {
    config(['services.meta_pixel.advanced_matching' => true]);

    $this->from('/daftar-perusahaan')
        ->post('/daftar-perusahaan', companyInquiry(['phone' => 'bukan nomor']))
        ->assertSessionHasErrors('phone')
        ->assertSessionMissing(MetaAdvancedMatching::SESSION_KEY);
});
