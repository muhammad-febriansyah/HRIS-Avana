<?php

namespace App\Http\Controllers\Avana;

use App\Http\Controllers\Controller;
use App\Jobs\SendBrandedNotificationJob;
use App\Mail\BrandedNotification;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Support\PayrollPin;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/**
 * The Payroll PIN popup's endpoints: unlock, first-time setup, forgotten-PIN
 * reset by email code, change, and lock.
 *
 * JSON throughout — the popup calls them with `useHttp`, so a wrong PIN is a
 * 422 on the `pin` field and success is `{ok: true}`, without a page visit
 * disturbing whatever screen the popup is sitting on.
 */
class PayrollPinController extends Controller
{
    /** Minutes a forgotten-PIN email code stays valid. */
    private const RESET_CODE_MINUTES = 10;

    /** Wrong codes before a reset code is thrown away. */
    private const RESET_CODE_ATTEMPTS = 5;

    public function unlock(Request $request): JsonResponse
    {
        $user = $this->pinUser($request);

        $data = $request->validate(['pin' => ['required', 'string', 'digits:'.PayrollPin::LENGTH]], [
            'pin.required' => 'Masukkan PIN Payroll.',
            'pin.digits' => 'PIN terdiri dari '.PayrollPin::LENGTH.' angka.',
        ]);

        if (! PayrollPin::hasPin($user)) {
            throw ValidationException::withMessages(['pin' => 'Anda belum membuat PIN Payroll.']);
        }

        $result = PayrollPin::attempt($request, $user, $data['pin']);

        return match ($result['status']) {
            'ok' => response()->json(['ok' => true]),
            'locked' => throw ValidationException::withMessages([
                'pin' => 'PIN dikunci karena terlalu banyak salah. Coba lagi pukul '
                    .$result['locked_until']?->format('H:i').'.',
            ]),
            default => throw ValidationException::withMessages([
                'pin' => 'PIN salah. Sisa '.$result['remaining'].' kali percobaan.',
            ]),
        };
    }

    /** First PIN for this user. Proven with the account password, not a code. */
    public function setup(Request $request): JsonResponse
    {
        $user = $this->pinUser($request);

        abort_if(PayrollPin::hasPin($user), 409, 'PIN Payroll sudah dibuat.');

        $data = $request->validate([
            'pin' => PayrollPin::rules(),
            'password' => ['required', 'string'],
        ], $this->pinMessages());

        $this->ensurePassword($user, $data['password']);

        PayrollPin::set($request, $user, $data['pin'], 'payroll_pin_created', 'Membuat PIN Payroll');

        return response()->json(['ok' => true]);
    }

    /** Change a known PIN — the old one proves it is the owner. */
    public function update(Request $request): JsonResponse
    {
        $user = $this->pinUser($request);

        $data = $request->validate([
            'current_pin' => ['required', 'string', 'digits:'.PayrollPin::LENGTH],
            'pin' => PayrollPin::rules(),
        ], $this->pinMessages() + ['current_pin.required' => 'Masukkan PIN lama.']);

        $result = PayrollPin::attempt($request, $user, $data['current_pin']);

        if ($result['status'] !== 'ok') {
            throw ValidationException::withMessages([
                'current_pin' => $result['status'] === 'locked'
                    ? 'PIN dikunci sementara. Coba lagi pukul '.$result['locked_until']?->format('H:i').'.'
                    : 'PIN lama salah. Sisa '.$result['remaining'].' kali percobaan.',
            ]);
        }

        PayrollPin::set($request, $user, $data['pin'], 'payroll_pin_changed', 'Mengganti PIN Payroll');

        return response()->json(['ok' => true]);
    }

    /**
     * Forgotten PIN, step one: the account password, then a code to the
     * account's email. Both, so neither a stolen session nor a shoulder-surfed
     * password alone is enough to take over the PIN.
     */
    public function forgot(Request $request): JsonResponse
    {
        $user = $this->pinUser($request);

        $data = $request->validate(['password' => ['required', 'string']], [
            'password.required' => 'Masukkan kata sandi akun.',
        ]);

        $this->ensurePassword($user, $data['password']);

        abort_if(blank($user->email), 422, 'Akun ini tidak punya email untuk menerima kode.');

        $code = str_pad((string) random_int(0, 999_999), 6, '0', STR_PAD_LEFT);

        Cache::put($this->resetKey($user), ['hash' => Hash::make($code), 'attempts' => 0], now()->addMinutes(self::RESET_CODE_MINUTES));

        $tenantId = $user->tenant_id === null ? null : (int) $user->tenant_id;

        SendBrandedNotificationJob::dispatch(
            $tenantId,
            $user->email,
            $user->name,
            BrandedNotification::make(
                tenantId: $tenantId,
                subjectLine: 'Kode reset PIN Payroll',
                heading: 'Kode reset PIN Payroll',
                paragraphs: [
                    'Gunakan kode di bawah untuk membuat PIN Payroll baru. Kode berlaku '.self::RESET_CODE_MINUTES.' menit.',
                    'Jika Anda tidak meminta reset PIN, abaikan email ini dan segera ganti kata sandi akun Anda.',
                ],
                details: ['Kode' => $code],
                greetingName: $user->name,
            ),
        );

        ActivityLogger::log('payroll_pin_reset_requested', 'Meminta kode reset PIN Payroll', user: $user, request: $request);

        return response()->json(['ok' => true, 'email' => $this->maskEmail((string) $user->email)]);
    }

    /** Forgotten PIN, step two: the emailed code and the new PIN. */
    public function reset(Request $request): JsonResponse
    {
        $user = $this->pinUser($request);

        $data = $request->validate([
            'code' => ['required', 'string', 'digits:6'],
            'pin' => PayrollPin::rules(),
        ], $this->pinMessages() + [
            'code.required' => 'Masukkan kode dari email.',
            'code.digits' => 'Kode terdiri dari 6 angka.',
        ]);

        $key = $this->resetKey($user);
        $pending = Cache::get($key);

        if (! is_array($pending)) {
            throw ValidationException::withMessages(['code' => 'Kode sudah kedaluwarsa. Minta kode baru.']);
        }

        if (! Hash::check($data['code'], (string) $pending['hash'])) {
            $attempts = (int) $pending['attempts'] + 1;

            if ($attempts >= self::RESET_CODE_ATTEMPTS) {
                Cache::forget($key);

                throw ValidationException::withMessages(['code' => 'Terlalu banyak kode salah. Minta kode baru.']);
            }

            Cache::put($key, ['hash' => $pending['hash'], 'attempts' => $attempts], now()->addMinutes(self::RESET_CODE_MINUTES));

            throw ValidationException::withMessages(['code' => 'Kode salah.']);
        }

        Cache::forget($key);

        PayrollPin::set($request, $user, $data['pin'], 'payroll_pin_reset', 'Mereset PIN Payroll lewat kode email');

        return response()->json(['ok' => true]);
    }

    public function lock(Request $request): JsonResponse
    {
        PayrollPin::lock($request);

        return response()->json(['ok' => true]);
    }

    /** The signed-in user, provided their tenant actually uses the PIN. */
    private function pinUser(Request $request): User
    {
        $user = $request->user();

        abort_unless($user !== null && PayrollPin::enabledFor($user), 404);

        return $user;
    }

    private function ensurePassword(User $user, string $password): void
    {
        if (! Hash::check($password, (string) $user->password)) {
            throw ValidationException::withMessages(['password' => 'Kata sandi salah.']);
        }
    }

    private function resetKey(User $user): string
    {
        return 'payroll-pin:reset:'.$user->id;
    }

    private function maskEmail(string $email): string
    {
        [$name, $domain] = array_pad(explode('@', $email, 2), 2, '');

        return mb_substr($name, 0, 2).str_repeat('•', max(1, mb_strlen($name) - 2)).'@'.$domain;
    }

    /**
     * @return array<string, string>
     */
    private function pinMessages(): array
    {
        return [
            'pin.required' => 'Masukkan PIN baru.',
            'pin.digits' => 'PIN terdiri dari '.PayrollPin::LENGTH.' angka.',
            'pin.confirmed' => 'Konfirmasi PIN tidak sama.',
            'password.required' => 'Masukkan kata sandi akun.',
        ];
    }
}
