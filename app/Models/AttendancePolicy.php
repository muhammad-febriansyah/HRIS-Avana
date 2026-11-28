<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Per-tenant attendance verification policy. When a tenant has no row yet, the
 * model defaults (see {@see AttendancePolicy::resolve()}) apply so behaviour is
 * safe and backward-compatible out of the box.
 */
final class AttendancePolicy extends Model
{
    /** Clock in only at the employee's own work location / branch. */
    public const SCOPE_ASSIGNED = 'assigned';

    /** Clock in at any active work location in the tenant; radius still applies. */
    public const SCOPE_ANY_BRANCH = 'any_branch';

    /** Work from anywhere: the geofence radius is not enforced. */
    public const SCOPE_ANYWHERE = 'anywhere';

    /**
     * Every selectable scope, loosest last.
     *
     * @var array<int, string>
     */
    public const SCOPES = [self::SCOPE_ASSIGNED, self::SCOPE_ANY_BRANCH, self::SCOPE_ANYWHERE];

    /** Only the GPS radius proves presence (the original behaviour). */
    public const LOCATION_MODE_RADIUS = 'radius';

    /** Only a connection to a registered office WiFi proves presence. */
    public const LOCATION_MODE_WIFI = 'wifi';

    /** Either inside the radius or on office WiFi is enough. */
    public const LOCATION_MODE_RADIUS_OR_WIFI = 'radius_or_wifi';

    /** Inside the radius and on that location's office WiFi. */
    public const LOCATION_MODE_RADIUS_AND_WIFI = 'radius_and_wifi';

    /**
     * Every selectable location mode.
     *
     * @var array<int, string>
     */
    public const LOCATION_MODES = [
        self::LOCATION_MODE_RADIUS,
        self::LOCATION_MODE_WIFI,
        self::LOCATION_MODE_RADIUS_OR_WIFI,
        self::LOCATION_MODE_RADIUS_AND_WIFI,
    ];

    /** 1:1 identity match of the captured face against the enrolled template. */
    public const FACE_MODE_RECOGNITION = 'recognition';

    /** Only prove a live face is present; no identity match. */
    public const FACE_MODE_DETECTION = 'detection';

    /** No face check at all. */
    public const FACE_MODE_OFF = 'off';

    /**
     * Every selectable face mode, strictest first.
     *
     * @var array<int, string>
     */
    public const FACE_MODES = [self::FACE_MODE_RECOGNITION, self::FACE_MODE_DETECTION, self::FACE_MODE_OFF];

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'device_binding_enabled' => 'boolean',
            'require_face_enrollment' => 'boolean',
            'require_liveness_challenge' => 'boolean',
            'block_mock_location' => 'boolean',
            'block_rooted' => 'boolean',
            'block_emulator' => 'boolean',
            'require_shift_schedule' => 'boolean',
        ];
    }

    /**
     * Resolve the effective policy for a tenant, returning an unsaved default
     * instance (never null) when none is configured.
     */
    public static function resolve(int|string $tenantId): self
    {
        return self::query()->firstOrNew(
            ['tenant_id' => $tenantId],
            [
                'attendance_scope' => self::SCOPE_ASSIGNED,
                'location_mode' => self::LOCATION_MODE_RADIUS,
                'device_binding_enabled' => true,
                'require_face_enrollment' => false,
                'face_mode' => self::FACE_MODE_RECOGNITION,
                'require_liveness_challenge' => false,
                'face_enforcement' => 'block',
                'integrity_enforcement' => 'block',
                'block_mock_location' => true,
                'block_rooted' => true,
                'block_emulator' => true,
                'require_shift_schedule' => false,
            ],
        );
    }

    /** Human label for a scope, in the tenant's language. */
    public static function scopeLabel(?string $scope): string
    {
        return match ($scope) {
            self::SCOPE_ANY_BRANCH => 'Semua cabang (radius tetap berlaku)',
            self::SCOPE_ANYWHERE => 'Bebas di mana saja (WFA)',
            default => 'Lokasi kerja sendiri',
        };
    }

    /**
     * Every scope as a selectable option, strictest first.
     *
     * @return array<int, array{value: string, label: string}>
     */
    public static function scopeOptions(): array
    {
        return array_map(
            fn (string $scope): array => ['value' => $scope, 'label' => self::scopeLabel($scope)],
            self::SCOPES,
        );
    }

    /** The configured location mode, falling back to radius-only. */
    public function locationMode(): string
    {
        return in_array($this->location_mode, self::LOCATION_MODES, true)
            ? $this->location_mode
            : self::LOCATION_MODE_RADIUS;
    }

    public function blocksFace(): bool
    {
        return $this->face_enforcement === 'block';
    }

    /** Whether any face capture is required at clock-in. */
    public function usesFace(): bool
    {
        return ($this->face_mode ?? self::FACE_MODE_RECOGNITION) !== self::FACE_MODE_OFF;
    }

    /** Whether the captured face is identity-matched against the template. */
    public function usesFaceRecognition(): bool
    {
        return ($this->face_mode ?? self::FACE_MODE_RECOGNITION) === self::FACE_MODE_RECOGNITION;
    }

    public function blocksIntegrity(): bool
    {
        return $this->integrity_enforcement === 'block';
    }

    public function scopeForTenant(Builder $query, int|string $tenantId): Builder
    {
        return $query->where('tenant_id', $tenantId);
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}
