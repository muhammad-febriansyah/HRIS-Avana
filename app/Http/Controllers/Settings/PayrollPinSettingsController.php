<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\Tenant;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Support\PayrollPin;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Inertia\Inertia;

/**
 * The company side of the Payroll PIN, on the Keamanan Akun screen: the
 * tenant switch and resetting a colleague's forgotten PIN.
 *
 * Every route here sits behind RequirePassword, like the rest of that screen,
 * so turning the PIN off needs the admin's password confirmed — a session
 * left open is not enough to drop the lock.
 */
class PayrollPinSettingsController extends Controller
{
    /**
     * The two panels' props: the user's own PIN, and — for a tenant admin —
     * the switch and who holds a PIN.
     *
     * @return array<string, mixed>
     */
    public static function panelProps(User $user, Request $request): array
    {
        $tenant = $user->tenant;
        $canManage = self::canManage($user);

        return [
            'own' => PayrollPin::enabledFor($user) ? [
                'hasPin' => PayrollPin::hasPin($user),
                'setAt' => $user->payroll_pin_set_at?->translatedFormat('d F Y, H:i'),
                'lockedUntil' => PayrollPin::lockedUntil($user)?->format('H:i'),
                'locked' => PayrollPin::isLocked($request, $user),
            ] : null,
            'company' => $canManage && $tenant !== null ? [
                'enabled' => (bool) $tenant->payroll_pin_enabled,
                'idleMinutes' => PayrollPin::idleMinutes(),
                'maxAttempts' => PayrollPin::maxAttempts(),
                'lockoutMinutes' => PayrollPin::lockoutMinutes(),
                'users' => self::payrollUsers($tenant)
                    ->map(fn (User $member): array => [
                        'id' => $member->id,
                        'name' => $member->name,
                        'email' => $member->email,
                        'hasPin' => PayrollPin::hasPin($member),
                        'setAt' => $member->payroll_pin_set_at?->translatedFormat('d M Y'),
                        'locked' => PayrollPin::lockedUntil($member) !== null,
                        'isSelf' => $member->is($user),
                    ])
                    ->values()
                    ->all(),
            ] : null,
        ];
    }

    public function update(Request $request): RedirectResponse
    {
        $user = $request->user();
        abort_unless(self::canManage($user), 403);

        $data = $request->validate(['enabled' => ['required', 'boolean']]);
        $tenant = $user->tenant;
        $enabled = (bool) $data['enabled'];

        $tenant->forceFill(['payroll_pin_enabled' => $enabled])->save();

        ActivityLogger::log(
            $enabled ? 'payroll_pin_enabled' : 'payroll_pin_disabled',
            $enabled ? 'Mengaktifkan PIN Payroll untuk perusahaan' : 'Menonaktifkan PIN Payroll untuk perusahaan',
            properties: ['tenant_id' => $tenant->id],
            user: $user,
            request: $request,
        );

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => $enabled
                ? 'PIN Payroll aktif. Setiap pengguna akan diminta membuat PIN saat membuka Payroll.'
                : 'PIN Payroll dinonaktifkan.',
        ]);

        return back();
    }

    /** Clear a colleague's PIN; they set a new one with their own password. */
    public function reset(Request $request, User $member): RedirectResponse
    {
        $user = $request->user();
        abort_unless(self::canManage($user), 403);
        abort_unless((int) $member->tenant_id === (int) $user->tenant_id, 404);

        PayrollPin::clear($member);

        ActivityLogger::log(
            'payroll_pin_reset_by_admin',
            'Mereset PIN Payroll milik '.$member->name,
            properties: ['target_user_id' => $member->id],
            user: $user,
            subject: $member,
            request: $request,
        );

        Inertia::flash('toast', ['type' => 'success', 'message' => 'PIN Payroll '.$member->name.' direset.']);

        return back();
    }

    /**
     * A tenant's HR admin — or a super admin viewing the tenant. The platform
     * scope has no tenant, so nothing to switch.
     */
    private static function canManage(?User $user): bool
    {
        if ($user === null || $user->tenant_id === null) {
            return false;
        }

        return $user->isSuperAdmin()
            || $user->roles()->where('code', 'admin_tenant_hr')->where('tenant_id', $user->tenant_id)->exists();
    }

    /**
     * Who would meet the PIN: the tenant's accounts whose roles reach payroll.
     *
     * @return Collection<int, User>
     */
    private static function payrollUsers(Tenant $tenant): Collection
    {
        return User::query()
            ->where('tenant_id', $tenant->id)
            ->whereHas('roles', fn (Builder $role) => $role
                ->where('code', 'admin_tenant_hr')
                ->orWhereHas('permissions', fn (Builder $permission) => $permission->where('module', 'payroll')))
            ->orderBy('name')
            ->get(['id', 'name', 'email', 'payroll_pin', 'payroll_pin_set_at', 'payroll_pin_locked_until']);
    }
}
