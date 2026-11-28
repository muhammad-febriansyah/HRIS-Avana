<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BiometricCredential;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Enrol or remove this phone for fingerprint sign-in.
 *
 * Enrolling needs a live session — the employee has just proven who they are
 * with their password (and second factor, if they use one). The secret is
 * handed out once, here; the server keeps only its hash.
 */
class BiometricController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'device_id' => ['required', 'string', 'max:255'],
            'device_name' => ['nullable', 'string', 'max:255'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $secret = Str::random(64);

        // Enrolling again on the same phone replaces the old secret, so a
        // copy of it left anywhere stops working.
        $credential = BiometricCredential::updateOrCreate(
            ['user_id' => $user->id, 'device_id' => $data['device_id']],
            [
                'tenant_id' => $user->tenant_id,
                'secret_hash' => BiometricCredential::hashSecret($secret),
                'token_version' => (int) $user->token_version,
                'device_name' => $data['device_name'] ?? null,
                'last_used_at' => null,
            ],
        );

        return response()->json([
            'message' => 'Login sidik jari aktif di perangkat ini',
            'data' => [
                'credential_id' => $credential->id,
                'secret' => $secret,
            ],
        ], 201);
    }

    public function destroy(Request $request): JsonResponse
    {
        $data = $request->validate([
            'device_id' => ['required', 'string', 'max:255'],
        ]);

        BiometricCredential::query()
            ->where('user_id', $request->user()->id)
            ->where('device_id', $data['device_id'])
            ->delete();

        return response()->json(['message' => 'Login sidik jari dimatikan di perangkat ini']);
    }
}
