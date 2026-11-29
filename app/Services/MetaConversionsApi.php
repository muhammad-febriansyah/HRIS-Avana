<?php

namespace App\Services;

use App\Support\MetaAdvancedMatching;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

use function Illuminate\Support\defer;

/**
 * Reports public company registrations to Meta from the server, next to the
 * browser pixel. Both carry the same event ID so Meta counts them once.
 *
 * The same boundary as {@see MetaAdvancedMatching} applies: only people who
 * submit a public company registration form pass through here. Employee and
 * tenant user data must never be sent to Meta.
 */
class MetaConversionsApi
{
    public const EVENT_ID_SESSION_KEY = 'metaPixelEventId';

    /**
     * Send the registration once the response is out, so a slow or failing
     * Meta never holds up the form.
     *
     * @return array<string, string> Session flash data for the browser pixel, empty while CAPI is off.
     */
    public function trackRegistration(Request $request, string $email, string $phone): array
    {
        if (! $this->isEnabled()) {
            return [];
        }

        $eventId = (string) Str::uuid();

        $event = [
            'event_name' => 'CompleteRegistration',
            'event_time' => now()->getTimestamp(),
            'event_id' => $eventId,
            'action_source' => 'website',
            'event_source_url' => route('referral.lead.create'),
            'user_data' => $this->userData($request, $email, $phone),
        ];

        defer(fn () => $this->send($event));

        return [self::EVENT_ID_SESSION_KEY => $eventId];
    }

    private function isEnabled(): bool
    {
        return filled(config('services.meta_pixel.id'))
            && filled(config('services.meta_pixel.capi_access_token'));
    }

    /**
     * @return array<string, string|list<string>>
     */
    private function userData(Request $request, string $email, string $phone): array
    {
        return array_filter([
            'client_ip_address' => $request->ip(),
            'client_user_agent' => $request->userAgent(),
            'fbp' => $this->metaCookie($request, '_fbp'),
            'fbc' => $this->metaCookie($request, '_fbc'),
            ...array_map(
                fn (string $hash): array => [$hash],
                MetaAdvancedMatching::hashes($email, $phone),
            ),
        ]);
    }

    /**
     * The visitor controls these cookies, so only Meta's own format goes on.
     */
    private function metaCookie(Request $request, string $name): ?string
    {
        $value = $request->cookie($name);

        return is_string($value) && preg_match('/\Afb\.\d\.\d+\.[\w.-]{1,500}\z/', $value) === 1
            ? $value
            : null;
    }

    /**
     * @param  array<string, mixed>  $event
     */
    private function send(array $event): void
    {
        $url = sprintf(
            'https://graph.facebook.com/%s/%s/events',
            config('services.meta_pixel.graph_version'),
            config('services.meta_pixel.id'),
        );

        try {
            $response = Http::acceptJson()
                ->connectTimeout(3)
                ->timeout(10)
                ->post($url, array_filter([
                    'data' => [$event],
                    'access_token' => config('services.meta_pixel.capi_access_token'),
                    'test_event_code' => config('services.meta_pixel.capi_test_event_code'),
                ]));
        } catch (Throwable $exception) {
            Log::warning('Meta CAPI unreachable', [
                'event_id' => $event['event_id'],
                'exception' => $exception::class,
            ]);

            return;
        }

        if ($response->failed()) {
            Log::warning('Meta CAPI rejected the event', [
                'event_id' => $event['event_id'],
                'status' => $response->status(),
                'code' => $response->json('error.code'),
                'subcode' => $response->json('error.error_subcode'),
                'trace' => $response->json('error.fbtrace_id'),
            ]);
        }
    }
}
