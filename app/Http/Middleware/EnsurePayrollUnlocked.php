<?php

namespace App\Http\Middleware;

use App\Support\PayrollPin;
use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * Hold the Payroll menu behind the PIN when the tenant has switched it on.
 *
 * The popup the sidebar raises is a convenience; this is the lock. A locked
 * request is answered three ways:
 *
 *  - a page visit (typed URL, bookmark, refresh, an export link) renders the
 *    PIN screen in place of the page, at the same URL, so unlocking simply
 *    reloads it;
 *  - an action (save, run, delete) is refused with 423 before it touches
 *    anything — the page catches it, raises the PIN popup, and the person
 *    repeats the action;
 *  - a JSON call gets the same 423 as data.
 */
class EnsurePayrollUnlocked
{
    public const STATUS = 423;

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user === null || ! PayrollPin::guards($request) || ! PayrollPin::enabledFor($user)) {
            return $next($request);
        }

        if (PayrollPin::isUnlocked($request, $user)) {
            PayrollPin::touch($request, $user);

            return $next($request);
        }

        if ($request->isMethod('GET') || $request->isMethod('HEAD')) {
            if ($request->expectsJson() && ! $request->header('X-Inertia')) {
                return $this->refusal();
            }

            return Inertia::render('avana/payroll-pin/locked')->toResponse($request);
        }

        return $this->refusal();
    }

    private function refusal(): Response
    {
        return response()->json([
            'message' => 'Menu Payroll terkunci. Masukkan PIN Payroll untuk melanjutkan.',
            'payroll_pin_required' => true,
        ], self::STATUS);
    }
}
