<?php

namespace App\Support;

use App\Models\User;
use App\Services\ActivityLogger;
use Carbon\CarbonInterface;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;

/**
 * The optional Payroll PIN: a second lock in front of the Payroll menu.
 *
 * A tenant admin turns it on per tenant. From then on every Payroll screen —
 * everything under /avana/payroll, plus Struktur & Skala Upah — asks for the
 * user's six-digit PIN once, and stays open for the rest of the sitting. After
 * `idle_minutes` without touching a payroll screen, or on logout, it locks
 * again. The unlock lives in the session and is keyed by tenant, so switching
 * company asks again.
 *
 * What it guards against: a session that was stolen or left open, and a
 * colleague who has a login but not the PIN. The figures themselves are
 * encrypted at rest regardless of whether the PIN is on ({@see PayrollCipher}).
 */
final class PayrollPin
{
    public const LENGTH = 6;

    /** What a salary figure shows as outside the Payroll menu while it is locked. */
    public const MASK = 'Rp ••••';

    private const SESSION_KEY = 'payroll_pin.unlocked';

    /** Paths that count as "the Payroll menu". A new screen under them is covered automatically. */
    private const GUARDED_PATHS = [
        'avana/payroll',
        'avana/payroll/*',
        'avana/struktur-upah',
        'avana/struktur-upah/*',
    ];

    public static function guards(Request $request): bool
    {
        return $request->is(...self::GUARDED_PATHS);
    }

    /** Whether the user's current tenant has the PIN switched on. */
    public static function enabledFor(?User $user): bool
    {
        return (bool) $user?->tenant?->payroll_pin_enabled;
    }

    /** Whether a guarded screen would ask this user for the PIN right now. */
    public static function isLocked(Request $request, ?User $user): bool
    {
        return $user !== null && self::enabledFor($user) && ! self::isUnlocked($request, $user);
    }

    public static function isUnlocked(Request $request, User $user): bool
    {
        if (! $request->hasSession()) {
            return false;
        }

        $lastActivity = $request->session()->get(self::sessionKey($user));

        return is_int($lastActivity)
            && now()->getTimestamp() - $lastActivity <= self::idleMinutes() * 60;
    }

    /** Push the idle deadline out — called on every guarded request that gets through. */
    public static function touch(Request $request, User $user): void
    {
        if ($request->hasSession()) {
            $request->session()->put(self::sessionKey($user), now()->getTimestamp());
        }
    }

    public static function lock(Request $request): void
    {
        if ($request->hasSession()) {
            $request->session()->forget(self::SESSION_KEY);
        }
    }

    public static function hasPin(User $user): bool
    {
        return filled($user->payroll_pin);
    }

    public static function lockedUntil(User $user): ?CarbonInterface
    {
        $until = $user->payroll_pin_locked_until;

        return $until !== null && $until->isFuture() ? $until : null;
    }

    /**
     * Check a PIN, counting failures. A correct PIN unlocks the session and
     * clears the counter; the `max_attempts`-th wrong one freezes the PIN for
     * `lockout_minutes` and tells the owner.
     *
     * @return array{status: 'ok'|'wrong'|'locked', remaining: int, locked_until: CarbonInterface|null}
     */
    public static function attempt(Request $request, User $user, string $pin): array
    {
        if (($until = self::lockedUntil($user)) !== null) {
            return ['status' => 'locked', 'remaining' => 0, 'locked_until' => $until];
        }

        if (self::hasPin($user) && Hash::check($pin, (string) $user->payroll_pin)) {
            $user->forceFill(['payroll_pin_failed_attempts' => 0, 'payroll_pin_locked_until' => null])->save();
            self::touch($request, $user);

            ActivityLogger::log('payroll_pin_unlocked', 'Membuka menu Payroll dengan PIN', user: $user, request: $request);

            return ['status' => 'ok', 'remaining' => self::maxAttempts(), 'locked_until' => null];
        }

        $failures = (int) $user->payroll_pin_failed_attempts + 1;

        ActivityLogger::log(
            'payroll_pin_failed',
            'PIN Payroll salah',
            properties: ['attempt' => $failures],
            user: $user,
            request: $request,
        );

        if ($failures >= self::maxAttempts()) {
            $until = now()->addMinutes(self::lockoutMinutes());

            $user->forceFill(['payroll_pin_failed_attempts' => 0, 'payroll_pin_locked_until' => $until])->save();

            self::alertLockout($user, $request);

            return ['status' => 'locked', 'remaining' => 0, 'locked_until' => $until];
        }

        $user->forceFill(['payroll_pin_failed_attempts' => $failures])->save();

        return ['status' => 'wrong', 'remaining' => self::maxAttempts() - $failures, 'locked_until' => null];
    }

    /**
     * Store a new PIN and open the session with it. Clears any freeze: the
     * caller has already proved who they are another way.
     */
    public static function set(Request $request, User $user, string $pin, string $event, string $description): void
    {
        $user->forceFill([
            'payroll_pin' => $pin,
            'payroll_pin_set_at' => now(),
            'payroll_pin_failed_attempts' => 0,
            'payroll_pin_locked_until' => null,
        ])->save();

        self::touch($request, $user);

        ActivityLogger::log($event, $description, user: $user, request: $request);
    }

    /** Remove a user's PIN; they set a new one, with their password, next time. */
    public static function clear(User $user): void
    {
        $user->forceFill([
            'payroll_pin' => null,
            'payroll_pin_set_at' => null,
            'payroll_pin_failed_attempts' => 0,
            'payroll_pin_locked_until' => null,
        ])->save();
    }

    /**
     * Validation rules for a new PIN: six digits, not a run or a repeat a
     * shoulder-surfer would guess first.
     *
     * @return array<int, mixed>
     */
    public static function rules(): array
    {
        return [
            'required',
            'string',
            'digits:'.self::LENGTH,
            'confirmed',
            function (string $attribute, mixed $value, \Closure $fail): void {
                if (self::isTrivial((string) $value)) {
                    $fail('PIN terlalu mudah ditebak. Hindari angka berurutan atau berulang.');
                }
            },
        ];
    }

    public static function isTrivial(string $pin): bool
    {
        if (count(array_unique(str_split($pin))) === 1) {
            return true;
        }

        return str_contains('0123456789', $pin) || str_contains('9876543210', $pin);
    }

    /**
     * What the frontend needs to decide whether to ask before navigating.
     *
     * @return array{enabled: bool, locked: bool, hasPin: bool, lockedUntil: string|null, idleMinutes: int, length: int}|null
     */
    public static function state(Request $request, ?User $user): ?array
    {
        if ($user === null || ! self::enabledFor($user)) {
            return null;
        }

        return [
            'enabled' => true,
            'locked' => ! self::isUnlocked($request, $user),
            'hasPin' => self::hasPin($user),
            'lockedUntil' => self::lockedUntil($user)?->toIso8601String(),
            'idleMinutes' => self::idleMinutes(),
            'length' => self::LENGTH,
        ];
    }

    public static function idleMinutes(): int
    {
        return max(1, (int) config('security.payroll.pin.idle_minutes', 15));
    }

    public static function maxAttempts(): int
    {
        return max(1, (int) config('security.payroll.pin.max_attempts', 5));
    }

    public static function lockoutMinutes(): int
    {
        return max(1, (int) config('security.payroll.pin.lockout_minutes', 15));
    }

    private static function sessionKey(User $user): string
    {
        return self::SESSION_KEY.'.'.(int) $user->tenant_id;
    }

    /**
     * Tell the owner — and the tenant's HR admins — that someone ran through
     * the PIN. Once per freeze window, so a determined guesser cannot turn the
     * alert into a mail bomb.
     */
    private static function alertLockout(User $user, Request $request): void
    {
        if (! Cache::add('payroll-pin:lockout-alerted:'.$user->id, true, now()->addMinutes(self::lockoutMinutes()))) {
            return;
        }

        $details = array_filter([
            'Waktu' => now()->translatedFormat('d F Y, H:i'),
            'Alamat IP' => $request->ip(),
            'Akun' => $user->email,
        ]);

        Notifier::securityAlert(
            $user,
            event: 'payroll_pin_lockout',
            title: 'PIN Payroll Anda dikunci sementara',
            body: 'PIN Payroll dimasukkan salah '.self::maxAttempts().' kali, jadi dikunci selama '
                .self::lockoutMinutes().' menit.',
            details: $details,
        );

        if ($user->tenant_id === null) {
            return;
        }

        User::query()
            ->where('tenant_id', $user->tenant_id)
            ->whereKeyNot($user->id)
            ->whereHas('roles', fn ($query) => $query->where('code', 'admin_tenant_hr'))
            ->get()
            ->each(fn (User $admin) => Notifier::securityAlert(
                $admin,
                event: 'payroll_pin_lockout',
                title: 'PIN Payroll '.$user->name.' dikunci sementara',
                body: 'PIN Payroll milik '.$user->name.' dimasukkan salah '.self::maxAttempts()
                    .' kali. Jika bukan ulah yang bersangkutan, periksa akun tersebut.',
                details: $details,
            ));
    }
}
