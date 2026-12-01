<?php

namespace App\Http\Middleware;

use App\Support\SubscriptionStatus;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Locks a tenant out of the product once its subscription term has run out, or
 * once the platform has switched the client off.
 *
 * Everything is closed — every role, every screen, the mobile API included —
 * except the handful of paths needed to get out of the lock: the renewal page
 * and its payment callback, the lock notice itself, and signing out. Paying
 * moves the end date, and the very next request is unlocked again. A client
 * that was switched off keeps only the notice and signing out.
 *
 * Super admins are never locked: platform staff must be able to work on a
 * lapsed client, including while viewing as that tenant.
 */
class EnsureSubscriptionActive
{
    /**
     * Route names that stay reachable while locked.
     *
     * @var array<int, string>
     */
    private const ALLOWED_ROUTES = [
        'avana.locked',
        'avana.langganan',
        'avana.langganan.purchase',
        'avana.langganan.callback',
        'logout',
        'login',
        'home',
    ];

    /**
     * What is left of them for a client that was switched off: renewing is not
     * the way back in, so the renewal pages close too.
     *
     * @var array<int, string>
     */
    private const ALLOWED_WHEN_DEACTIVATED = [
        'avana.locked',
        'logout',
        'login',
        'home',
    ];

    /**
     * API paths this gate lets through while locked. The sign-in ones are not
     * open for that: AuthController refuses there itself, with the status and
     * wording the mobile app turns into "you cannot sign in, and here is why".
     *
     * @var array<int, string>
     */
    private const ALLOWED_API_PATHS = [
        'api/v1/app-config',
        'api/v1/onboarding-slides',
        'api/v1/pakasir/webhook',
        'api/v1/auth/login',
        'api/v1/auth/two-factor',
        'api/v1/auth/biometric',
        'api/v1/auth/logout',
        'api/v1/auth/refresh',
        'api/v1/auth/me',
        'api/v1/subscription',
    ];

    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        $reason = $user !== null ? SubscriptionStatus::lockReason($user) : null;

        if ($reason === null || $this->isAllowed($request, $reason)) {
            return $next($request);
        }

        $notice = SubscriptionStatus::forTenant($user->tenant);
        $message = $reason === SubscriptionStatus::LOCK_DEACTIVATED
            ? 'Akun AvanaHR perusahaan Anda sedang tidak aktif.'
            : 'Masa langganan AvanaHR berakhir pada '.($notice['end_date_label'] ?? '-')
                .'. Perpanjang langganan untuk membuka kembali semua fitur.';

        if ($request->expectsJson() || $request->is('api/*')) {
            return response()->json([
                'locked' => true,
                'code' => 'subscription_expired',
                'reason' => $reason,
                'message' => $message,
                'end_date' => $notice['end_date'] ?? null,
            ], 402);
        }

        return redirect()->route('avana.locked')->with('error', $message);
    }

    /**
     * Whether this request targets one of the few paths a locked tenant keeps.
     */
    private function isAllowed(Request $request, string $reason): bool
    {
        if ($request->is(...self::ALLOWED_API_PATHS)) {
            return true;
        }

        $name = $request->route()?->getName();

        $allowed = $reason === SubscriptionStatus::LOCK_DEACTIVATED
            ? self::ALLOWED_WHEN_DEACTIVATED
            : self::ALLOWED_ROUTES;

        return $name !== null && in_array($name, $allowed, true);
    }
}
