<?php

namespace App\Concerns;

use App\Models\User;
use Illuminate\Http\Request;

/**
 * Gate for the company setup master data (branches, work locations, their
 * office WiFi, shifts…): tenant HR admins always, anyone else only with the
 * branch.manage permission.
 */
trait AuthorizesCompanySetup
{
    /**
     * Roles that may always manage the company setup master data.
     *
     * @var array<int, string>
     */
    private const MANAGER_ROLES = ['super_admin', 'admin_tenant_hr'];

    /**
     * Abort with 403 unless the user is privileged or holds branch.manage.
     */
    private function ensureCanManageCompany(Request $request): void
    {
        /** @var User $user */
        $user = $request->user();
        $user->loadMissing('roles.permissions');

        $isPrivileged = $user->roles->whereIn('code', self::MANAGER_ROLES)->isNotEmpty();

        $hasManagePermission = $user->roles
            ->pluck('permissions')
            ->flatten()
            ->pluck('code')
            ->contains('branch.manage');

        abort_unless($isPrivileged || $hasManagePermission, 403);
    }
}
