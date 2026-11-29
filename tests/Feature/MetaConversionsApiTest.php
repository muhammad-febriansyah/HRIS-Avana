<?php

use App\Services\MetaConversionsApi;
use App\Support\MetaAdvancedMatching;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;

beforeEach(function (): void {
    $this->withoutVite();
    $this->withoutDefer();

    Http::preventStrayRequests();

    config([
        'services.meta_pixel.capi_access_token' => 'token-uji',
        'services.meta_pixel.capi_test_event_code' => null,
        'services.meta_pixel.advanced_matching' => false,
        'inertia.ssr.enabled' => false,
    ]);
});

/**
 * @param  array<string, string>  $overrides
 * @param  array<string, string>  $cookies
 */
function submitInquiry(array $overrides = [], array $cookies = []): TestResponse
{
    return test()
        ->withUnencryptedCookies($cookies)
        ->from('/daftar-perusahaan')
        ->post('/daftar-perusahaan', array_merge([
            'company_name' => 'PT Uji Mandiri',
            'contact_name' => 'Sari Admin',
            'email' => 'Sari.Admin@Example.com',
            'phone' => '081234567890',
        ], $overrides), ['User-Agent' => 'Peramban Uji']);
}

it('sends nothing while no access token is set', function (): void {
    Http::fake();
    config(['services.meta_pixel.capi_access_token' => null]);

    submitInquiry()
        ->assertRedirect('/daftar-perusahaan')
        ->assertSessionMissing(MetaConversionsApi::EVENT_ID_SESSION_KEY);

    Http::assertNothingSent();
});

it('reports an inquiry with the event ID the browser pixel receives', function (): void {
    Http::fake(['graph.facebook.com/*' => Http::response(['events_received' => 1])]);

    $response = submitInquiry();
    $eventId = session(MetaConversionsApi::EVENT_ID_SESSION_KEY);

    $response->assertRedirect('/daftar-perusahaan');
    expect($eventId)->toBeString()->not->toBeEmpty();

    Http::assertSentCount(1);
    Http::assertSent(function (ClientRequest $request) use ($eventId): bool {
        $event = $request['data'][0];

        expect($request->url())->toBe('https://graph.facebook.com/v24.0/1141111195442941/events')
            ->and($request['access_token'])->toBe('token-uji')
            ->and($request->data())->not->toHaveKey('test_event_code')
            ->and($event['event_name'])->toBe('CompleteRegistration')
            ->and($event['event_id'])->toBe($eventId)
            ->and($event['action_source'])->toBe('website')
            ->and($event['event_source_url'])->toBe(route('referral.lead.create'))
            ->and($event['user_data']['client_user_agent'])->toBe('Peramban Uji')
            ->and($event['user_data']['client_ip_address'])->toBe('127.0.0.1');

        return true;
    });
});

it('reports a company signup', function (): void {
    Http::fake(['graph.facebook.com/*' => Http::response(['events_received' => 1])]);

    $this->from('/daftar-perusahaan')
        ->post('/daftar-perusahaan/daftar', [
            'company_name' => 'PT Uji Mandiri',
            'phone' => '081234567890',
            'industry' => 'Teknologi',
            'employee_count_range' => '1-50',
            'admin_name' => 'Sari Admin',
            'admin_email' => 'sari.admin@example.com',
            'admin_password' => 'Rahasia#Uji2026',
            'admin_password_confirmation' => 'Rahasia#Uji2026',
            'terms_accepted' => true,
        ])
        ->assertSessionHasNoErrors()
        ->assertSessionHas(MetaConversionsApi::EVENT_ID_SESSION_KEY);

    Http::assertSentCount(1);
    Http::assertSent(fn (ClientRequest $request): bool => ! str_contains($request->body(), 'Rahasia#Uji2026'));
});

it('never sends plain contact details, and hashes only when advanced matching is on', function (bool $advancedMatching): void {
    Http::fake(['graph.facebook.com/*' => Http::response(['events_received' => 1])]);
    config(['services.meta_pixel.advanced_matching' => $advancedMatching]);

    submitInquiry();

    Http::assertSent(function (ClientRequest $request) use ($advancedMatching): bool {
        $userData = $request['data'][0]['user_data'];

        expect($request->body())
            ->not->toContain('example.com"')
            ->not->toContain('Sari')
            ->not->toContain('81234567890')
            ->and($userData['em'] ?? null)->toBe($advancedMatching ? [hash('sha256', 'sari.admin@example.com')] : null)
            ->and($userData['ph'] ?? null)->toBe($advancedMatching ? [hash('sha256', '6281234567890')] : null);

        return true;
    });
})->with(['off' => false, 'on' => true]);

it('passes on the Meta cookies and drops malformed ones', function (): void {
    Http::fake(['graph.facebook.com/*' => Http::response(['events_received' => 1])]);

    submitInquiry(cookies: [
        '_fbp' => 'fb.1.1596403881668.1116446470',
        '_fbc' => '<script>bukan-cookie-meta</script>',
    ]);

    Http::assertSent(function (ClientRequest $request): bool {
        expect($request['data'][0]['user_data'])
            ->toHaveKey('fbp', 'fb.1.1596403881668.1116446470')
            ->not->toHaveKey('fbc');

        return true;
    });
});

it('adds the test event code when one is set', function (): void {
    Http::fake(['graph.facebook.com/*' => Http::response(['events_received' => 1])]);
    config(['services.meta_pixel.capi_test_event_code' => 'TEST123']);

    submitInquiry();

    Http::assertSent(fn (ClientRequest $request): bool => $request['test_event_code'] === 'TEST123');
});

it('does not report a submission that fails validation', function (): void {
    Http::fake();

    submitInquiry(['phone' => 'bukan nomor'])->assertSessionHasErrors('phone');

    Http::assertNothingSent();
});

it('keeps the registration and logs no secrets when Meta fails', function (Closure $fake): void {
    Log::spy();
    Http::fake(['graph.facebook.com/*' => $fake]);

    submitInquiry()->assertRedirect('/daftar-perusahaan')->assertSessionHas('success');

    $this->assertDatabaseHas('referral_leads', ['company_name' => 'PT Uji Mandiri']);

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context): bool => str_starts_with($message, 'Meta CAPI')
            && ! str_contains(json_encode($context), 'token-uji')
            && ! str_contains(strtolower(json_encode($context)), 'sari'))
        ->once();
})->with([
    'rejected' => [fn () => fn () => Http::response(['error' => ['code' => 190, 'message' => 'token-uji']], 400)],
    'unreachable' => [fn () => fn () => throw new ConnectionException('token-uji')],
]);

it('exposes the event ID to the page after a registration', function (): void {
    Http::fake(['graph.facebook.com/*' => Http::response(['events_received' => 1])]);

    $this->from('/daftar-perusahaan')
        ->followingRedirects()
        ->post('/daftar-perusahaan', [
            'company_name' => 'PT Uji Mandiri',
            'contact_name' => 'Sari Admin',
            'email' => 'sari.admin@example.com',
            'phone' => '081234567890',
        ])
        ->assertOk()
        ->assertDontSee('token-uji')
        ->assertInertia(fn ($page) => $page
            ->whereType('flash.metaPixelEventId', 'string')
            ->where('flash.'.MetaAdvancedMatching::SESSION_KEY, null));
});
