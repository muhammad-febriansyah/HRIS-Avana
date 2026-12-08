<?php

namespace App\Models;

use App\Concerns\Auditable;
use Database\Factories\WorkLocationWifiFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An office WiFi network that proves an employee is at a work location.
 *
 * A punch matches on the router's BSSID (sent by the Android app), the
 * office's public IP (seen by the server), or the WiFi name (SSID).
 */
final class WorkLocationWifi extends Model
{
    /** @use HasFactory<WorkLocationWifiFactory> */
    use Auditable, HasFactory;

    protected $guarded = [];

    /**
     * Normalise a BSSID to lowercase colon-separated form, or null when the
     * value is empty or a placeholder the OS returns without permission.
     */
    public static function normaliseBssid(?string $bssid): ?string
    {
        $hex = strtolower((string) preg_replace('/[^0-9a-fA-F]/', '', (string) $bssid));

        // Android reports 02:00:00:00:00:00 when location permission is missing.
        if (strlen($hex) !== 12 || $hex === '020000000000' || $hex === '000000000000') {
            return null;
        }

        return implode(':', str_split($hex, 2));
    }

    /**
     * Normalise an SSID for case-insensitive matching, stripping quotes that
     * Android wraps around network names and ignoring OS placeholders.
     */
    public static function normaliseSsid(?string $ssid): ?string
    {
        $clean = trim((string) $ssid);

        if (strlen($clean) >= 2 && str_starts_with($clean, '"') && str_ends_with($clean, '"')) {
            $clean = trim(substr($clean, 1, -1));
        }

        if ($clean === '' || strtolower($clean) === '<unknown ssid>') {
            return null;
        }

        return mb_strtolower($clean);
    }

    /** Whether this network vouches for a punch from the given BSSID, IP, or SSID. */
    public function matches(?string $bssid, ?string $ip, ?string $ssid = null): bool
    {
        $bssid = self::normaliseBssid($bssid);

        if ($this->bssid !== null && $bssid !== null && $this->bssid === $bssid) {
            return true;
        }

        if ($this->public_ip !== null && $ip !== null && $this->public_ip === $ip) {
            return true;
        }

        $registeredSsid = self::normaliseSsid($this->ssid);
        $incomingSsid = self::normaliseSsid($ssid);

        return $registeredSsid !== null && $incomingSsid !== null && $registeredSsid === $incomingSsid;
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeForTenant(Builder $query, int|string $tenantId): Builder
    {
        return $query->where('tenant_id', $tenantId);
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', 'active');
    }

    /**
     * @return BelongsTo<WorkLocation, $this>
     */
    public function workLocation(): BelongsTo
    {
        return $this->belongsTo(WorkLocation::class);
    }
}
