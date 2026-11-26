<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Concerns\Auditable;
use App\Support\Access;
use App\Support\TenantContext;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Laravel\Fortify\Contracts\PasskeyUser;
use Laravel\Fortify\PasskeyAuthenticatable;
use Laravel\Fortify\TwoFactorAuthenticatable;
use PHPOpenSourceSaver\JWTAuth\Contracts\JWTSubject;

/**
 * @property int $id
 * @property string $name
 * @property string $email
 * @property Carbon|null $email_verified_at
 * @property string $password
 * @property string|null $two_factor_secret
 * @property string|null $two_factor_recovery_codes
 * @property Carbon|null $two_factor_confirmed_at
 * @property string|null $remember_token
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['name', 'email', 'password', 'tenant_id', 'phone', 'status'])]
#[Hidden(['password', 'two_factor_secret', 'two_factor_recovery_codes', 'remember_token', 'payroll_pin'])]
class User extends Authenticatable implements JWTSubject, PasskeyUser
{
    /** @use HasFactory<UserFactory> */
    use Auditable, HasFactory, Notifiable, PasskeyAuthenticatable, TwoFactorAuthenticatable;

    protected static function booted(): void
    {
        static::created(function (User $user): void {
            if ($user->tenant_id === null) {
                return;
            }

            TenantMembership::firstOrCreate(
                ['user_id' => $user->id, 'tenant_id' => $user->tenant_id],
                ['status' => 'active', 'is_default' => true],
            );
        });
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'two_factor_confirmed_at' => 'datetime',
            'token_version' => 'integer',
            // Deliberately absent from #[Fillable]: the personal AI token
            // wallet only ever moves through AiTokenService, so no request can
            // set it by naming the field.
            'ai_token_balance' => 'integer',
            // Like the password: hashed on write, never readable back. Set
            // only through PayrollPin, never by naming it in a request.
            'payroll_pin' => 'hashed',
            'payroll_pin_set_at' => 'datetime',
            'payroll_pin_failed_attempts' => 'integer',
            'payroll_pin_locked_until' => 'datetime',
        ];
    }

    /**
     * The identifier stored in the JWT `sub` claim.
     */
    public function getJWTIdentifier(): mixed
    {
        return $this->getKey();
    }

    /**
     * Extra claims embedded in the JWT payload.
     *
     * @return array<string, mixed>
     */
    public function getJWTCustomClaims(): array
    {
        return [
            'tenant_id' => $this->tenant_id,
            'tv' => (int) ($this->token_version ?? 0),
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function tenantMemberships(): HasMany
    {
        return $this->hasMany(TenantMembership::class);
    }

    public function roles(): BelongsToMany
    {
        $relation = $this->belongsToMany(Role::class, 'user_roles');
        $tenantId = app(TenantContext::class)->id();

        if ($tenantId !== null) {
            $relation->where(function (Builder $query) use ($tenantId): void {
                $query
                    ->whereNull('roles.tenant_id')
                    ->orWhere('roles.tenant_id', $tenantId);
            });
        }

        return $relation;
    }

    public function permissionOverrides(): HasMany
    {
        return $this->hasMany(UserPermissionOverride::class);
    }

    /**
     * Whether the user holds the platform super-admin role. Uses the loaded
     * relation when present so shared-prop resolution stays query-light.
     */
    public function isSuperAdmin(): bool
    {
        $roles = $this->relationLoaded('roles') ? $this->roles : $this->roles()->get();

        return $roles->contains(fn (Role $role): bool => $role->code === 'super_admin');
    }

    /**
     * Whether the user may sign in to the mobile (Flutter) app. Decided by the
     * roles they hold: one role that allows the app is enough, since a user with
     * several roles should keep the widest access.
     *
     * A user with no role at all keeps the app — the flag is an opt-out an admin
     * sets on a role, not a licence every account must first be granted.
     */
    public function canAccessMobile(): bool
    {
        $roles = $this->relationLoaded('roles') ? $this->roles : $this->roles()->get();

        if ($roles->isEmpty()) {
            return true;
        }

        return $roles->contains(fn (Role $role): bool => (bool) $role->can_access_mobile);
    }

    /**
     * The permission codes effective for this user: every code granted by their
     * roles, plus per-user grants, minus per-user revokes. A super admin holds
     * every permission. Overrides win over role permissions.
     *
     * @return Collection<int, string>
     */
    public function permissionCodes(): Collection
    {
        if ($this->isSuperAdmin()) {
            return Permission::query()->pluck('code');
        }

        $this->loadMissing('roles.permissions', 'permissionOverrides');

        $codes = $this->roles
            ->pluck('permissions')
            ->flatten()
            ->pluck('code');

        $grants = $this->permissionOverrides
            ->where('type', UserPermissionOverride::TYPE_GRANT)
            ->pluck('permission_code');

        $revokes = $this->permissionOverrides
            ->where('type', UserPermissionOverride::TYPE_REVOKE)
            ->pluck('permission_code');

        return $codes
            ->merge($grants)
            ->reject(fn (string $code): bool => $revokes->contains($code))
            ->unique()
            ->values();
    }

    /**
     * Whether the user may perform the given `{module}.{action}` permission.
     */
    public function hasPermissionTo(string $code): bool
    {
        if ($this->isSuperAdmin()) {
            return true;
        }

        // Kill-switch: when enforcement is disabled, every check passes.
        if (! Access::enforced()) {
            return true;
        }

        return $this->permissionCodes()->contains($code);
    }

    /**
     * Narrow the query to accounts that hold the given `{module}.{action}`
     * permission — the query-side mirror of {@see hasPermissionTo()}: granted
     * by a role or a per-user grant, minus a per-user revoke, with the
     * super-admin role short-circuiting both.
     *
     * Used to answer "is there anyone *else* who could sign this off" before a
     * workflow strands a record in a stage only a second person can clear.
     */
    public function scopeHoldingPermission(Builder $query, string $code): Builder
    {
        // The kill-switch makes every check pass, so every account qualifies.
        if (! Access::enforced()) {
            return $query;
        }

        return $query
            ->where(fn (Builder $granted): Builder => $granted
                ->whereHas('roles', fn (Builder $roles) => $roles->where('code', 'super_admin'))
                ->orWhereHas('roles.permissions', fn (Builder $permissions) => $permissions->where('code', $code))
                ->orWhereHas('permissionOverrides', fn (Builder $overrides) => $overrides
                    ->where('type', UserPermissionOverride::TYPE_GRANT)
                    ->where('permission_code', $code))
            )
            ->where(fn (Builder $notRevoked): Builder => $notRevoked
                ->whereDoesntHave('permissionOverrides', fn (Builder $overrides) => $overrides
                    ->where('type', UserPermissionOverride::TYPE_REVOKE)
                    ->where('permission_code', $code))
                ->orWhereHas('roles', fn (Builder $roles) => $roles->where('code', 'super_admin'))
            );
    }

    public function employee(): HasOne
    {
        return $this->hasOne(Employee::class);
    }

    /**
     * This account's referral partner profile — present only for a login
     * holding the `partner` role.
     */
    public function partner(): HasOne
    {
        return $this->hasOne(Partner::class);
    }

    public function branchAccesses(): HasMany
    {
        return $this->hasMany(UserBranchAccess::class);
    }

    public function devices(): HasMany
    {
        return $this->hasMany(UserDevice::class);
    }

    public function activeDevice(): HasOne
    {
        return $this->hasOne(UserDevice::class)->where('status', 'active');
    }

    public function dataScopes(): HasMany
    {
        return $this->hasMany(UserDataScope::class);
    }
}
