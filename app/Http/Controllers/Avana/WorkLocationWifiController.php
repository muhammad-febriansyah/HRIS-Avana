<?php

namespace App\Http\Controllers\Avana;

use App\Concerns\AuthorizesCompanySetup;
use App\Http\Controllers\Controller;
use App\Models\WorkLocation;
use App\Models\WorkLocationWifi;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Office WiFi networks registered on a work location, managed from the work
 * location's edit form. A network counts when a punch comes from its router
 * BSSID (Android app) or its public IP (any client).
 */
class WorkLocationWifiController extends Controller
{
    use AuthorizesCompanySetup;

    public function store(Request $request, int $workLocation): RedirectResponse
    {
        $this->ensureCanManageCompany($request);

        $location = WorkLocation::forTenant($request->user()->tenant_id)->findOrFail($workLocation);

        $location->wifis()->create([
            ...$this->validated($request),
            'tenant_id' => $location->tenant_id,
        ]);

        return back()->with('success', 'WiFi kantor ditambahkan');
    }

    public function update(Request $request, int $workLocation, int $wifi): RedirectResponse
    {
        $this->ensureCanManageCompany($request);

        $this->findWifi($request, $workLocation, $wifi)->update($this->validated($request));

        return back()->with('success', 'WiFi kantor diperbarui');
    }

    public function destroy(Request $request, int $workLocation, int $wifi): RedirectResponse
    {
        $this->ensureCanManageCompany($request);

        $this->findWifi($request, $workLocation, $wifi)->delete();

        return back()->with('success', 'WiFi kantor dihapus');
    }

    private function findWifi(Request $request, int $workLocation, int $wifi): WorkLocationWifi
    {
        $location = WorkLocation::forTenant($request->user()->tenant_id)->findOrFail($workLocation);

        return $location->wifis()->findOrFail($wifi);
    }

    /**
     * Validate a network. Nama WiFi (SSID) is always required and can match on
     * its own; BSSID and public IP are optional extra matchers.
     *
     * @return array{ssid: string, bssid: string|null, public_ip: string|null, status: string}
     */
    private function validated(Request $request): array
    {
        $data = $request->validate([
            'ssid' => ['required', 'string', 'max:64'],
            'bssid' => ['nullable', 'regex:/^([0-9A-Fa-f]{2}[:-]){5}[0-9A-Fa-f]{2}$/'],
            'public_ip' => ['nullable', 'ip'],
            'status' => ['required', Rule::in(['active', 'inactive'])],
        ], [
            'ssid.required' => 'Nama WiFi wajib diisi.',
            'bssid.regex' => 'Format BSSID tidak valid. Contoh: a4:2b:b0:12:34:56.',
            'public_ip.ip' => 'Format IP publik tidak valid.',
        ]);

        return [
            'ssid' => trim($data['ssid']),
            'bssid' => WorkLocationWifi::normaliseBssid($data['bssid'] ?? null),
            'public_ip' => filled($data['public_ip'] ?? null) ? $data['public_ip'] : null,
            'status' => $data['status'],
        ];
    }
}
